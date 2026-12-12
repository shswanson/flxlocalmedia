<?php
/**
 * One-time fix to the Privacy Policy and Terms of Service page text.
 *
 * Those pages live in the database, not the theme. They named the company as
 * "FLX Local Media, a d/b/a of TOTIB Media, Inc.". Scott (Dec 2026): FLX Local
 * Media is a filed trade name, so no "d/b/a" wording anywhere, but contract
 * pages must still name the legal party. They now read
 * TOTIB Media, Inc. ("FLX Local Media").
 *
 * Runs once on admin or WP-CLI load, through wp_update_post so a revision is
 * kept and the Cloudflare purge fires. The option below records it as done.
 *
 * @package flxlm
 */

function flxlm_legal_entity_copy_migrate() {
	$flag = 'flxlm_legal_entity_copy_v1';
	if ( get_option( $flag ) ) {
		return;
	}
	$q = '(?:"|&quot;|&#8220;|&#8221;|“|”)'; // Straight, entity or curly quote.
	$dba = 'FLX Local Media,?\s+(?:a\s+)?d\/b\/a\s+of\s+TOTIB Media,\s+Inc\.';
	$patterns = array(
		// Privacy: FLX Local Media, a d/b/a of TOTIB Media, Inc. ("we," "us," or "our")
		'/' . $dba . '\s+\(' . $q . 'we,' . $q . '/u' => 'TOTIB Media, Inc. (“FLX Local Media,” “we,”',
		// Anywhere else, e.g. Terms: operated by FLX Local Media, a d/b/a of TOTIB Media, Inc.
		'/' . $dba . '/u' => 'TOTIB Media, Inc. (“FLX Local Media”)',
	);
	foreach ( array( 'privacy-policy', 'terms' ) as $slug ) {
		$page = get_page_by_path( $slug );
		if ( ! $page ) {
			continue;
		}
		$content = $page->post_content;
		foreach ( $patterns as $re => $to ) {
			$content = preg_replace( $re, $to, $content );
		}
		if ( $content !== $page->post_content ) {
			wp_update_post( array( 'ID' => $page->ID, 'post_content' => $content ) );
		}
	}
	update_option( $flag, gmdate( 'c' ), false );
}
add_action( 'admin_init', 'flxlm_legal_entity_copy_migrate' );
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	add_action( 'init', 'flxlm_legal_entity_copy_migrate', 99 );
}
