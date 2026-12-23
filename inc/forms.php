<?php
/**
 * Generic form rendering + fallback handler.
 *
 * Form action is pluggable via FLXLM_FORM_ACTION constant or flxlm_form_action filter.
 *
 * @package flxlm
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Get the form action URL.
 *
 * Priority: constant > filter > admin-post fallback.
 *
 * @return string
 */
function flxlm_get_form_action() {
	if ( defined( 'FLXLM_FORM_ACTION' ) && FLXLM_FORM_ACTION ) {
		return FLXLM_FORM_ACTION;
	}

	$action = admin_url( 'admin-post.php' );

	return apply_filters( 'flxlm_form_action', $action );
}

/**
 * Allowed answers for the annual marketing spend question.
 *
 * Used for both rendering the select and validating the submission.
 *
 * @return string[]
 */
function flxlm_form_spend_options() {
	return array(
		'Under $3,000',
		'$3,000 to $12,000',
		'Over $12,000',
		'Not sure',
	);
}

/**
 * Who gets every inbound lead from the site, to assign to a rep.
 *
 * Priority: FLXLM_LEAD_ASSIGNER constant > flxlm_lead_assigner option > Frank Lischak.
 * (Never use frank@, it bounces.)
 *
 * @return string
 */
function flxlm_get_lead_assigner() {
	$assigner = '';
	if ( defined( 'FLXLM_LEAD_ASSIGNER' ) && FLXLM_LEAD_ASSIGNER ) {
		$assigner = FLXLM_LEAD_ASSIGNER;
	} else {
		$assigner = get_option( 'flxlm_lead_assigner', '' );
	}

	return is_email( $assigner ) ? $assigner : 'flischak@flxlocalmedia.com';
}

/**
 * The campaign values we carry from the landing URL through the form.
 *
 * @return string[]
 */
function flxlm_form_utm_keys() {
	return array( 'utm_source', 'utm_medium', 'utm_campaign' );
}

/*
 * Spam traps for the contact form. Same three checks as the careers form
 * (plugin/flxlm-ats), copied here so the theme never depends on that plugin:
 *
 *   honeypot     a field a person never sees and never fills
 *   dwell time   a form returned faster than a person can type is not a person
 *   rate limit   a handful of submissions per visitor, then silence
 *   block list   senders who keep getting past everything with spam
 *
 * Every trap answers a bot with the normal "thanks" redirect and sends no email,
 * so a bot believes it succeeded and does not adapt. Each drop is logged.
 * What gets past them meets the lead screen (flxlm_contact_screen, below).
 */

/** Fastest a human could plausibly complete the form, in seconds. */
const FLXLM_CONTACT_MIN_DWELL = 4;

/** Contact submissions allowed per visitor IP, per window. */
const FLXLM_CONTACT_RATE_LIMIT = 3;

/** Length of the rate-limit window, in seconds. */
const FLXLM_CONTACT_RATE_WINDOW = 10 * MINUTE_IN_SECONDS;

/**
 * Senders whose submissions are thrown out: no email to anyone, the normal thanks page.
 * Exact addresses, lower case. Add one when the same address keeps getting past the
 * lead screen with spam (shswanson/fldn#1638).
 */
const FLXLM_CONTACT_BLOCKED_SENDERS = array(
	// Four unrelated pitches 2026-04 to 2026-12: a healthcare job "for your medical
	// practice", AI agents for $50 a month, and twice "are you hiring".
	'jenny.fraser@myyahoo.com',
);

/** Longest "anything else" message we keep, in characters. Matches the textarea maxlength. */
const FLXLM_CONTACT_MESSAGE_MAX = 2000;

/**
 * The visitor's IP address, or '' when none can be read.
 *
 * The site sits behind Cloudflare, where REMOTE_ADDR can be a Cloudflare edge
 * shared by many visitors, so the connecting-IP header is preferred when present.
 *
 * @return string
 */
function flxlm_contact_client_ip() {
	foreach ( array( 'HTTP_CF_CONNECTING_IP', 'REMOTE_ADDR' ) as $key ) {
		if ( empty( $_SERVER[ $key ] ) || ! is_string( $_SERVER[ $key ] ) ) {
			continue;
		}
		$ip = trim( sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) );
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return $ip;
		}
	}

	return '';
}

/**
 * Hash of the visitor's IP address; '' when there is no address.
 *
 * Used for the rate-limit key and the log line, so neither the options table
 * nor the error log becomes a list of visitors' addresses.
 *
 * @return string
 */
function flxlm_contact_ip_hash() {
	$ip = flxlm_contact_client_ip();

	return '' === $ip ? '' : hash( 'sha256', $ip );
}

/**
 * Leave a trace for a submission we dropped on purpose.
 *
 * @param string $reason honeypot|too_fast|blocked_sender|rate_limit.
 */
function flxlm_contact_log_drop( $reason ) {
	$hash = flxlm_contact_ip_hash();
	error_log( 'flxlm_contact: dropped ' . $reason . ' ip_hash=' . ( '' === $hash ? 'none' : substr( $hash, 0, 8 ) ) );
}

/**
 * Whether this email address is on the block list.
 *
 * @param string $email Sanitized email from the form.
 * @return bool
 */
function flxlm_contact_sender_blocked( $email ) {
	return in_array( strtolower( trim( (string) $email ) ), FLXLM_CONTACT_BLOCKED_SENDERS, true );
}

/**
 * Send the visitor to the normal "thanks" banner. Never returns.
 *
 * Used for real submissions and for every silent drop, so a bot cannot tell
 * the two apart.
 */
function flxlm_contact_redirect_success() {
	$redirect = add_query_arg( 'contact', 'success', wp_get_referer() ? wp_get_referer() : home_url( '/contact/' ) );
	wp_safe_redirect( $redirect . '#review' );
	exit;
}

/**
 * Check, and consume, this visitor's rate limit.
 *
 * A fixed window that opens at the visitor's first submission. A refused attempt
 * does NOT extend the window, so hammering the form after being blocked cannot
 * hold the block open, and a real person behind a shared office address gets
 * back in when the window ends.
 *
 * Fails open: with no readable IP address, nothing is limited.
 *
 * @return bool True when the submission may go ahead.
 */
function flxlm_contact_check_rate_limit() {
	$hash = flxlm_contact_ip_hash();
	if ( '' === $hash ) {
		return true;
	}

	$key   = 'flxlm_contact_rl_' . $hash;
	$now   = time();
	$state = get_transient( $key );
	$count = ( is_array( $state ) && isset( $state['n'], $state['t'] ) ) ? (int) $state['n'] : 0;
	$start = ( $count > 0 ) ? (int) $state['t'] : $now;

	// A window that has already run out starts over.
	if ( $now - $start >= FLXLM_CONTACT_RATE_WINDOW ) {
		$count = 0;
		$start = $now;
	}

	if ( $count >= FLXLM_CONTACT_RATE_LIMIT ) {
		return false;
	}

	set_transient(
		$key,
		array(
			'n' => $count + 1,
			't' => $start,
		),
		max( 1, FLXLM_CONTACT_RATE_WINDOW - ( $now - $start ) )
	);

	return true;
}

/*
 * The lead screen. The bot traps above stop scripts, but not the people and
 * tools that fill the form in by hand to sell to FLX (call-back services, SEO
 * and website offers, "family office" openers, crypto links). Every one of those
 * reached the sales director as "New lead to assign" until 2026-12-08.
 *
 * So each submission that passes the traps is put to the FLX mail relay
 * Worker's /classify route, which asks Cloudflare's Clef model whether the
 * sender looks like a customer (fldn#1638; the question, the bar and how it was
 * tested are in the Worker's mail-relay/src/classify.js). A held-back lead is
 * never thrown away: it goes to the site admin with a subject a Gmail filter
 * files out of the inbox, so a real lead caught by mistake can still be found.
 *
 * It fails open. With no relay configured, a timeout, an error or an answer it
 * does not recognize, the lead goes to the sales director exactly as before.
 */

/** Seconds to wait for the screen before sending the lead through unscreened. */
const FLXLM_CONTACT_SCREEN_TIMEOUT = 6;

/** Subject prefix of held-back leads. A Gmail filter on the admin mailbox keys on it. */
const FLXLM_CONTACT_FILTERED_SUBJECT = 'Website spam check held back';

/**
 * Ask the lead screen about one submission.
 *
 * @param array $data Sanitized submission from flxlm_handle_contact_submit().
 * @return array|null {screen, verdict, customer} or null when it could not say.
 */
function flxlm_contact_screen( array $data ) {
	if ( ! function_exists( 'flxlm_relay_post' ) || ! function_exists( 'flxlm_relay_url' ) ) {
		error_log( 'flxlm_contact: screen skipped (mail relay plugin missing)' );
		return null;
	}
	$url = flxlm_relay_url( '/classify' );
	if ( '' === $url ) {
		error_log( 'flxlm_contact: screen skipped (relay not configured)' );
		return null;
	}

	// Pages cached from before 2026-11-21 post the old "holding back" box instead.
	$message = trim( $data['message'] . "\n" . $data['holding_back'] );

	$response = flxlm_relay_post(
		$url,
		array(
			'name'     => $data['name'],
			'business' => $data['business_name'],
			'email'    => $data['email'],
			'phone'    => $data['phone'],
			'message'  => $message,
		),
		FLXLM_CONTACT_SCREEN_TIMEOUT
	);

	if ( is_wp_error( $response ) ) {
		error_log( 'flxlm_contact: screen failed (' . $response->get_error_code() . '); sending unscreened' );
		return null;
	}
	$code    = (int) wp_remote_retrieve_response_code( $response );
	$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	if ( 200 !== $code || ! is_array( $decoded ) || true !== ( $decoded['ok'] ?? null )
		|| ! in_array( $decoded['screen'] ?? null, array( 'pass', 'filter' ), true )
		|| ! is_numeric( $decoded['customer'] ?? null ) ) {
		error_log( 'flxlm_contact: screen failed (HTTP ' . $code . '); sending unscreened' );
		return null;
	}

	return array(
		'screen'   => $decoded['screen'],
		'verdict'  => is_string( $decoded['verdict'] ?? null ) ? sanitize_key( $decoded['verdict'] ) : '',
		'customer' => (float) $decoded['customer'],
	);
}

/**
 * The screen's answer as one line a person can read.
 *
 * @param array|null $screen From flxlm_contact_screen().
 * @return string
 */
function flxlm_contact_screen_line( $screen ) {
	if ( ! is_array( $screen ) ) {
		return 'Spam check: not available, sent unscreened';
	}
	$kinds = array(
		'customer' => 'looks like a customer',
		'vendor'   => 'looks like a sales pitch to FLX',
		'junk'     => 'looks like a bot or scam',
	);
	$kind = $kinds[ $screen['verdict'] ] ?? 'unclear';
	return sprintf( 'Spam check: %s (%d%% chance it is a customer)', $kind, (int) round( $screen['customer'] * 100 ) );
}

/**
 * The lead itself, as plain text: the same block in the lead email and the held-back copy.
 *
 * @param array $data Sanitized submission.
 * @return string
 */
function flxlm_contact_lead_text( array $data ) {
	$body  = "Name: {$data['name']}\n";
	$body .= "Business: {$data['business_name']}\n";
	$body .= "Email: {$data['email']}\n";
	$body .= "Phone: {$data['phone']}\n";

	// The optional "anything else" box, on its own lines so its line breaks survive.
	if ( '' !== $data['message'] ) {
		$body .= "Details:\n{$data['message']}\n";
	}
	$body .= "\n";

	// Older cached pages may still send these; include them only when filled in.
	$extras = array(
		'holding_back'  => 'Holding the business back',
		'business_type' => 'Kind of business',
		'annual_spend'  => 'Annual marketing spend',
		'interest'      => 'Interest',
	);
	foreach ( $extras as $key => $label ) {
		if ( '' !== $data[ $key ] ) {
			$body .= "{$label}: {$data[ $key ]}\n";
		}
	}

	$body .= "Source page: {$data['source_page']}\n";
	$body .= "UTM source: {$data['utm_source']}\n";
	$body .= "UTM medium: {$data['utm_medium']}\n";
	$body .= "UTM campaign: {$data['utm_campaign']}\n";

	return $body;
}

/**
 * Send one lead email as "FLX Website Leads".
 *
 * Names the sender for this one send, then takes the filter off again so no other
 * mail in the request is renamed. Same add/remove pattern as the careers mail
 * (plugin/flxlm-ats/inc/notify.php). The flxlm-mail mu-plugin reads this same
 * filter when it relays the mail through Google, so the name holds either way.
 *
 * @param string   $to      Recipient.
 * @param string   $subject Subject.
 * @param string   $body    Plain-text body.
 * @param string[] $headers Extra headers.
 */
function flxlm_contact_mail( $to, $subject, $body, array $headers ) {
	$lead_from_name = function () {
		return 'FLX Website Leads';
	};
	add_filter( 'wp_mail_from_name', $lead_from_name );
	wp_mail( $to, $subject, $body, $headers );
	remove_filter( 'wp_mail_from_name', $lead_from_name );
}

/**
 * Render the contact form (the free local marketing review request).
 */
function flxlm_render_contact_form() {
	$action = flxlm_get_form_action();
	$nonce_action = 'flxlm_contact_form';
	?>
	<form class="flxlm-form" method="post" action="<?php echo esc_url( $action ); ?>">
		<?php wp_nonce_field( $nonce_action, 'flxlm_form_nonce' ); ?>
		<input type="hidden" name="action" value="flxlm_contact_submit" />
		<?php
		// Pages can be served from cache, so this time may be hours old. That is safe:
		// an old time only ever makes the visitor look slower, never faster, and the
		// handler lets a missing, garbled or future time straight through.
		?>
		<input type="hidden" name="rendered_at" value="<?php echo esc_attr( time() ); ?>" />
		<input type="hidden" name="source_page" value="<?php echo esc_attr( get_the_title() . ' (' . get_permalink() . ')' ); ?>" />
<?php foreach ( flxlm_form_utm_keys() as $utm_key ) : ?>
		<input type="hidden" name="<?php echo esc_attr( $utm_key ); ?>" value="<?php echo esc_attr( sanitize_text_field( wp_unslash( $_GET[ $utm_key ] ?? '' ) ) ); ?>" />
<?php endforeach; ?>

		<?php
		// The honeypot. Moved off-screen by CSS (not display:none, which bots skip),
		// hidden from screen readers by aria-hidden and taken out of the tab order.
		// Bots fill every field they find; people never see this one.
		?>
		<div class="flxlm-form__hp" aria-hidden="true">
			<label for="flxlm-website">Website</label>
			<input type="text" id="flxlm-website" name="website" tabindex="-1" autocomplete="off" />
		</div>

		<div class="flxlm-form__row flxlm-form__row--two">
			<div class="flxlm-form__field">
				<label for="flxlm-name">Your Name <span aria-hidden="true">*</span></label>
				<input type="text" id="flxlm-name" name="name" autocomplete="name" required />
			</div>
			<div class="flxlm-form__field">
				<label for="flxlm-business">Business Name <span aria-hidden="true">*</span></label>
				<input type="text" id="flxlm-business" name="business_name" autocomplete="organization" required />
			</div>
		</div>

		<div class="flxlm-form__row flxlm-form__row--two">
			<div class="flxlm-form__field">
				<label for="flxlm-email">Email <span aria-hidden="true">*</span></label>
				<input type="email" id="flxlm-email" name="email" autocomplete="email" required />
			</div>
			<div class="flxlm-form__field">
				<label for="flxlm-phone">Phone</label>
				<input type="tel" id="flxlm-phone" name="phone" autocomplete="tel" />
			</div>
		</div>

		<div class="flxlm-form__row">
			<div class="flxlm-form__field">
				<label for="flxlm-message">Anything else we should know? (optional)</label>
				<textarea id="flxlm-message" name="message" rows="4" maxlength="<?php echo esc_attr( FLXLM_CONTACT_MESSAGE_MAX ); ?>"></textarea>
			</div>
		</div>

		<div class="flxlm-form__row">
			<button type="submit" class="flx-btn">Request My Free Review</button>
		</div>
	</form>
	<script>
	// Pages can be served from cache, so fill the campaign fields from the address bar too.
	(function () {
		var q = new URLSearchParams(window.location.search);
		['utm_source', 'utm_medium', 'utm_campaign'].forEach(function (k) {
			var f = document.querySelector('.flxlm-form input[name="' + k + '"]');
			if (f && !f.value && q.get(k)) { f.value = q.get(k); }
		});
	})();
	</script>
	<?php
}

/**
 * Handle form submission (admin-post fallback).
 */
function flxlm_handle_contact_submit() {
	if ( ! isset( $_POST['flxlm_form_nonce'] ) || ! wp_verify_nonce( $_POST['flxlm_form_nonce'], 'flxlm_contact_form' ) ) {
		wp_die( 'Security check failed.', 'Error', array( 'response' => 403 ) );
	}

	// --- Bot checks. Each answers with the normal "thanks" page and sends nothing. ---

	// A filled honeypot. A text box with anything in it (or a posted array) is a bot.
	$trap = $_POST['website'] ?? '';
	if ( is_array( $trap ) || '' !== trim( (string) $trap ) ) {
		flxlm_contact_log_drop( 'honeypot' );
		flxlm_contact_redirect_success();
	}

	// Returned faster than a person can type. Fails open: only a plain whole-number
	// time that is in the past and under FLXLM_CONTACT_MIN_DWELL seconds old counts.
	// A missing, garbled or future time (or a page cached for hours) lets it through.
	$rendered_at = $_POST['rendered_at'] ?? '';
	if ( is_string( $rendered_at ) && ctype_digit( $rendered_at ) && strlen( $rendered_at ) <= 12 ) {
		$elapsed = time() - (int) $rendered_at;
		if ( $elapsed >= 0 && $elapsed < FLXLM_CONTACT_MIN_DWELL ) {
			flxlm_contact_log_drop( 'too_fast' );
			flxlm_contact_redirect_success();
		}
	}

	// --- A real submission. ---

	// The form asks for one name field. Pages served from cache before 2026-11-21
	// may still post first_name/last_name and the longer question set, so accept both.
	$full_name = trim( sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ) );
	if ( '' === $full_name ) {
		$full_name = trim( sanitize_text_field( wp_unslash( ( $_POST['first_name'] ?? '' ) . ' ' . ( $_POST['last_name'] ?? '' ) ) ) );
	}
	$name_parts = preg_split( '/\s+/', $full_name, 2 );

	$data = array(
		'name'          => $full_name,
		'first_name'    => $name_parts[0] ?? '',
		'last_name'     => $name_parts[1] ?? '',
		'email'         => sanitize_email( wp_unslash( $_POST['email'] ?? '' ) ),
		'phone'         => sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) ),
		'business_name' => sanitize_text_field( wp_unslash( $_POST['business_name'] ?? '' ) ),
		'interest'      => sanitize_text_field( wp_unslash( $_POST['interest'] ?? '' ) ),
		'holding_back'  => sanitize_textarea_field( wp_unslash( $_POST['holding_back'] ?? '' ) ),
		'business_type' => sanitize_text_field( wp_unslash( $_POST['business_type'] ?? '' ) ),
		'annual_spend'  => sanitize_text_field( wp_unslash( $_POST['annual_spend'] ?? '' ) ),
		'message'       => sanitize_textarea_field( wp_unslash( $_POST['message'] ?? '' ) ),
		'source_page'   => sanitize_text_field( wp_unslash( $_POST['source_page'] ?? '' ) ),
		'utm_source'    => sanitize_text_field( wp_unslash( $_POST['utm_source'] ?? '' ) ),
		'utm_medium'    => sanitize_text_field( wp_unslash( $_POST['utm_medium'] ?? '' ) ),
		'utm_campaign'  => sanitize_text_field( wp_unslash( $_POST['utm_campaign'] ?? '' ) ),
	);

	// Keep the optional message to the length the form allows. Browsers send line
	// breaks as CRLF, so count each as one character before trimming.
	$data['message'] = mb_substr( str_replace( "\r\n", "\n", $data['message'] ), 0, FLXLM_CONTACT_MESSAGE_MAX );

	// Only accept a spend answer from the list we offered.
	if ( ! in_array( $data['annual_spend'], flxlm_form_spend_options(), true ) ) {
		$data['annual_spend'] = '';
	}

	// The browser enforces the required fields; check again here for anyone who bypasses it.
	if ( '' === $data['name'] || ! is_email( $data['email'] ) ) {
		$back = wp_get_referer() ? wp_get_referer() : home_url( '/contact/' );
		wp_safe_redirect( add_query_arg( 'contact', 'missing', remove_query_arg( 'contact', $back ) ) . '#review' );
		exit;
	}

	// A sender on the block list: thrown out before the screen, so nobody gets an email.
	if ( flxlm_contact_sender_blocked( $data['email'] ) ) {
		flxlm_contact_log_drop( 'blocked_sender' );
		flxlm_contact_redirect_success();
	}

	// Too many from one visitor. Checked after the required fields so a person who
	// mistyped one is not charged for it, and before the email so a flood sends nothing.
	if ( ! flxlm_contact_check_rate_limit() ) {
		flxlm_contact_log_drop( 'rate_limit' );
		flxlm_contact_redirect_success();
	}

	$to     = flxlm_get_lead_assigner();
	$who    = '' !== $data['business_name'] ? $data['business_name'] : $data['name'];
	$source = '' !== $data['utm_source'] ? $data['utm_source'] : 'direct';
	$screen = flxlm_contact_screen( $data );

	// Held back by the screen: to the admin only, under a subject a Gmail filter
	// files away. The visitor sees the normal thanks page.
	if ( is_array( $screen ) && 'filter' === $screen['screen'] ) {
		error_log( sprintf( 'flxlm_contact: filtered %s customer=%.3f ip_hash=%s', $screen['verdict'], $screen['customer'], substr( flxlm_contact_ip_hash(), 0, 8 ) ) );
		$body  = 'The website spam check kept this away from ' . $to . ". Nothing to do.\n";
		$body .= 'If it is a real lead, forward it to ' . $to . ".\n\n";
		$body .= flxlm_contact_screen_line( $screen ) . "\n\n";
		$body .= flxlm_contact_lead_text( $data );
		flxlm_contact_mail(
			get_option( 'admin_email' ),
			FLXLM_CONTACT_FILTERED_SUBJECT . ': ' . $who . ' (' . $screen['verdict'] . ')',
			$body,
			array()
		);
		do_action( 'flxlm_contact_filtered', $data, $screen );
		flxlm_contact_redirect_success();
	}

	// Every other lead goes to the assigner, who picks a rep and replies to all. Scott stays copied.
	$subject = 'New lead to assign: ' . $who . ' (' . $source . ')';
	$headers = array(
		'Cc: ' . get_option( 'admin_email' ),
		// Reply-To is the assigner and the copied admin, never the customer. The body
		// asks the assigner to "reply-all with who has it"; with the customer as
		// Reply-To that reply-all would go straight to them. Their email is in the body.
		'Reply-To: ' . $to . ', ' . get_option( 'admin_email' ),
	);

	$body  = "Please assign this lead to a rep and reply-all with who has it.\n";
	$body .= "The form only asks for the basics; the rep gets the details on the first call.\n\n";
	$body .= flxlm_contact_lead_text( $data );
	$body .= flxlm_contact_screen_line( $screen ) . "\n";

	flxlm_contact_mail( $to, $subject, $body, $headers );

	// inc/lead-record.php listens here (and to flxlm_contact_filtered above) to keep the permanent record.
	do_action( 'flxlm_contact_submitted', $data, $screen );

	// Redirect back to contact page with success flag.
	flxlm_contact_redirect_success();
}
add_action( 'admin_post_flxlm_contact_submit', 'flxlm_handle_contact_submit' );
add_action( 'admin_post_nopriv_flxlm_contact_submit', 'flxlm_handle_contact_submit' );
