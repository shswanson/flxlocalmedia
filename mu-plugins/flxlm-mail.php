<?php
/**
 * Plugin Name: FLXLM - Site Mail via Google
 * Description: Hands every wp_mail() call to the FLX mail relay, a Cloudflare Worker that sends through Google as web@flxlocalmedia.com. Any failure falls back to the host's own mailer, so no email is ever lost. Inert unless the relay constants are set in wp-config.php. Also gives the contact form a signed line to the Worker's lead screen (flxlm_relay_post).
 * Version:     1.1.0
 * Author:      FLX Local Media
 *
 * WHY THIS EXISTS:
 * Out of the box this site sends as "WordPress <noreply@yourwpsite.email>", the
 * host's placeholder address, and Gmail files that in spam. Sending as
 * flxlocalmedia.com straight from the host is no better: the domain publishes
 * SPF for Google only, with DMARC p=quarantine, so mail from the host's server
 * fails alignment and is quarantined. Mail sent THROUGH Google as the real
 * domain passes both. The Worker does that send; this file only gives it the
 * mail.
 *
 * TURNING IT ON (wp-config.php, above the "stop editing" line):
 *     define( 'FLXLM_MAIL_RELAY_URL',    'https://<worker host>/send' );
 *     define( 'FLXLM_MAIL_RELAY_SECRET', '<shared signing secret>' );
 * Without BOTH constants this file does nothing and mail behaves as before.
 *
 * WHY IT FALLS BACK INSTEAD OF FAILING:
 * Returning null from pre_wp_mail tells core to carry on and send the mail
 * itself, exactly as it did before this file existed. So a Worker outage, a
 * timeout, a bad secret or a malformed reply costs a worse sender address for
 * that one message, never the message. There are no retries: a retry that
 * succeeds after the host already sent would deliver the mail twice.
 *
 * BREAK-GLASS (relay misbehaving):
 *   Option A - remove either constant from wp-config.php; mail returns to the
 *   host mailer on the next request.
 *   Option B - remove this file:
 *       ssh flxlm@34.85.169.92
 *       mv /var/www/flxlm/public_html/wp-content/mu-plugins/flxlm-mail.php ~/flxlm-mail.php.off
 *
 * WHAT THE RELAY DOES NOT CARRY:
 * Attachments and embedded images are not relayed (they go through the host
 * mailer), and neither is a multipart body. The sender ADDRESS is whatever the
 * Worker sends as, so From: addresses and the wp_mail_from filter are ignored;
 * only the display name is kept. Custom headers other than Cc, Bcc, Reply-To
 * and Content-Type are dropped.
 *
 * @package flxlm
 */

defined( 'ABSPATH' ) || exit;

/**
 * Both relay constants are defined and non-empty.
 *
 * Checked on every mail rather than once at load so nothing else has to care
 * about load order, and so the file stays inert (zero behavior change) until
 * wp-config.php opts in.
 *
 * @return bool
 */
function flxlm_mail_relay_configured() {
	return defined( 'FLXLM_MAIL_RELAY_URL' ) && defined( 'FLXLM_MAIL_RELAY_SECRET' )
		&& ! empty( FLXLM_MAIL_RELAY_URL ) && ! empty( FLXLM_MAIL_RELAY_SECRET );
}

/**
 * Log why this mail is going to the host mailer instead, and hand back the
 * null that tells core to send it that way.
 *
 * The detail is clipped and flattened to one line, and never includes the
 * subject, body or recipients: applicant and lead mail should not end up in
 * the server log.
 *
 * @param string|int $why    HTTP status, WP_Error code or exception class.
 * @param string     $detail Short message from the relay or the error.
 * @return null
 */
function flxlm_mail_fallback( $why, $detail ) {
	$detail = trim( preg_replace( '/\s+/', ' ', substr( (string) $detail, 0, 200 ) ) );
	error_log( 'flxlm_mail: relay failed (' . $why . '): ' . $detail . '; using host mailer' );
	return null;
}

/**
 * Keep the valid addresses from a list, in the "addr" or "Name <addr>" forms
 * core accepts.
 *
 * Core silently drops an address that fails is_email(), so this does too;
 * otherwise one typo in a Cc would make the relay reject the whole message.
 *
 * @param string[] $entries Raw list entries.
 * @return string[] Trimmed entries, unchanged apart from dropping invalid ones.
 */
function flxlm_mail_addresses( $entries ) {
	$out = array();
	foreach ( (array) $entries as $entry ) {
		if ( ! is_string( $entry ) ) {
			continue;
		}
		$entry   = trim( $entry );
		$address = preg_match( '/(.*)<(.+)>/', $entry, $m ) ? trim( $m[2] ) : $entry;
		if ( is_email( $address ) ) {
			$out[] = $entry;
		}
	}
	return $out;
}

/**
 * Read the headers the way core's wp_mail() does.
 *
 * Same rules as core: a string is split on newlines, an array is used as is,
 * a line without a colon is ignored, Cc/Bcc/Reply-To accumulate across lines
 * and split on commas, and a Content-Type loses its charset/boundary part.
 * From: contributes its display name only (see the file header).
 *
 * @param string|string[] $headers Raw headers from wp_mail().
 * @return array {
 *     @type string   $from_name    Display name from From:, or ''.
 *     @type string   $content_type Content-Type value without parameters, or ''.
 *     @type string[] $cc           Raw Cc entries.
 *     @type string[] $bcc          Raw Bcc entries.
 *     @type string[] $reply_to     Raw Reply-To entries.
 *     @type string[] $other        Every other header, name => value (dropped, but
 *                                  reported to wp_mail_succeeded like core does).
 * }
 */
function flxlm_mail_parse_headers( $headers ) {
	$parsed = array(
		'from_name'    => '',
		'content_type' => '',
		'cc'           => array(),
		'bcc'          => array(),
		'reply_to'     => array(),
		'other'        => array(),
	);

	if ( empty( $headers ) ) {
		return $parsed;
	}
	if ( ! is_array( $headers ) ) {
		$headers = explode( "\n", str_replace( "\r\n", "\n", (string) $headers ) );
	}

	foreach ( $headers as $line ) {
		if ( ! is_string( $line ) || ! str_contains( $line, ':' ) ) {
			continue;
		}
		list( $name, $value ) = explode( ':', trim( $line ), 2 );
		$name                 = trim( $name );
		$value                = trim( $value );

		switch ( strtolower( $name ) ) {
			case 'from':
				// Name is the text before "<", as in core. A bare address has no name.
				$bracket = strpos( $value, '<' );
				if ( false !== $bracket && $bracket > 0 ) {
					$parsed['from_name'] = trim( str_replace( '"', '', substr( $value, 0, $bracket ) ) );
				}
				break;
			case 'content-type':
				$parsed['content_type'] = trim( explode( ';', $value )[0] );
				break;
			case 'cc':
				$parsed['cc'] = array_merge( $parsed['cc'], explode( ',', $value ) );
				break;
			case 'bcc':
				$parsed['bcc'] = array_merge( $parsed['bcc'], explode( ',', $value ) );
				break;
			case 'reply-to':
				$parsed['reply_to'] = array_merge( $parsed['reply_to'], explode( ',', $value ) );
				break;
			default:
				$parsed['other'][ $name ] = $value;
				break;
		}
	}

	return $parsed;
}

/**
 * The address of another route on the relay Worker, e.g. '/classify'.
 *
 * Derived from FLXLM_MAIL_RELAY_URL (which ends in /send), so wp-config.php
 * keeps one relay address. '' when the relay is not configured.
 *
 * @param string $path Route, starting with a slash.
 * @return string
 */
function flxlm_relay_url( $path ) {
	if ( ! flxlm_mail_relay_configured() ) {
		return '';
	}
	return preg_replace( '#/send/?$#', '', (string) FLXLM_MAIL_RELAY_URL ) . $path;
}

/**
 * POST a signed JSON payload to the relay Worker.
 *
 * Shared by the mail send and the contact form's lead screen, so every call to
 * the Worker is signed the same way.
 *
 * @param string $url     Full Worker URL.
 * @param array  $payload JSON-encodable payload.
 * @param int    $timeout Seconds.
 * @return array|WP_Error What wp_remote_post returns.
 */
function flxlm_relay_post( $url, array $payload, $timeout ) {
	// The exact string signed is the exact string sent, so the Worker can verify it byte for byte.
	$body = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	if ( ! is_string( $body ) ) {
		return new WP_Error( 'json', 'could not encode the payload' );
	}

	$timestamp = (string) time();
	return wp_remote_post(
		$url,
		array(
			'timeout'     => $timeout,
			// Never follow a redirect: it would replay the signed body somewhere else.
			'redirection' => 0,
			'headers'     => array(
				'Content-Type'    => 'application/json',
				'X-FLX-Timestamp' => $timestamp,
				'X-FLX-Signature' => hash_hmac( 'sha256', $timestamp . '.' . $body, FLXLM_MAIL_RELAY_SECRET ),
			),
			'body'        => $body,
		)
	);
}

/**
 * Send one mail through the relay.
 *
 * @param array $atts Arguments as pre_wp_mail receives them (to, subject,
 *                    message, headers, attachments, embeds).
 * @return array|null The mail data core would pass to wp_mail_succeeded when the
 *                    relay accepted the mail; null when core should send it.
 */
function flxlm_mail_relay( array $atts ) {
	// Files cannot ride the JSON request, so they go the old way.
	foreach ( array( 'attachments', 'embeds' ) as $key ) {
		$files = $atts[ $key ] ?? array();
		if ( ! is_array( $files ) ) {
			$files = explode( "\n", str_replace( "\r\n", "\n", (string) $files ) );
		}
		if ( array_filter( $files ) ) {
			error_log( 'flxlm_mail: ' . $key . ', using host mailer' );
			return null;
		}
	}

	$to      = $atts['to'] ?? array();
	$to      = is_array( $to ) ? $to : explode( ',', (string) $to );
	$subject = (string) ( $atts['subject'] ?? '' );
	$message = (string) ( $atts['message'] ?? '' );
	$parsed  = flxlm_mail_parse_headers( $atts['headers'] ?? '' );

	/*
	 * Both filters run on the same values core would give them, so a caller that
	 * sets either around its wp_mail() call (the careers mail, the contact form)
	 * is honored. As in core, the content-type filter has the last word even
	 * when a Content-Type header was passed.
	 */
	$from_name = (string) apply_filters( 'wp_mail_from_name', '' !== $parsed['from_name'] ? $parsed['from_name'] : 'FLX Local Media' );
	$type      = apply_filters( 'wp_mail_content_type', '' !== $parsed['content_type'] ? $parsed['content_type'] : 'text/plain' );
	$type      = strtolower( trim( explode( ';', (string) $type )[0] ) );

	// A multipart body is raw MIME the caller built; sending it as text would garble it.
	if ( 'text/html' !== $type && 'text/plain' !== $type ) {
		error_log( 'flxlm_mail: ' . $type . ' content, using host mailer' );
		return null;
	}
	$is_html = 'text/html' === $type;

	$payload = array(
		'to'       => flxlm_mail_addresses( $to ),
		'cc'       => flxlm_mail_addresses( $parsed['cc'] ),
		'bcc'      => flxlm_mail_addresses( $parsed['bcc'] ),
		'reply_to' => flxlm_mail_addresses( $parsed['reply_to'] ),
		'subject'  => $subject,
		'text'     => $is_html ? wp_strip_all_tags( $message ) : $message,
	);
	if ( $is_html ) {
		$payload['html'] = $message;
	}
	$payload['from_name'] = $from_name;
	$payload['source']    = 'flxlocalmedia.com';

	$response = flxlm_relay_post( FLXLM_MAIL_RELAY_URL, $payload, 10 );

	if ( is_wp_error( $response ) ) {
		return flxlm_mail_fallback( $response->get_error_code(), $response->get_error_message() );
	}

	$code    = (int) wp_remote_retrieve_response_code( $response );
	$raw     = (string) wp_remote_retrieve_body( $response );
	$decoded = json_decode( $raw, true );

	if ( 200 !== $code || ! is_array( $decoded ) || true !== ( $decoded['ok'] ?? null ) ) {
		$why = is_array( $decoded ) && is_string( $decoded['error'] ?? null ) ? $decoded['error'] : $raw;
		return flxlm_mail_fallback( $code, $why );
	}

	// Same array core hands wp_mail_succeeded, so mail-log plugins see relayed mail too.
	return array(
		'to'          => $to,
		'subject'     => $subject,
		'message'     => $message,
		'headers'     => $parsed['other'],
		'attachments' => array(),
		'embeds'      => array(),
	);
}

/**
 * Preempt core's send: true when the relay took the mail, null to let core go on.
 *
 * Anything unexpected is caught and treated as a relay failure. The success
 * action fires outside the try block on purpose: a bug in some other plugin's
 * wp_mail_succeeded listener must not look like a failed send, because the
 * host mailer would then send the mail a second time.
 *
 * @param null|bool $pre  Value from an earlier pre_wp_mail filter; non-null means someone else sent it.
 * @param array     $atts wp_mail() arguments, already filtered by wp_mail.
 * @return null|bool
 */
function flxlm_mail_pre_wp_mail( $pre, $atts ) {
	if ( null !== $pre || ! is_array( $atts ) || ! flxlm_mail_relay_configured() ) {
		return $pre;
	}

	try {
		$sent = flxlm_mail_relay( $atts );
	} catch ( Throwable $e ) {
		return flxlm_mail_fallback( get_class( $e ), $e->getMessage() );
	}

	if ( null === $sent ) {
		return null;
	}

	do_action( 'wp_mail_succeeded', $sent );
	return true;
}
add_filter( 'pre_wp_mail', 'flxlm_mail_pre_wp_mail', 10, 2 );
