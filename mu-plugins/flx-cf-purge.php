<?php
/**
 * Plugin Name: FLX Cloudflare Purge
 * Description: Purges Cloudflare's edge cache for this site when content changes.
 *
 * Cloudflare caches anonymous HTML at the edge for 24 hours. When a post is
 * published, updated, unpublished, trashed or deleted (any public post type),
 * or a menu, widget, theme, term or front-page setting changes, this file
 * collects the reason during the request and sends ONE purge at shutdown
 * (after the response is flushed when fastcgi_finish_request() exists).
 *
 * Purge is by hostname (home_url host plus its www/apex twin; filter
 * `flx_cf_purge_hosts`). If Cloudflare rejects that, it retries once with the
 * changed permalinks plus the home page (max 30 URLs).
 *
 * Define in wp-config.php (if either is missing this file does nothing):
 *   define( 'FLX_CF_PURGE_TOKEN', '...' ); // Cloudflare API token, Cache Purge permission
 *   define( 'FLX_CF_ZONE_ID', '...' );     // Cloudflare zone ID
 *
 * Check the last purge:  wp option get flx_cf_purge_last
 * Test:                  wp flx-cf-purge [--dry-run]
 * Failures go to error_log with the prefix "[flx-cf-purge]".
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'FLX_CF_PURGE_TOKEN' ) || ! defined( 'FLX_CF_ZONE_ID' ) || ! FLX_CF_PURGE_TOKEN || ! FLX_CF_ZONE_ID ) {
	return;
}

/** Hosts to purge: home_url host plus its www/apex twin. */
function flx_cf_purge_hosts() {
	$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	if ( '' === $host ) {
		return array();
	}
	$twin  = ( 0 === strpos( $host, 'www.' ) ) ? substr( $host, 4 ) : 'www.' . $host;
	$hosts = array( $host, $twin );
	return array_values( array_unique( array_filter( (array) apply_filters( 'flx_cf_purge_hosts', $hosts ) ) ) );
}

/** Remember that a purge is needed; the request is sent once at shutdown. */
function flx_cf_purge_queue( $reason, $post_id = 0 ) {
	global $flx_cf_purge_pending;
	if ( ! is_array( $flx_cf_purge_pending ) ) {
		$flx_cf_purge_pending = array( 'reasons' => array(), 'posts' => array() );
	}
	$flx_cf_purge_pending['reasons'][] = $reason;
	if ( $post_id ) {
		$flx_cf_purge_pending['posts'][ (int) $post_id ] = true;
	}
}

function flx_cf_purge_is_public_post( $post ) {
	$post = get_post( $post );
	if ( ! $post || in_array( $post->post_type, array( 'revision', 'nav_menu_item', 'auto-draft' ), true ) ) {
		return false;
	}
	$type = get_post_type_object( $post->post_type );
	return $type && $type->public;
}

add_action( 'transition_post_status', function ( $new, $old, $post ) {
	if ( ( 'publish' === $new || 'publish' === $old ) && ! wp_is_post_autosave( $post ) && ! wp_is_post_revision( $post ) && flx_cf_purge_is_public_post( $post ) ) {
		flx_cf_purge_queue( "post {$post->ID} {$old}>{$new}", $post->ID );
	}
}, 10, 3 );

add_action( 'trashed_post', function ( $post_id ) {
	if ( 'publish' === get_post_meta( $post_id, '_wp_trash_meta_status', true ) && flx_cf_purge_is_public_post( $post_id ) ) {
		flx_cf_purge_queue( "post {$post_id} trashed", $post_id );
	}
} );

add_action( 'deleted_post', function ( $post_id, $post = null ) {
	if ( $post && 'publish' === $post->post_status && flx_cf_purge_is_public_post( $post ) ) {
		flx_cf_purge_queue( "post {$post_id} deleted", $post_id );
	}
}, 10, 2 );

foreach ( array( 'wp_update_nav_menu', 'customize_save_after', 'switch_theme' ) as $flx_cf_hook ) {
	add_action( $flx_cf_hook, function () use ( $flx_cf_hook ) {
		flx_cf_purge_queue( $flx_cf_hook );
	} );
}

foreach ( array( 'edited_term', 'created_term', 'delete_term' ) as $flx_cf_hook ) {
	add_action( $flx_cf_hook, function ( $term_id, $tt_id = 0, $taxonomy = '' ) use ( $flx_cf_hook ) {
		$tax = get_taxonomy( $taxonomy );
		if ( $tax && $tax->public ) {
			flx_cf_purge_queue( "{$flx_cf_hook} {$taxonomy} {$term_id}" );
		}
	}, 10, 3 );
}

add_action( 'updated_option', function ( $option ) {
	if ( in_array( $option, array( 'sidebars_widgets', 'blogname', 'blogdescription', 'page_on_front', 'show_on_front' ), true ) ) {
		flx_cf_purge_queue( "option {$option}" );
	}
} );

/** One Cloudflare call. Returns array( ok, http_code, error_text ). */
function flx_cf_purge_request( array $payload ) {
	$res = wp_remote_post( 'https://api.cloudflare.com/client/v4/zones/' . rawurlencode( FLX_CF_ZONE_ID ) . '/purge_cache', array(
		'timeout' => 5,
		'headers' => array(
			'Authorization' => 'Bearer ' . FLX_CF_PURGE_TOKEN,
			'Content-Type'  => 'application/json',
		),
		'body'    => wp_json_encode( $payload ),
	) );
	if ( is_wp_error( $res ) ) {
		return array( false, 0, $res->get_error_message() );
	}
	$code = (int) wp_remote_retrieve_response_code( $res );
	$body = json_decode( (string) wp_remote_retrieve_body( $res ), true );
	if ( 200 === $code && ! empty( $body['success'] ) ) {
		return array( true, $code, '' );
	}
	$errors = array();
	foreach ( (array) ( $body['errors'] ?? array() ) as $e ) {
		$errors[] = ( $e['code'] ?? '?' ) . ': ' . ( $e['message'] ?? '' );
	}
	return array( false, $code, $errors ? implode( '; ', $errors ) : 'no error detail' );
}

/** Purge by host, falling back to files. Logs failures, records success. */
function flx_cf_purge_run( $reason, array $post_ids = array() ) {
	$hosts = flx_cf_purge_hosts();
	if ( ! $hosts ) {
		return false;
	}
	$mode = 'hosts';
	$r    = flx_cf_purge_request( array( 'hosts' => $hosts ) );
	if ( ! $r[0] ) {
		error_log( "[flx-cf-purge] hosts purge failed (HTTP {$r[1]}): {$r[2]}; retrying by URL. Reason: {$reason}" ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		$urls = array( home_url( '/' ) );
		foreach ( array_keys( $post_ids ) as $id ) {
			$link = get_permalink( $id );
			if ( $link ) {
				$urls[] = $link;
			}
		}
		$mode = 'files';
		$r    = flx_cf_purge_request( array( 'files' => array_slice( array_values( array_unique( $urls ) ), 0, 30 ) ) );
	}
	if ( ! $r[0] ) {
		error_log( "[flx-cf-purge] files purge failed (HTTP {$r[1]}): {$r[2]}. Reason: {$reason}" ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		return false;
	}
	update_option( 'flx_cf_purge_last', array( 'time' => gmdate( 'c' ), 'mode' => $mode, 'reason' => $reason ), false );
	return $mode;
}

add_action( 'shutdown', function () {
	global $flx_cf_purge_pending;
	if ( empty( $flx_cf_purge_pending['reasons'] ) ) {
		return;
	}
	$pending              = $flx_cf_purge_pending;
	$flx_cf_purge_pending = null;
	if ( function_exists( 'fastcgi_finish_request' ) ) {
		fastcgi_finish_request();
	}
	$reasons = array_unique( $pending['reasons'] );
	$reason  = implode( ', ', array_slice( $reasons, 0, 5 ) ) . ( count( $reasons ) > 5 ? ' +' . ( count( $reasons ) - 5 ) . ' more' : '' );
	flx_cf_purge_run( $reason, $pending['posts'] );
}, 99 );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'flx-cf-purge', function ( $args, $assoc ) {
		$hosts = flx_cf_purge_hosts();
		if ( ! empty( $assoc['dry-run'] ) ) {
			WP_CLI::log( 'Would POST purge_cache for zone ' . FLX_CF_ZONE_ID . ': ' . wp_json_encode( array( 'hosts' => $hosts ) ) );
			return;
		}
		$mode = flx_cf_purge_run( 'wp-cli' );
		if ( ! $mode ) {
			WP_CLI::error( 'Purge failed; see error_log for "[flx-cf-purge]".' );
		}
		WP_CLI::success( "Purged ({$mode}): " . implode( ', ', $hosts ) );
	} );
}
