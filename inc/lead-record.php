<?php
/**
 * The permanent record of every contact-form entry (shswanson/fldn#3269).
 *
 * Until 2026-12-23 the lead email was the only trace of a lead, so nobody could count them.
 * Each entry that gets past the bot traps in inc/forms.php, whether it went to the sales
 * director or was held back by the spam check, is also sent to the form router, the same
 * service that records the Finger Lakes Daily News forms (form_id flxlm_review). It emails nobody.
 *
 * The email always goes first and never waits on this:
 *   1. the entry is saved here, with a retry booked for 10 minutes later;
 *   2. it is sent after the visitor already has the thanks page;
 *   3. once the router confirms, the saved copy and the booked retry are removed.
 * If the router is down it tries again after 10 minutes, then 30 minutes, 2 hours, 12 hours
 * and 24 hours more. After the last one the saved copy stays (option flxlm_lead_<uid>) and the
 * error log says so. A retry can record an entry twice; lead_uid lets the report count it once.
 *
 * Only the live site records, so staging tests never count as leads. Without the address in
 * wp-config.php this file does nothing.
 *
 * @package flxlm
 */

defined( 'ABSPATH' ) || exit;

/** Seconds from one failed try to the next. The first is booked with the entry itself. */
const FLXLM_LEAD_RECORD_RETRY_AFTER = array( 600, 1800, 7200, 43200, 86400 );

/**
 * Where to send the record, or '' when this site should not record.
 *
 * The address lives in wp-config.php (FLXLM_LEAD_RECORD_URL), never here: this repo is public.
 *
 * @return string
 */
function flxlm_lead_record_url() {
	$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	if ( ! defined( 'FLXLM_LEAD_RECORD_URL' ) || ! in_array( $host, array( 'www.flxlocalmedia.com', 'flxlocalmedia.com' ), true ) ) {
		return '';
	}
	return (string) FLXLM_LEAD_RECORD_URL;
}

/**
 * The entry in the shape the form router expects.
 *
 * @param array      $data   Sanitized submission from flxlm_handle_contact_submit().
 * @param array|null $screen The spam check's answer, or null when it could not say.
 * @param string     $uid    This entry's own id.
 * @return array
 */
function flxlm_lead_record_payload( array $data, $screen, $uid ) {
	// The form sends "Page title (https://...)"; the record wants the address alone.
	$page = preg_match( '#https?://[^\s()]+#', (string) $data['source_page'], $m ) ? $m[0] : '';

	$held   = is_array( $screen ) && 'filter' === $screen['screen'];
	$fields = array(
		'lead_uid' => $uid,
		'email'    => $data['email'],
		// pass = went to the sales director, filter = held back, unscreened = the check
		// could not answer, so it went to the sales director unchecked.
		'screen'   => is_array( $screen ) ? $screen['screen'] : 'unscreened',
	);
	if ( is_array( $screen ) ) {
		$fields['screen_verdict']  = $screen['verdict'];
		$fields['screen_customer'] = $screen['customer'];
	}
	// Spam is counted, never kept: some of what bots send is not fit to store anywhere.
	if ( ! $held ) {
		$fields['first_name']    = $data['first_name'];
		$fields['last_name']     = $data['last_name'];
		$fields['business_name'] = $data['business_name'];
		$fields['phone']         = $data['phone'];
		$fields['message']       = trim( $data['message'] . "\n" . $data['holding_back'] );
	}

	$country = $_SERVER['HTTP_CF_IPCOUNTRY'] ?? '';
	$country = is_string( $country ) && preg_match( '/^[A-Z][A-Z0-9]$/', $country ) ? $country : '';

	return array(
		'form_id'      => 'flxlm_review',
		'timestamp'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
		'page_source'  => $page,
		'lead_channel' => $data['utm_medium'],
		'utm_source'   => $data['utm_source'],
		'utm_campaign' => $data['utm_campaign'],
		'fields'       => $fields,
		'client'       => array( 'country' => $country ),
	);
}

/**
 * Save the entry, book the first retry, and send it once the visitor has been answered.
 *
 * @param array      $data   Sanitized submission.
 * @param array|null $screen The spam check's answer.
 */
function flxlm_lead_record( $data, $screen = null ) {
	if ( '' === flxlm_lead_record_url() || ! is_array( $data ) ) {
		return;
	}
	$uid = wp_generate_uuid4();
	add_option(
		'flxlm_lead_' . $uid,
		array(
			'payload' => flxlm_lead_record_payload( $data, $screen, $uid ),
			'tries'   => 0,
		),
		'',
		false
	);
	wp_schedule_single_event( time() + FLXLM_LEAD_RECORD_RETRY_AFTER[0], 'flxlm_lead_record_send', array( $uid ) );

	add_action(
		'shutdown',
		function () use ( $uid ) {
			// Close the connection to the browser first, so the visitor never waits on this.
			if ( function_exists( 'fastcgi_finish_request' ) ) {
				fastcgi_finish_request();
			}
			flxlm_lead_record_send( $uid );
		},
		100
	);
}
add_action( 'flxlm_contact_submitted', 'flxlm_lead_record', 10, 2 );
add_action( 'flxlm_contact_filtered', 'flxlm_lead_record', 10, 2 );

/**
 * Send one saved entry to the form router.
 *
 * @param string $uid The entry's id.
 */
function flxlm_lead_record_send( $uid ) {
	$option = 'flxlm_lead_' . $uid;
	$saved  = get_option( $option );
	$url    = flxlm_lead_record_url();
	if ( ! is_array( $saved ) || empty( $saved['payload'] ) || '' === $url ) {
		return;
	}

	$response = wp_remote_post(
		$url,
		array(
			'timeout'     => 20,
			'redirection' => 0,
			'headers'     => array( 'Content-Type' => 'application/json' ),
			'body'        => wp_json_encode( $saved['payload'] ),
		)
	);

	// Recorded only when the router says its database write went through.
	$answer = is_wp_error( $response ) ? null : json_decode( (string) wp_remote_retrieve_body( $response ), true );
	if ( is_array( $answer ) && ! empty( $answer['destinations']['bigquery'] ) ) {
		delete_option( $option );
		wp_clear_scheduled_hook( 'flxlm_lead_record_send', array( $uid ) );
		return;
	}

	$why = is_wp_error( $response ) ? $response->get_error_code() : 'HTTP ' . wp_remote_retrieve_response_code( $response );
	$saved['tries'] = (int) $saved['tries'] + 1;
	update_option( $option, $saved, false );

	// After the send right behind the form, the first retry is already booked.
	if ( wp_next_scheduled( 'flxlm_lead_record_send', array( $uid ) ) ) {
		error_log( 'flxlm_lead_record: not recorded yet (' . $why . '), will retry, id ' . $uid );
		return;
	}
	$next = FLXLM_LEAD_RECORD_RETRY_AFTER[ max( 1, $saved['tries'] - 1 ) ] ?? 0;
	if ( $next ) {
		wp_schedule_single_event( time() + $next, 'flxlm_lead_record_send', array( $uid ) );
		error_log( 'flxlm_lead_record: try ' . $saved['tries'] . ' failed (' . $why . '), will retry, id ' . $uid );
		return;
	}
	error_log( 'flxlm_lead_record: gave up after ' . $saved['tries'] . ' tries (' . $why . '); kept in option ' . $option );
}
add_action( 'flxlm_lead_record_send', 'flxlm_lead_record_send' );
