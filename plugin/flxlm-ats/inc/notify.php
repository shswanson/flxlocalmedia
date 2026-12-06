<?php
/**
 * Notifications.
 *
 * Two messages go out when an application arrives: one to the hiring manager
 * and the business manager so the candidate gets looked at, and one to the
 * applicant so they know the thing they just spent twenty minutes on actually
 * arrived.
 *
 * EMAIL, NOT SLACK. The open question in the original ticket was which to use.
 * Email, because the people who decide on candidates are station and department
 * managers, and not all of them are in Slack day to day. An application that
 * lands somewhere the decision-maker does not look is the same as no
 * application. Slack can be added later as an additional destination; the
 * flxlm_ats_application_received hook is the place to do it.
 *
 * THE RESUME IS A LINK, NEVER AN ATTACHMENT. Attaching it would copy someone's
 * home address and phone number into every mailbox the message is forwarded to,
 * where it lives forever and outside any retention control. A signed link
 * expires in three days, can be revoked by rotating one option, and leaves the
 * only durable copy of the file on the server where it belongs.
 *
 * @package flxlm-ats
 */

defined( 'ABSPATH' ) || exit;

/**
 * Who gets told about an application.
 *
 * Changed in 1.4.0 (owner request, 2026-10-14: "there should be a notification
 * to the hiring manager and Dennie when new applications are received"). The
 * hiring manager used to be the ONLY recipient, and the business manager heard
 * about an application only when its job had no manager. Now both always hear:
 *
 *   1. The job's assigned hiring manager (job_hiring_manager, a WP user ID —
 *      see inc/hiring-manager.php), so the candidate gets looked at. This is
 *      the routing the paused feat/hub-postings branch (commit 5530c58)
 *      already built: job_email is also the PUBLIC contact address search
 *      engines and Google Jobs show, and a field cannot simultaneously be a
 *      shared public inbox and the one person who must personally read every
 *      application. The manager is stored as a user, not a free-typed
 *      address, so the person notified is always someone who can open the
 *      record.
 *   2. EVERY business manager address (inc/comments.php), Dennie by default,
 *      so the person who owns the Offer stage and the company-wide view sees
 *      each application arrive, and so an application against a job with no
 *      manager, or with NO job at all (an email-intake arrival the sender
 *      could not match to a posting, or the "Unassigned" pseudo-vacancy on
 *      the hub), still reaches a real person.
 *   3. The posting's own job_email, but ONLY when the job has no hiring
 *      manager. It is the public inbox for jobs that predate a manager
 *      assignment; once a manager exists it is no longer a recipient.
 *
 * The list is de-duplicated ignoring case, so a business manager who is also
 * the job's hiring manager gets one email, not two.
 *
 * @param int $application_id Application ID.
 * @return string[] Email addresses.
 */
function flxlm_ats_notify_recipients( $application_id ) {
	$recipients = array();
	$job_id     = (int) get_post_meta( $application_id, '_flxlm_job_id', true );
	$has_manager = false;

	if ( $job_id ) {
		$manager = function_exists( 'flxlm_ats_job_hiring_manager' ) ? flxlm_ats_job_hiring_manager( $job_id ) : null;
		if ( $manager && is_email( $manager->user_email ) ) {
			$recipients[] = $manager->user_email;
			$has_manager  = true;
		}
	}

	if ( $job_id && ! $has_manager ) {
		$job_email = (string) get_post_meta( $job_id, 'job_email', true );
		foreach ( explode( ',', $job_email ) as $candidate ) {
			$candidate = trim( $candidate );
			if ( is_email( $candidate ) ) {
				$recipients[] = $candidate;
			}
		}
	}

	if ( function_exists( 'flxlm_ats_business_manager_emails' ) ) {
		foreach ( flxlm_ats_business_manager_emails() as $business_email ) {
			$recipients[] = $business_email;
		}
	}

	// De-duplicate ignoring case, keeping the first spelling seen.
	$unique = array();
	foreach ( $recipients as $address ) {
		$key = strtolower( trim( (string) $address ) );
		if ( '' !== $key && ! isset( $unique[ $key ] ) ) {
			$unique[ $key ] = $address;
		}
	}
	$recipients = array_values( $unique );

	/**
	 * Filter who is notified about a new application.
	 *
	 * @param string[] $recipients     Email addresses.
	 * @param int      $application_id Application ID.
	 */
	return apply_filters( 'flxlm_ats_notify_recipients', $recipients, $application_id );
}

/**
 * Email the hiring manager.
 *
 * @param int $application_id Application ID.
 */
function flxlm_ats_notify_manager( $application_id ) {
	$recipients = flxlm_ats_notify_recipients( $application_id );
	if ( ! $recipients ) {
		return;
	}

	$name   = flxlm_ats_applicant_name( $application_id );
	$job    = flxlm_ats_job_title( $application_id );
	$email  = (string) get_post_meta( $application_id, '_flxlm_email', true );
	$phone  = (string) get_post_meta( $application_id, '_flxlm_phone', true );
	$links  = (string) get_post_meta( $application_id, '_flxlm_links', true );
	$note   = (string) get_post_meta( $application_id, '_flxlm_message', true );
	$source = flxlm_ats_source_label( get_post_meta( $application_id, '_flxlm_source', true ) );
	$has_cv = (bool) get_post_meta( $application_id, '_flxlm_resume_file', true );

	$resume_url = $has_cv ? flxlm_ats_resume_url( $application_id ) : '';
	// v1 contract: the signed stage buttons on this email are Phone screen and
	// Not hired only. Everything else (Interview, Decision, Offer, Hired) needs
	// data (an interviewer, a decision note, a start date) a one-click email
	// link cannot collect, so those moves happen in the hub or wp-admin.
	$phone_url  = flxlm_ats_action_url( $application_id, 'flxlm_phone' );
	$reject_url = flxlm_ats_action_url( $application_id, 'flxlm_rejected' );
	$admin_url  = admin_url( 'post.php?post=' . $application_id . '&action=edit' );
	$hub_url    = flxlm_ats_hub_application_url( $application_id );

	// A "considered for" copy (inc/fit-check.php) is created by a staff member
	// who judged the person a better fit for this job; say so, and say what
	// else they applied for, so the manager is not reading it cold.
	$entered_by_staff = ( 'consider-for' === get_post_meta( $application_id, '_flxlm_entered_by', true ) );
	$staff_line       = '';
	if ( $entered_by_staff ) {
		$others     = function_exists( 'flxlm_ats_other_applications' ) ? flxlm_ats_other_applications( $application_id ) : array();
		$other_text = array();
		foreach ( $others as $other ) {
			$other_text[] = $other['job_title'];
		}
		$staff_line = 'Someone on the team thinks this person may be a better fit for this job than the one they applied for.'
			. ( $other_text ? ' They applied for: ' . implode( ', ', $other_text ) . '.' : '' );
	}

	$subject = 'New application: ' . $name . ', ' . $job;

	ob_start();
	?>
	<div style="font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Arial,sans-serif;color:#222;line-height:1.55;max-width:36rem">
		<h2 style="margin:0 0 .25rem;font-size:1.25rem"><?php echo esc_html( $name ); ?></h2>
		<p style="margin:0 0 1.25rem;color:#555"><?php echo esc_html( $job ); ?></p>

		<table cellpadding="0" cellspacing="0" style="font-size:.95rem;margin-bottom:1.25rem">
			<tr>
				<td style="padding:.2rem 1rem .2rem 0;color:#666">Email</td>
				<td style="padding:.2rem 0"><a href="mailto:<?php echo esc_attr( $email ); ?>"><?php echo esc_html( $email ); ?></a></td>
			</tr>
			<?php if ( $phone ) : ?>
			<tr>
				<td style="padding:.2rem 1rem .2rem 0;color:#666">Phone</td>
				<td style="padding:.2rem 0"><?php echo wp_kses_post( flxlm_ats_tel_html( $phone ) ); ?></td>
			</tr>
			<?php endif; ?>
			<tr>
				<td style="padding:.2rem 1rem .2rem 0;color:#666">Heard about us</td>
				<td style="padding:.2rem 0"><?php echo esc_html( $source ); ?></td>
			</tr>
		</table>

		<?php if ( $entered_by_staff ) : ?>
			<p style="margin:0 0 1.25rem;padding:.7rem .9rem;background:#f4f6fa;border-radius:6px;font-size:.95rem">
				<?php echo esc_html( $staff_line ); ?>
			</p>
		<?php endif; ?>

		<?php if ( $links ) : ?>
			<p style="margin:0 0 .35rem;color:#666;font-size:.95rem">Their work</p>
			<p style="margin:0 0 1.25rem;white-space:pre-line"><?php echo esc_html( $links ); ?></p>
		<?php endif; ?>

		<?php if ( $note ) : ?>
			<p style="margin:0 0 .35rem;color:#666;font-size:.95rem">What they said</p>
			<p style="margin:0 0 1.25rem;white-space:pre-line"><?php echo esc_html( $note ); ?></p>
		<?php endif; ?>

		<?php if ( $resume_url ) : ?>
			<p style="margin:0 0 1.5rem">
				<a href="<?php echo esc_url( $resume_url ); ?>"
					style="display:inline-block;background:#1E3A5F;color:#fff;text-decoration:none;
						padding:.75rem 1.4rem;border-radius:6px">Read the resume</a>
			</p>
			<p style="margin:0 0 1.5rem;color:#777;font-size:.8rem">
				That resume link works for three days and is private to you. Please do not forward it.
			</p>
		<?php endif; ?>

		<p style="margin:0 0 .4rem;color:#666;font-size:.95rem">Move this applicant</p>
		<p style="margin:0 0 1.25rem;font-size:.95rem">
			<a href="<?php echo esc_url( $phone_url ); ?>">Phone screen</a>
			&nbsp;·&nbsp;
			<a href="<?php echo esc_url( $reject_url ); ?>">Not hired</a>
			&nbsp;·&nbsp;
			<a href="<?php echo esc_url( $hub_url ); ?>">Open in the hub</a>
		</p>

		<p style="margin:0;color:#777;font-size:.8rem">
			Each move link opens a page that asks you to confirm before anything changes.
			You can also <a href="<?php echo esc_url( $admin_url ); ?>">open this application in the admin</a>.
		</p>
	</div>
	<?php
	$html = ob_get_clean();

	flxlm_ats_send_html( $recipients, $subject, $html );
}

/**
 * Tell the applicant we have it.
 *
 * Small courtesy with a real payoff: the most common reason a candidate chases
 * an employer, or gives up on one, is not knowing whether the application
 * arrived at all.
 *
 * @param int $application_id Application ID.
 */
function flxlm_ats_notify_applicant( $application_id ) {
	$email = (string) get_post_meta( $application_id, '_flxlm_email', true );
	if ( ! is_email( $email ) ) {
		return;
	}

	// A hand-entered applicant does not get an automated receipt. The staff
	// member is sitting with them or has already spoken to them, and a machine
	// thanking someone for a conversation that happened in person reads as a
	// machine that was not paying attention. The same is true of an email
	// intake arrival: they already emailed jobs@ and got a human, not a form,
	// so a second "we got it" from the ATS is redundant at best and, for an
	// address ATS_EMAIL_INTAKE never verified belongs to the applicant (it
	// could be a forwarder), a receipt sent to the wrong person at worst. See
	// the v1 contract: "Manual and email-intake entries send NO receipt email
	// to the applicant." A "considered for" copy (inc/fit-check.php) is the same
	// case: staff created it, the person never asked for this job, and a
	// receipt for a job they did not apply to would just be confusing.
	$entered_by = get_post_meta( $application_id, '_flxlm_entered_by', true );
	if ( in_array( $entered_by, array( 'manual', 'email-intake', 'consider-for' ), true ) ) {
		return;
	}

	$first = (string) get_post_meta( $application_id, '_flxlm_first_name', true );
	$job   = flxlm_ats_job_title( $application_id );

	ob_start();
	?>
	<div style="font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Arial,sans-serif;color:#222;line-height:1.55;max-width:36rem">
		<p>Hi <?php echo esc_html( $first ); ?>,</p>
		<p>Thanks for applying for <strong><?php echo esc_html( $job ); ?></strong>. We have your application and someone here will read it.</p>
		<p>If we would like to talk, we will be in touch at this address.</p>
		<p style="margin-top:1.5rem">FLX Local Media<br />
			<span style="color:#666">Seven radio stations and Finger Lakes Daily News</span></p>
		<p style="color:#777;font-size:.8rem;margin-top:1.5rem">
			FLX Local Media is an equal opportunity employer.
		</p>
	</div>
	<?php
	$html = ob_get_clean();

	flxlm_ats_send_html( array( $email ), 'We received your application: ' . $job, $html );
}

/**
 * Send an HTML mail without leaving the site's global mail format changed.
 *
 * The content-type filter is added and removed around the single send, because
 * leaving it attached would silently turn every other plugin's plain-text mail
 * into HTML.
 *
 * @param string[] $to      Recipients.
 * @param string   $subject Subject.
 * @param string   $html    Body.
 * @return bool
 */
function flxlm_ats_send_html( $to, $subject, $html ) {
	$as_html = function () {
		return 'text/html';
	};

	/*
	 * The sender NAME is set here. The sender ADDRESS is deliberately not.
	 *
	 * When the site's mail relay is configured, the must-use plugin flxlm-mail
	 * (mu-plugins/flxlm-mail.php) catches this call before core sends it and
	 * hands the mail to Google as web@flxlocalmedia.com, which passes SPF and
	 * DMARC for the domain. It reads the name set below, so this filter still
	 * decides what the candidate sees. When the relay is not configured, or fails
	 * for any reason, the mail goes out through the host's own mailer exactly as
	 * it always did, and the rest of this comment is about that path.
	 *
	 * Out of the box the host's mailer sends as "WordPress <noreply@yourwpsite.email>",
	 * which is the host's placeholder and reads to a candidate like spam. The
	 * obvious fix is to send as noreply@flxlocalmedia.com instead, and on that
	 * path it would be worse than the problem: flxlocalmedia.com publishes
	 * "v=spf1 include:_spf.google.com ~all" with DMARC p=quarantine, and this
	 * host's mail server is not in that record. Mail sent as the domain would
	 * fail SPF, fail DMARC alignment, and be quarantined, so the applicant
	 * would never see it at all. An ugly sender that arrives beats a tidy one
	 * that does not.
	 *
	 * Changing only the display name is free: the From domain stays the one
	 * that is actually authorized, so delivery is unaffected, and the candidate
	 * sees the company rather than the software.
	 */
	$from_name = function () {
		return 'FLX Local Media';
	};

	add_filter( 'wp_mail_content_type', $as_html );
	add_filter( 'wp_mail_from_name', $from_name );
	$sent = wp_mail( $to, $subject, $html );
	remove_filter( 'wp_mail_from_name', $from_name );
	remove_filter( 'wp_mail_content_type', $as_html );

	return $sent;
}

/**
 * Wire notifications to intake.
 *
 * Both sends are wrapped so that a mail failure can never take down the intake
 * request: by the time this runs the application is already safely stored, and
 * an applicant must not see an error because a mail server was slow.
 */
add_action(
	'flxlm_ats_application_received',
	function ( $application_id ) {
		try {
			flxlm_ats_notify_manager( $application_id );
			flxlm_ats_notify_applicant( $application_id );
		} catch ( Exception $e ) {
			// Deliberately swallowed. The record exists; notification is best effort.
			error_log( 'flxlm-ats: notification failed for application ' . $application_id . ': ' . $e->getMessage() );
		}
	},
	10,
	1
);
