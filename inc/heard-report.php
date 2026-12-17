<?php
/**
 * The reception-report form on /heard/ (fldn#3260).
 *
 * A listener far away who heard one of our stations fills in the details a DX
 * reception report carries (station, date, UTC time, frequency, where they were,
 * receiver, what they heard) and can attach a recording and up to three photos.
 * Each report is emailed through the site's mail relay (mu-plugins/flxlm-mail.php)
 * to Ashly, Scott copied, with Reply-To set to the listener so the confirmation
 * is a plain reply. The email is the only record; nothing is stored in the database.
 *
 * Spam handling is the contact form's (inc/forms.php): the honeypot field
 * `website`, the four-second fill check and the shared per-IP rate limit. Every
 * trap answers with the normal thank-you page and sends nothing; drops are
 * logged as `flxlm_heard: dropped <reason>`. The contact form's lead screen is
 * not used: it asks "customer or sales pitch", which is the wrong question here.
 *
 * Uploads go to one folder under uploads whose name carries a random key kept in
 * the option flxlm_heard_upload_key, each file under a random name. Only
 * recordings (mp3, wav, m4a, ogg) and photos (jpg, png, webp) are kept, each
 * proved by its first bytes, never by its name or the browser's word. The web
 * server refuses to run PHP anywhere under uploads (nginx site config).
 *
 * To test without writing to Ashly, point the report at the admin mailbox first:
 *   wp option update flxlm_heard_report_to "$(wp option get admin_email)"
 * and `wp option delete flxlm_heard_report_to` afterwards.
 *
 * @package flxlm
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Largest recording we accept, in bytes. */
const FLXLM_HEARD_AUDIO_MAX = 20 * MB_IN_BYTES;

/** Largest photo we accept, in bytes. */
const FLXLM_HEARD_PHOTO_MAX = 10 * MB_IN_BYTES;

/** Most photos per report. */
const FLXLM_HEARD_PHOTO_COUNT = 3;

/** Longest "what you heard" text we keep, in characters. Matches the textarea maxlength. */
const FLXLM_HEARD_TEXT_MAX = 4000;

/** Who is copied on every report. */
const FLXLM_HEARD_REPORT_CC = 'scott@totib.com';

/**
 * Stations a listener can pick. Calls, dials and cities from ~/fldn/stations/registry.json.
 *
 * @return array call sign => array( label, frequency )
 */
function flxlm_heard_report_stations() {
	return array(
		'WFLR' => array( 'WFLR 1570 AM, Dundee NY (Finger Lakes Country)', '1570 kHz' ),
		'WCGR' => array( 'WCGR 1550 AM, Canandaigua NY (The Lake)', '1550 kHz' ),
		'WGVA' => array( 'WGVA 1240 AM, Geneva NY', '1240 kHz' ),
		'WAUB' => array( 'WAUB 1590 AM, Auburn NY', '1590 kHz' ),
		'other' => array( 'Another of our stations, or one of our FM signals', '' ),
	);
}

/**
 * Who gets every reception report.
 *
 * Priority: FLXLM_HEARD_REPORT_TO constant > flxlm_heard_report_to option > Ashly.
 *
 * @return string
 */
function flxlm_heard_report_to() {
	$to = '';
	if ( defined( 'FLXLM_HEARD_REPORT_TO' ) && FLXLM_HEARD_REPORT_TO ) {
		$to = FLXLM_HEARD_REPORT_TO;
	} else {
		$to = get_option( 'flxlm_heard_report_to', '' );
	}

	return is_email( $to ) ? $to : 'ashly@totib.com';
}

/**
 * Accepted uploads: extension => first-bytes test and the MIME types finfo may report.
 *
 * @return array<string,array>
 */
function flxlm_heard_upload_types() {
	return array(
		'audio' => array(
			'mp3'  => array( 'audio/mpeg', 'audio/mp3', 'audio/x-mpeg', 'application/octet-stream' ),
			'wav'  => array( 'audio/wav', 'audio/x-wav', 'audio/wave', 'audio/vnd.wave' ),
			'm4a'  => array( 'audio/mp4', 'audio/x-m4a', 'audio/m4a', 'video/mp4', 'application/mp4' ),
			'ogg'  => array( 'audio/ogg', 'application/ogg', 'audio/x-ogg', 'video/ogg' ),
		),
		'photo' => array(
			'jpg'  => array( 'image/jpeg' ),
			'png'  => array( 'image/png' ),
			'webp' => array( 'image/webp' ),
		),
	);
}

/**
 * Whether the first bytes of a file are the format its extension claims.
 *
 * @param string $head First 16 bytes.
 * @param string $ext  Normalized extension.
 * @return bool
 */
function flxlm_heard_magic_matches( $head, $ext ) {
	switch ( $ext ) {
		case 'mp3':
			// An ID3 tag, or straight into an MPEG audio frame (11 sync bits).
			return 0 === strncmp( $head, 'ID3', 3 )
				|| ( strlen( $head ) >= 2 && 0xFF === ord( $head[0] ) && 0xE0 === ( ord( $head[1] ) & 0xE0 ) );
		case 'wav':
			return 0 === strncmp( $head, 'RIFF', 4 ) && 'WAVE' === substr( $head, 8, 4 );
		case 'm4a':
			return 'ftyp' === substr( $head, 4, 4 );
		case 'ogg':
			return 0 === strncmp( $head, 'OggS', 4 );
		case 'jpg':
			return 0 === strncmp( $head, "\xFF\xD8\xFF", 3 );
		case 'png':
			return 0 === strncmp( $head, "\x89PNG\r\n\x1A\n", 8 );
		case 'webp':
			return 0 === strncmp( $head, 'RIFF', 4 ) && 'WEBP' === substr( $head, 8, 4 );
	}

	return false;
}

/**
 * The private upload folder, created on first use.
 *
 * @return array|WP_Error {dir, url}
 */
function flxlm_heard_upload_dir() {
	$key = (string) get_option( 'flxlm_heard_upload_key', '' );
	if ( ! preg_match( '/^[a-f0-9]{32}$/', $key ) ) {
		$key = bin2hex( random_bytes( 16 ) );
		update_option( 'flxlm_heard_upload_key', $key, false );
	}

	$up = wp_upload_dir( null, false );
	if ( ! empty( $up['error'] ) ) {
		return new WP_Error( 'flxlm_heard_no_uploads', $up['error'] );
	}

	$dir = trailingslashit( $up['basedir'] ) . 'reception-reports-' . $key;
	if ( ! wp_mkdir_p( $dir ) ) {
		return new WP_Error( 'flxlm_heard_no_uploads', 'could not create the upload folder' );
	}
	// No folder listing, even on a server that allows it.
	if ( ! file_exists( $dir . '/index.html' ) ) {
		file_put_contents( $dir . '/index.html', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	return array(
		'dir' => $dir,
		'url' => trailingslashit( $up['baseurl'] ) . 'reception-reports-' . $key,
	);
}

/**
 * The files posted under one field, as a list of $_FILES-style entries.
 *
 * Skips empty file inputs. Works for single (name="x") and multiple (name="x[]") fields.
 *
 * @param string $field Field name.
 * @return array[]
 */
function flxlm_heard_posted_files( $field ) {
	if ( empty( $_FILES[ $field ] ) || ! is_array( $_FILES[ $field ] ) ) {
		return array();
	}
	$f = $_FILES[ $field ];
	if ( ! is_array( $f['name'] ) ) {
		$f = array(
			'name'     => array( $f['name'] ),
			'tmp_name' => array( $f['tmp_name'] ),
			'error'    => array( $f['error'] ),
			'size'     => array( $f['size'] ),
		);
	}

	$files = array();
	foreach ( array_keys( $f['name'] ) as $i ) {
		if ( UPLOAD_ERR_NO_FILE === (int) $f['error'][ $i ] ) {
			continue;
		}
		$files[] = array(
			'name'     => (string) $f['name'][ $i ],
			'tmp_name' => (string) $f['tmp_name'][ $i ],
			'error'    => (int) $f['error'][ $i ],
		);
	}

	return $files;
}

/**
 * Prove one upload is a recording or photo we accept. Stores nothing.
 *
 * @param array  $file One entry from flxlm_heard_posted_files().
 * @param string $kind audio|photo.
 * @return string|WP_Error The normalized extension, or an error whose code is the
 *                         ?report= value shown to the listener.
 */
function flxlm_heard_check_upload( array $file, $kind ) {
	$max = 'audio' === $kind ? FLXLM_HEARD_AUDIO_MAX : FLXLM_HEARD_PHOTO_MAX;

	if ( UPLOAD_ERR_INI_SIZE === $file['error'] || UPLOAD_ERR_FORM_SIZE === $file['error'] ) {
		return new WP_Error( $kind . '_big' );
	}
	if ( UPLOAD_ERR_OK !== $file['error'] || '' === $file['tmp_name'] || ! is_uploaded_file( $file['tmp_name'] ) ) {
		return new WP_Error( 'upload_failed' );
	}

	$size = (int) filesize( $file['tmp_name'] );
	if ( $size <= 0 ) {
		return new WP_Error( 'upload_failed' );
	}
	if ( $size > $max ) {
		return new WP_Error( $kind . '_big' );
	}

	$ext   = strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) );
	$ext   = 'jpeg' === $ext ? 'jpg' : $ext;
	$types = flxlm_heard_upload_types()[ $kind ];
	if ( ! isset( $types[ $ext ] ) ) {
		return new WP_Error( $kind . '_type' );
	}

	// The file itself, not its name: first bytes, then what finfo reads.
	$handle = fopen( $file['tmp_name'], 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	$head   = $handle ? (string) fread( $handle, 16 ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
	if ( $handle ) {
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}
	if ( ! flxlm_heard_magic_matches( $head, $ext ) ) {
		return new WP_Error( $kind . '_type' );
	}

	if ( function_exists( 'finfo_open' ) ) {
		$finfo = finfo_open( FILEINFO_MIME_TYPE );
		if ( $finfo ) {
			$real = finfo_file( $finfo, $file['tmp_name'] );
			finfo_close( $finfo );
			if ( $real && ! in_array( $real, $types[ $ext ], true ) ) {
				return new WP_Error( $kind . '_type' );
			}
		}
	}

	// A photo must also open as an image.
	if ( 'photo' === $kind && ! wp_getimagesize( $file['tmp_name'] ) ) {
		return new WP_Error( 'photo_type' );
	}

	return $ext;
}

/**
 * Move a checked upload into the private folder under a random name.
 *
 * @param array  $file One entry from flxlm_heard_posted_files().
 * @param string $ext  Extension from flxlm_heard_check_upload().
 * @param array  $dest From flxlm_heard_upload_dir().
 * @return string|WP_Error Public URL of the stored file.
 */
function flxlm_heard_store_upload( array $file, $ext, array $dest ) {
	$name = gmdate( 'Y-m-d' ) . '-' . bin2hex( random_bytes( 12 ) ) . '.' . $ext;
	$path = $dest['dir'] . '/' . $name;
	if ( ! move_uploaded_file( $file['tmp_name'], $path ) ) {
		return new WP_Error( 'upload_failed' );
	}
	chmod( $path, 0644 ); // phpcs:ignore WordPress.WP.AlternativeFunctions

	return $dest['url'] . '/' . $name;
}

/**
 * Leave a trace for a report we dropped on purpose. Same line shape as the contact form.
 *
 * @param string $reason honeypot|too_fast|rate_limit.
 */
function flxlm_heard_log_drop( $reason ) {
	$hash = flxlm_contact_ip_hash();
	error_log( 'flxlm_heard: dropped ' . $reason . ' ip_hash=' . ( '' === $hash ? 'none' : substr( $hash, 0, 8 ) ) );
}

/**
 * Back to /heard/ with a ?report= state. Never returns.
 *
 * @param string $state sent, or an error code from the handler.
 */
function flxlm_heard_redirect( $state ) {
	$back = wp_get_referer() ? wp_get_referer() : home_url( '/heard/' );
	$back = remove_query_arg( 'report', $back );
	wp_safe_redirect( add_query_arg( 'report', $state, strtok( $back, '#' ) ) . '#report' );
	exit;
}

/**
 * Send one report as "FLX Reception Reports".
 *
 * Same add/remove filter pattern as flxlm_contact_mail(): the name holds for this
 * send only, and the flxlm-mail relay reads the same filter.
 *
 * @param string   $to      Recipient.
 * @param string   $subject Subject.
 * @param string   $body    Plain-text body.
 * @param string[] $headers Extra headers.
 * @return bool
 */
function flxlm_heard_mail( $to, $subject, $body, array $headers ) {
	$from_name = function () {
		return 'FLX Reception Reports';
	};
	add_filter( 'wp_mail_from_name', $from_name );
	$sent = wp_mail( $to, $subject, $body, $headers );
	remove_filter( 'wp_mail_from_name', $from_name );

	return $sent;
}

/**
 * The message shown above the form for each ?report= state.
 *
 * @param string $state Value of ?report=.
 * @return string '' when there is nothing to show.
 */
function flxlm_heard_report_notice( $state ) {
	$audio_mb = (int) ( FLXLM_HEARD_AUDIO_MAX / MB_IN_BYTES );
	$photo_mb = (int) ( FLXLM_HEARD_PHOTO_MAX / MB_IN_BYTES );
	$notices  = array(
		'missing'       => 'Please fill in every required field, then send it again.',
		'audio_big'     => "That recording is over {$audio_mb} MB. Please send a shorter clip, or paste a link to it instead.",
		'audio_type'    => 'We could not read that recording. Please send an MP3, WAV, M4A or OGG file, or paste a link to it.',
		'photo_big'     => "One of the photos is over {$photo_mb} MB. Please send a smaller copy.",
		'photo_type'    => 'We could not read one of the photos. Please send JPG, PNG or WebP images.',
		'photo_count'   => 'Please send no more than ' . FLXLM_HEARD_PHOTO_COUNT . ' photos.',
		'too_big'       => 'Those files were too large to send together. Please send a shorter recording or fewer photos.',
		'upload_failed' => 'A file did not upload completely. Please try again.',
		'not_sent'      => 'Something went wrong on our side and your report did not go through. Please try again in a few minutes.',
	);

	return $notices[ $state ] ?? '';
}

/**
 * Render the reception-report form, or the thank-you note after a report is sent.
 */
function flxlm_render_heard_report_form() {
	$state = isset( $_GET['report'] ) ? sanitize_key( wp_unslash( $_GET['report'] ) ) : '';

	if ( 'sent' === $state ) {
		?>
		<div class="flxlm-form-success" role="status">
			Thank you. Your reception report is on its way to us. We will check it against our station log and reply by email with a confirmation.
		</div>
		<p><a href="<?php echo esc_url( home_url( '/heard/#report' ) ); ?>">Send another report</a></p>
		<?php
		return;
	}

	$notice = flxlm_heard_report_notice( $state );
	if ( '' !== $notice ) {
		?>
		<div class="flxlm-form-error" role="alert"><?php echo esc_html( $notice ); ?></div>
		<?php
	}

	// The action rides in the address as well as the body: when a request is larger than
	// the server allows, PHP empties the body, and admin-post.php would not know whose it is.
	$action = add_query_arg( 'action', 'flxlm_heard_report', flxlm_get_form_action() );
	?>
	<form class="flxlm-form hw-form" method="post" action="<?php echo esc_url( $action ); ?>" enctype="multipart/form-data">
		<?php wp_nonce_field( 'flxlm_heard_report', 'flxlm_form_nonce' ); ?>
		<input type="hidden" name="action" value="flxlm_heard_report" />
		<?php // May be hours old on a cached page; that only ever makes a visitor look slower. ?>
		<input type="hidden" name="rendered_at" value="<?php echo esc_attr( time() ); ?>" />

		<?php // The honeypot: off-screen, hidden from screen readers, out of the tab order. ?>
		<div class="flxlm-form__hp" aria-hidden="true">
			<label for="hw-website">Website</label>
			<input type="text" id="hw-website" name="website" tabindex="-1" autocomplete="off" />
		</div>

		<fieldset class="hw-form__group">
			<legend>What you heard</legend>
			<div class="flxlm-form__row flxlm-form__row--two">
				<div class="flxlm-form__field">
					<label for="hw-station">Station heard <span aria-hidden="true">*</span></label>
					<select id="hw-station" name="station" required>
						<option value="">Choose a station</option>
						<?php foreach ( flxlm_heard_report_stations() as $call => $s ) : ?>
							<option value="<?php echo esc_attr( $call ); ?>" data-freq="<?php echo esc_attr( $s[1] ); ?>"><?php echo esc_html( $s[0] ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="flxlm-form__field" id="hw-station-other-wrap">
					<label for="hw-station-other">If another station or FM, which one?</label>
					<input type="text" id="hw-station-other" name="station_other" maxlength="120" placeholder="For example, W241CN 96.1 FM Penn Yan" />
				</div>
			</div>
			<div class="flxlm-form__row hw-form__three">
				<div class="flxlm-form__field">
					<label for="hw-date">Date of reception <span aria-hidden="true">*</span></label>
					<input type="date" id="hw-date" name="rx_date" required max="<?php echo esc_attr( gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ) ); ?>" />
				</div>
				<div class="flxlm-form__field">
					<label for="hw-time">Time in UTC <span aria-hidden="true">*</span></label>
					<input type="time" id="hw-time" name="rx_time" required />
				</div>
				<div class="flxlm-form__field">
					<label for="hw-freq">Frequency <span aria-hidden="true">*</span></label>
					<input type="text" id="hw-freq" name="frequency" required maxlength="40" placeholder="1570 kHz" />
				</div>
			</div>
			<div class="flxlm-form__row">
				<div class="flxlm-form__field">
					<label for="hw-heard">What you heard <span aria-hidden="true">*</span></label>
					<textarea id="hw-heard" name="heard" rows="5" required maxlength="<?php echo esc_attr( FLXLM_HEARD_TEXT_MAX ); ?>" placeholder="Program details in order: station IDs, songs, ads, announcers, weather, with the UTC time of each if you have it."></textarea>
				</div>
			</div>
		</fieldset>

		<fieldset class="hw-form__group">
			<legend>Where and how you listened</legend>
			<div class="flxlm-form__row flxlm-form__row--two">
				<div class="flxlm-form__field">
					<label for="hw-name">Your name <span aria-hidden="true">*</span></label>
					<input type="text" id="hw-name" name="name" autocomplete="name" required maxlength="120" />
				</div>
				<div class="flxlm-form__field">
					<label for="hw-email">Email <span aria-hidden="true">*</span></label>
					<input type="email" id="hw-email" name="email" autocomplete="email" required maxlength="190" />
				</div>
			</div>
			<div class="flxlm-form__row flxlm-form__row--two">
				<div class="flxlm-form__field">
					<label for="hw-town">Your town (where you were listening) <span aria-hidden="true">*</span></label>
					<input type="text" id="hw-town" name="town" autocomplete="address-level2" required maxlength="120" />
				</div>
				<div class="flxlm-form__field">
					<label for="hw-country">Country <span aria-hidden="true">*</span></label>
					<input type="text" id="hw-country" name="country" autocomplete="country-name" required maxlength="80" />
				</div>
			</div>
			<div class="flxlm-form__row flxlm-form__row--two">
				<div class="flxlm-form__field">
					<label for="hw-distance">Distance to the transmitter (optional)</label>
					<input type="text" id="hw-distance" name="distance" maxlength="60" placeholder="For example, 6,177 km" />
				</div>
				<div class="flxlm-form__field">
					<label for="hw-equipment">Receiver and antenna <span aria-hidden="true">*</span></label>
					<input type="text" id="hw-equipment" name="equipment" required maxlength="300" placeholder="For example, Perseus SDR, 300 m Beverage" />
				</div>
			</div>
		</fieldset>

		<fieldset class="hw-form__group">
			<legend>Recording and photos</legend>
			<div class="flxlm-form__row flxlm-form__row--two">
				<div class="flxlm-form__field">
					<label for="hw-recording">Recording (optional, MP3, WAV, M4A or OGG, up to <?php echo (int) ( FLXLM_HEARD_AUDIO_MAX / MB_IN_BYTES ); ?> MB)</label>
					<input type="file" id="hw-recording" name="recording" accept=".mp3,.wav,.m4a,.ogg,audio/mpeg,audio/wav,audio/mp4,audio/ogg" data-max="<?php echo esc_attr( FLXLM_HEARD_AUDIO_MAX ); ?>" />
				</div>
				<div class="flxlm-form__field">
					<label for="hw-recording-link">Or a link to your recording</label>
					<input type="url" id="hw-recording-link" name="recording_link" maxlength="500" placeholder="https://" />
				</div>
			</div>
			<div class="flxlm-form__row">
				<div class="flxlm-form__field">
					<label for="hw-photos">Photos of your setup or location (optional, up to <?php echo (int) FLXLM_HEARD_PHOTO_COUNT; ?>, JPG, PNG or WebP, <?php echo (int) ( FLXLM_HEARD_PHOTO_MAX / MB_IN_BYTES ); ?> MB each)</label>
					<input type="file" id="hw-photos" name="photos[]" multiple accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" data-max="<?php echo esc_attr( FLXLM_HEARD_PHOTO_MAX ); ?>" data-count="<?php echo esc_attr( FLXLM_HEARD_PHOTO_COUNT ); ?>" />
				</div>
			</div>
			<p class="hw-form__file-error" id="hw-file-error" role="alert" hidden></p>
		</fieldset>

		<div class="flxlm-form__row">
			<label class="hw-form__check" for="hw-permission">
				<input type="checkbox" id="hw-permission" name="permission" value="yes" />
				<span>You may post my name, town, photos, quote and recording on this page.</span>
			</label>
		</div>

		<p class="hw-form__note">We check every report against our station log and reply by email with a confirmation.</p>

		<div class="flxlm-form__row">
			<button type="submit" class="flx-btn">Send my reception report</button>
		</div>
	</form>
	<script>
	// Fill the frequency from the station, show the "which one" box only for "other",
	// and catch files that are too big before a long upload fails.
	(function () {
		var form = document.querySelector('.hw-form');
		if (!form) { return; }
		var station = form.querySelector('#hw-station');
		var freq = form.querySelector('#hw-freq');
		var otherWrap = form.querySelector('#hw-station-other-wrap');
		var other = form.querySelector('#hw-station-other');
		var err = form.querySelector('#hw-file-error');
		function sync() {
			var opt = station.options[station.selectedIndex];
			var isOther = station.value === 'other';
			otherWrap.hidden = !isOther;
			other.required = isOther;
			if (opt && opt.getAttribute('data-freq') && (!freq.value || freq.getAttribute('data-auto') === '1')) {
				freq.value = opt.getAttribute('data-freq');
				freq.setAttribute('data-auto', '1');
			}
		}
		freq.addEventListener('input', function () { freq.removeAttribute('data-auto'); });
		station.addEventListener('change', sync);
		sync();
		function fileProblem() {
			var rec = form.querySelector('#hw-recording');
			var pics = form.querySelector('#hw-photos');
			var mb = function (b) { return Math.round(b / 1048576) + ' MB'; };
			if (rec.files[0] && rec.files[0].size > +rec.getAttribute('data-max')) {
				return 'That recording is over ' + mb(+rec.getAttribute('data-max')) + '. Please send a shorter clip, or paste a link to it instead.';
			}
			if (pics.files.length > +pics.getAttribute('data-count')) {
				return 'Please choose no more than ' + pics.getAttribute('data-count') + ' photos.';
			}
			for (var i = 0; i < pics.files.length; i++) {
				if (pics.files[i].size > +pics.getAttribute('data-max')) {
					return pics.files[i].name + ' is over ' + mb(+pics.getAttribute('data-max')) + '. Please choose a smaller copy.';
				}
			}
			return '';
		}
		form.addEventListener('change', function (e) {
			if (e.target.type !== 'file') { return; }
			var p = fileProblem();
			err.textContent = p;
			err.hidden = !p;
		});
		form.addEventListener('submit', function (e) {
			var p = fileProblem();
			if (p) {
				e.preventDefault();
				err.textContent = p;
				err.hidden = false;
				err.scrollIntoView({ block: 'center' });
				return;
			}
			form.querySelector('button[type="submit"]').disabled = true;
		});
	})();
	</script>
	<?php
}

/**
 * Handle a reception report (admin-post).
 */
function flxlm_handle_heard_report() {
	// Larger than the server accepts: PHP threw the whole body away before we saw it.
	if ( empty( $_POST ) && empty( $_FILES ) && (int) ( $_SERVER['CONTENT_LENGTH'] ?? 0 ) > 0 ) {
		error_log( 'flxlm_heard: request over post_max_size (' . (int) $_SERVER['CONTENT_LENGTH'] . ' bytes)' );
		flxlm_heard_redirect( 'too_big' );
	}

	if ( ! isset( $_POST['flxlm_form_nonce'] ) || ! wp_verify_nonce( $_POST['flxlm_form_nonce'], 'flxlm_heard_report' ) ) {
		wp_die( 'Security check failed.', 'Error', array( 'response' => 403 ) );
	}

	// --- Bot checks, as on the contact form. Each answers "thanks" and sends nothing. ---

	$trap = $_POST['website'] ?? '';
	if ( is_array( $trap ) || '' !== trim( (string) $trap ) ) {
		flxlm_heard_log_drop( 'honeypot' );
		flxlm_heard_redirect( 'sent' );
	}

	$rendered_at = $_POST['rendered_at'] ?? '';
	if ( is_string( $rendered_at ) && ctype_digit( $rendered_at ) && strlen( $rendered_at ) <= 12 ) {
		$elapsed = time() - (int) $rendered_at;
		if ( $elapsed >= 0 && $elapsed < FLXLM_CONTACT_MIN_DWELL ) {
			flxlm_heard_log_drop( 'too_fast' );
			flxlm_heard_redirect( 'sent' );
		}
	}

	// --- The report. ---

	$text = function ( $key, $max ) {
		$v = $_POST[ $key ] ?? '';
		return is_string( $v ) ? mb_substr( trim( sanitize_text_field( wp_unslash( $v ) ) ), 0, $max ) : '';
	};

	$heard = $_POST['heard'] ?? '';
	$heard = is_string( $heard ) ? sanitize_textarea_field( wp_unslash( $heard ) ) : '';

	$data = array(
		'station'        => $text( 'station', 10 ),
		'station_other'  => $text( 'station_other', 120 ),
		'rx_date'        => $text( 'rx_date', 10 ),
		'rx_time'        => $text( 'rx_time', 8 ),
		'frequency'      => $text( 'frequency', 40 ),
		'name'           => $text( 'name', 120 ),
		'email'          => sanitize_email( $text( 'email', 190 ) ),
		'town'           => $text( 'town', 120 ),
		'country'        => $text( 'country', 80 ),
		'distance'       => $text( 'distance', 60 ),
		'equipment'      => $text( 'equipment', 300 ),
		'heard'          => mb_substr( trim( str_replace( "\r\n", "\n", $heard ) ), 0, FLXLM_HEARD_TEXT_MAX ),
		'recording_link' => esc_url_raw( $text( 'recording_link', 500 ), array( 'http', 'https' ) ),
		'permission'     => 'yes' === ( $_POST['permission'] ?? '' ),
	);

	$stations = flxlm_heard_report_stations();
	$valid    = isset( $stations[ $data['station'] ] )
		&& ( 'other' !== $data['station'] || '' !== $data['station_other'] )
		&& preg_match( '/^\d{4}-\d{2}-\d{2}$/', $data['rx_date'] )
		&& preg_match( '/^\d{2}:\d{2}(:\d{2})?$/', $data['rx_time'] )
		&& '' !== $data['frequency'] && '' !== $data['name'] && is_email( $data['email'] )
		&& '' !== $data['town'] && '' !== $data['country'] && '' !== $data['equipment']
		&& '' !== $data['heard'];
	if ( ! $valid ) {
		flxlm_heard_redirect( 'missing' );
	}

	// Prove every file before keeping any, so a bad photo never leaves a stray recording behind.
	$audio = flxlm_heard_posted_files( 'recording' );
	$audio = array_slice( $audio, 0, 1 );
	$photos = flxlm_heard_posted_files( 'photos' );
	if ( count( $photos ) > FLXLM_HEARD_PHOTO_COUNT ) {
		flxlm_heard_redirect( 'photo_count' );
	}
	$checked = array();
	foreach ( array( 'audio' => $audio, 'photo' => $photos ) as $kind => $files ) {
		foreach ( $files as $file ) {
			$ext = flxlm_heard_check_upload( $file, $kind );
			if ( is_wp_error( $ext ) ) {
				error_log( 'flxlm_heard: refused upload ' . $ext->get_error_code() );
				flxlm_heard_redirect( $ext->get_error_code() );
			}
			$checked[] = array( $kind, $file, $ext );
		}
	}

	// Too many from one visitor (the contact form's limit, shared). After the field checks
	// so a mistake is not charged, before anything is stored or sent.
	if ( ! flxlm_contact_check_rate_limit() ) {
		flxlm_heard_log_drop( 'rate_limit' );
		flxlm_heard_redirect( 'sent' );
	}

	$urls = array(
		'audio' => array(),
		'photo' => array(),
	);
	if ( $checked ) {
		$dest = flxlm_heard_upload_dir();
		if ( is_wp_error( $dest ) ) {
			error_log( 'flxlm_heard: upload folder unavailable (' . $dest->get_error_message() . ')' );
			flxlm_heard_redirect( 'upload_failed' );
		}
		foreach ( $checked as $c ) {
			$url = flxlm_heard_store_upload( $c[1], $c[2], $dest );
			if ( is_wp_error( $url ) ) {
				error_log( 'flxlm_heard: could not store an upload' );
				flxlm_heard_redirect( 'upload_failed' );
			}
			$urls[ $c[0] ][] = $url;
		}
	}

	$station = 'other' === $data['station'] ? $data['station_other'] : $stations[ $data['station'] ][0];

	$body  = "A listener sent a reception report from " . home_url( '/heard/' ) . "\n";
	$body .= "Check it against the station log, then reply to this email (it goes to the listener) with a confirmation.\n\n";
	$body .= "Station heard: {$station}\n";
	if ( 'other' !== $data['station'] && '' !== $data['station_other'] ) {
		$body .= "Other station noted: {$data['station_other']}\n";
	}
	$body .= "Date of reception: {$data['rx_date']}\n";
	$body .= "Time (UTC): {$data['rx_time']}\n";
	$body .= "Frequency: {$data['frequency']}\n";
	$body .= "Name: {$data['name']}\n";
	$body .= "Email: {$data['email']}\n";
	$body .= "Listening from: {$data['town']}, {$data['country']}\n";
	$body .= 'Distance to transmitter: ' . ( '' !== $data['distance'] ? $data['distance'] : 'not given' ) . "\n";
	$body .= "Receiver and antenna: {$data['equipment']}\n";
	$body .= "What they heard:\n{$data['heard']}\n\n";
	$body .= 'Recording file: ' . ( $urls['audio'] ? $urls['audio'][0] : 'none' ) . "\n";
	$body .= 'Recording link: ' . ( '' !== $data['recording_link'] ? $data['recording_link'] : 'none' ) . "\n";
	$body .= 'Photos: ' . ( $urls['photo'] ? "\n" . implode( "\n", $urls['photo'] ) : 'none' ) . "\n";
	$body .= 'May we post their name, town, photos, quote and recording on the page: ' . ( $data['permission'] ? 'YES' : 'NO, keep them private' ) . "\n";

	$subject = 'Reception report: ' . ( 'other' === $data['station'] ? $data['station_other'] : $data['station'] ) . ' from ' . $data['town'] . ', ' . $data['country'];
	$headers = array(
		'Cc: ' . FLXLM_HEARD_REPORT_CC,
		'Reply-To: ' . $data['name'] . ' <' . $data['email'] . '>',
	);

	if ( ! flxlm_heard_mail( flxlm_heard_report_to(), $subject, $body, $headers ) ) {
		error_log( 'flxlm_heard: mail failed for ' . $data['station'] . ' files=' . count( $checked ) );
		flxlm_heard_redirect( 'not_sent' );
	}
	error_log( 'flxlm_heard: sent ' . $data['station'] . ' files=' . count( $checked ) );

	flxlm_heard_redirect( 'sent' );
}
add_action( 'admin_post_flxlm_heard_report', 'flxlm_handle_heard_report' );
add_action( 'admin_post_nopriv_flxlm_heard_report', 'flxlm_handle_heard_report' );
