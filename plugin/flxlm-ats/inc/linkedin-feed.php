<?php
/**
 * LinkedIn job feed: every open posting, in LinkedIn's "Basic Jobs" XML format.
 *
 * WHY THIS EXISTS
 *
 * LinkedIn shows free "basic jobs" on a company's LinkedIn Page and in LinkedIn
 * job search, but only jobs it pulls from an applicant tracking system it has a
 * connection to. Our ATS is this plugin, which is not on LinkedIn's partner list,
 * so the Page's "+ Connect ATS" search will never find it. LinkedIn's documented
 * route for everyone else is an XML feed at a stable URL that LinkedIn downloads
 * on a schedule (every six hours for ATS feeds) after it approves the feed. This
 * file is that feed. Owner request, 2026-12-15: "can you connect our ats to
 * linkedin?"
 *
 *   URL:  https://www.flxlocalmedia.com/wp-json/flxlm-ats/v1/linkedin-jobs
 *   Spec: https://learn.microsoft.com/en-us/linkedin/talent/job-postings/xml-feeds-development-guide
 *
 * WHAT GOES IN IT
 *
 * Every published flxlm_job, the same set the careers page lists. The feed is
 * always the full list: LinkedIn treats a job that disappears from the feed as
 * closed, so unpublishing a posting here is how it comes down on LinkedIn too.
 *
 * Each job's apply link is its own page on flxlocalmedia.com with
 * ?source=linkedin added, which pre-selects "LinkedIn" in the form's "How did
 * you hear about this job?" question (inc/form.php). That is how the EEO report
 * and the Indeed-versus-LinkedIn question get an honest count without anyone
 * typing it.
 *
 * RULES FROM LINKEDIN'S SPEC THIS FILE ENFORCES
 *
 *  - Mandatory per job: partnerJobId, title, description, applyUrl, companyId,
 *    location (or city + state + country), posterEmail.
 *  - Description at least 100 characters, and only <b> <strong> <u> <i> <br>
 *    <p> <ul> <li> <em> survive; LinkedIn strips the rest and does not decode
 *    escaped entities, so headings become bold paragraphs and entities are
 *    decoded to plain characters before output.
 *  - applyUrl must start with https://www and must not redirect.
 *  - A job missing any mandatory value is left OUT of the feed and named in an
 *    XML comment at the top, so a reader of the feed can see why a posting is
 *    not on LinkedIn instead of guessing.
 *
 * THINGS THAT SURPRISE PEOPLE
 *
 *  - LinkedIn will not change a job's title after it first posts. Retitling a
 *    posting here leaves the old title on LinkedIn. To retitle, publish the job
 *    as a new posting and unpublish the old one.
 *  - Our location field is free text ("Ontario, Seneca & Wayne Counties, NY",
 *    "Remote (Geneva, NY area)"). LinkedIn needs a real place, so
 *    flxlm_ats_linkedin_place() picks the town named in the text, else the seat
 *    of the first county named, else Geneva. The full original wording is the
 *    first line of the description, so nothing a candidate needs is lost.
 *  - The pay range comes from the same job_salary_* fields the page shows
 *    (New York Labor Law 194-b). A posting with no range set goes to LinkedIn
 *    without one, exactly as it appears on our own site; fixing the range is
 *    tracked in shswanson/fldn#2988.
 *
 * @package flxlm-ats
 */

defined( 'ABSPATH' ) || exit;

/*
 * The FLX Local Media LinkedIn Page's numeric id (linkedin.com/company/flx-local-media
 * carries it as urn:li:organization:144153232). Mandatory for ATS feeds: it is how
 * LinkedIn knows which Page the jobs belong to. Overridable in wp-config.php.
 */
if ( ! defined( 'FLXLM_ATS_LINKEDIN_COMPANY_ID' ) ) {
	define( 'FLXLM_ATS_LINKEDIN_COMPANY_ID', '144153232' );
}

/*
 * The poster email LinkedIn's Trust & Safety team uses to confirm the employer is
 * real. The hiring-team inbox, on the company's own domain, so it matches the Page.
 */
if ( ! defined( 'FLXLM_ATS_LINKEDIN_POSTER_EMAIL' ) ) {
	define( 'FLXLM_ATS_LINKEDIN_POSTER_EMAIL', 'jobs@flxlocalmedia.com' );
}

/** The employer name on every job. Never a station or site name (LinkedIn rejects stand-ins). */
const FLXLM_ATS_LINKEDIN_COMPANY_NAME = 'FLX Local Media';

/** LinkedIn's own floor: a shorter description fails ingestion. */
const FLXLM_ATS_LINKEDIN_MIN_DESCRIPTION = 100;

/** The REST route, relative to /wp-json. */
const FLXLM_ATS_LINKEDIN_ROUTE = '/flxlm-ats/v1/linkedin-jobs';

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'flxlm-ats/v1',
			'/linkedin-jobs',
			array(
				'methods'             => 'GET',
				'callback'            => 'flxlm_ats_linkedin_feed_response',
				// Public on purpose: it carries only what the careers page already shows.
				'permission_callback' => '__return_true',
			)
		);
	}
);

/**
 * REST callback. The XML string rides inside the response; the filter below
 * sends it as XML instead of letting WordPress JSON-encode it.
 *
 * @return WP_REST_Response
 */
function flxlm_ats_linkedin_feed_response() {
	$feed     = flxlm_ats_linkedin_feed();
	$response = new WP_REST_Response( $feed['xml'], 200 );
	$response->header( 'X-FLXLM-Feed-Jobs', (string) count( $feed['jobs'] ) );
	$response->header( 'X-FLXLM-Feed-Skipped', (string) count( $feed['skipped'] ) );
	return $response;
}

/**
 * Serve the feed route as raw XML. Every other route is left alone.
 *
 * @param bool             $served  Whether the request was already served.
 * @param WP_HTTP_Response $result  Result to send.
 * @param WP_REST_Request  $request Request.
 * @return bool
 */
function flxlm_ats_linkedin_serve_xml( $served, $result, $request ) {
	if ( $served || FLXLM_ATS_LINKEDIN_ROUTE !== $request->get_route() ) {
		return $served;
	}
	if ( ! ( $result instanceof WP_HTTP_Response ) || $result->is_error() || ! is_string( $result->get_data() ) ) {
		return $served; // Let WordPress report the error as it normally would.
	}

	header( 'Content-Type: application/xml; charset=UTF-8' );
	// LinkedIn reads every six hours; fifteen minutes of edge caching costs nothing.
	header( 'Cache-Control: public, max-age=900' );
	header( 'X-Robots-Tag: noindex' );
	echo $result->get_data(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from CDATA-wrapped values in flxlm_ats_linkedin_xml().
	return true;
}
add_filter( 'rest_pre_serve_request', 'flxlm_ats_linkedin_serve_xml', 10, 3 );

/**
 * Build the feed from the live postings.
 *
 * @return array{xml:string, jobs:array<int,array>, skipped:array<int,string>}
 */
function flxlm_ats_linkedin_feed() {
	$posts = get_posts(
		array(
			'post_type'        => 'flxlm_job',
			'post_status'      => 'publish',
			'has_password'     => false,
			'posts_per_page'   => -1,
			'orderby'          => 'date',
			'order'            => 'DESC',
			'no_found_rows'    => true,
			'suppress_filters' => false,
		)
	);

	$jobs    = array();
	$skipped = array();
	foreach ( $posts as $post ) {
		$job     = flxlm_ats_linkedin_job_from_post( $post );
		$missing = flxlm_ats_linkedin_problems( $job );
		if ( $missing ) {
			$skipped[ $post->ID ] = $job['title'] . ': ' . implode( '; ', $missing );
			continue;
		}
		$jobs[] = $job;
	}

	return array(
		'xml'     => flxlm_ats_linkedin_xml( $jobs, $skipped, time() ),
		'jobs'    => $jobs,
		'skipped' => $skipped,
	);
}

/**
 * Gather one posting's values. The WordPress side of the feed: everything below
 * this function is plain PHP and testable without WordPress.
 *
 * @param WP_Post $post A published flxlm_job.
 * @return array<string,mixed>
 */
function flxlm_ats_linkedin_job_from_post( $post ) {
	$meta = static function ( $key ) use ( $post ) {
		return trim( (string) get_post_meta( $post->ID, $key, true ) );
	};

	$location = flxlm_ats_linkedin_plain( $meta( 'job_location' ) );
	$type     = flxlm_ats_linkedin_plain( $meta( 'job_type' ) );
	$pay      = function_exists( 'flxlm_careers_salary_display' ) ? flxlm_careers_salary_display( $post->ID ) : '';

	// The same sections, in the same order, the posting page shows (single-flxlm_job.php).
	$sections   = array();
	$sections[] = $location ? '<p><strong>Location:</strong> ' . esc_html( $location ) . '</p>' : '';
	$sections[] = $type ? '<p><strong>Job type:</strong> ' . esc_html( $type ) . '</p>' : '';
	$sections[] = $pay ? '<p><strong>Pay:</strong> ' . esc_html( $pay ) . '</p>' : '';
	$sections[] = wpautop( strip_shortcodes( $post->post_content ) );

	$resp = $meta( 'job_responsibilities' );
	if ( '' !== $resp ) {
		$sections[] = "<p><strong>What You'll Do</strong></p>" . $resp;
	}
	$qual = $meta( 'job_qualifications' );
	if ( '' !== $qual ) {
		$sections[] = "<p><strong>What We're Looking For</strong></p>" . $qual;
	}

	$offer    = function_exists( 'flxlm_careers_offer_items' ) ? flxlm_careers_offer_items( $meta( 'job_offer' ) ) : $meta( 'job_offer' );
	$standard = ( function_exists( 'flxlm_careers_standard_benefits_items' )
		&& function_exists( 'flxlm_careers_is_benefits_eligible' )
		&& flxlm_careers_is_benefits_eligible( $post->ID ) )
			? flxlm_careers_standard_benefits_items()
			: '';
	if ( '' !== trim( $offer . $standard ) ) {
		$sections[] = '<p><strong>What We Offer</strong></p><ul>' . $offer . $standard . '</ul>';
	}

	if ( function_exists( 'flxlm_careers_about_html' ) ) {
		$sections[] = '<p><strong>About FLX Local Media</strong></p>' . flxlm_careers_about_html();
	}
	$sections[] = '<p><em>FLX Local Media is an equal opportunity employer. All qualified applicants will receive consideration without regard to race, color, religion, sex, sexual orientation, gender identity, national origin, disability, veteran status, or any other protected characteristic.</em></p>';

	$place = flxlm_ats_linkedin_place( $location );
	$min   = get_post_meta( $post->ID, 'job_salary_min', true );
	$max   = get_post_meta( $post->ID, 'job_salary_max', true );

	return array(
		'id'          => (string) $post->ID,
		'title'       => flxlm_ats_linkedin_plain( get_the_title( $post ) ),
		'description' => flxlm_ats_linkedin_description( implode( "\n", array_filter( $sections ) ) ),
		'applyUrl'    => add_query_arg( 'source', 'linkedin', get_permalink( $post ) ),
		'city'        => $place['city'],
		'state'       => $place['state'],
		'country'     => $place['country'],
		'workplace'   => flxlm_ats_linkedin_workplace( $location ),
		'jobtype'     => flxlm_ats_linkedin_jobtype( $type ),
		'listDate'    => get_the_date( 'm/d/Y', $post ),
		'salary'      => flxlm_ats_linkedin_salary( $min, $max, get_post_meta( $post->ID, 'job_salary_unit', true ) ),
	);
}

/**
 * Decode entities and strip tags: for single-line values (title, location, type).
 *
 * @param string $text Raw value.
 * @return string
 */
function flxlm_ats_linkedin_plain( $text ) {
	$text = html_entity_decode( strip_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	return trim( preg_replace( '/\s+/u', ' ', $text ) );
}

/**
 * Reduce posting HTML to the tags LinkedIn keeps, with no attributes.
 *
 * Headings become bold paragraphs and numbered lists become bulleted ones,
 * because LinkedIn would otherwise strip them and run the text together. Links
 * keep their words and lose the link. Entities are decoded, since LinkedIn shows
 * "&amp;" literally; &lt; and &gt; stay encoded so text can never become a tag.
 *
 * @param string $html Posting HTML.
 * @return string
 */
function flxlm_ats_linkedin_description( $html ) {
	$html = (string) $html;
	$html = preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', '', $html );
	$html = preg_replace( '#<h[1-6]\b[^>]*>(.*?)</h[1-6]>#is', '<p><strong>$1</strong></p>', $html );
	$html = preg_replace( '#<(/?)ol\b[^>]*>#i', '<$1ul>', $html );
	$html = strip_tags( $html, '<b><strong><u><i><br><p><ul><li><em>' );
	// Drop every attribute and lowercase the tag name: <P class="x"> and <br /> become <p> and <br>.
	$html = preg_replace_callback(
		'#<(/?)(b|strong|u|i|br|p|ul|li|em)\b[^>]*>#i',
		static function ( $m ) {
			return '<' . $m[1] . strtolower( $m[2] ) . '>';
		},
		$html
	);

	// Decode everything except the two entities that could turn text into markup.
	$html = str_replace( array( '&lt;', '&gt;' ), array( "\x01lt\x01", "\x01gt\x01" ), $html );
	$html = html_entity_decode( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	$html = str_replace( array( "\x01lt\x01", "\x01gt\x01" ), array( '&lt;', '&gt;' ), $html );
	$html = str_replace( "\xC2\xA0", ' ', $html ); // A decoded &nbsp; is not a space to LinkedIn's parser.

	$html = preg_replace( '#<p>\s*</p>#', '', $html );
	$html = preg_replace( "/[ \t]+/", ' ', $html );
	$html = preg_replace( "/\n\s*\n+/", "\n", $html );
	return trim( $html );
}

/**
 * Turn our free-text location into a place LinkedIn can map.
 *
 * In order: a town written as "Town, NY"; else the county seat of the first
 * county named; else Geneva, where the company is. LinkedIn's minimum for an
 * on-site US job is a city and state.
 *
 * @param string $location Free-text job_location.
 * @return array{city:string, state:string, country:string}
 */
function flxlm_ats_linkedin_place( $location ) {
	$text  = flxlm_ats_linkedin_plain( $location );
	$place = array(
		'city'    => 'Geneva',
		'state'   => 'NY',
		'country' => 'US',
	);

	// "Geneva, NY", "On-Site, Geneva, NY", "Remote (Geneva, NY area)", "Watkins Glen, NY (Schuyler County)".
	if ( preg_match_all( "/([A-Z][A-Za-z.' -]*[a-z])\s*,\s*(?:NY|New York)\b/u", $text, $m ) ) {
		foreach ( $m[1] as $candidate ) {
			$candidate = trim( $candidate );
			if ( ! preg_match( '/\b(county|counties|region|remote|on-site|onsite|hybrid|area|lakes)\b/i', $candidate ) ) {
				$place['city'] = $candidate;
				return $place;
			}
		}
	}

	// "Tompkins County, NY", "Ontario, Seneca & Wayne Counties, NY": the seat of the first county named.
	$seats = array(
		'Ontario'    => 'Canandaigua',
		'Seneca'     => 'Waterloo',
		'Wayne'      => 'Lyons',
		'Yates'      => 'Penn Yan',
		'Schuyler'   => 'Watkins Glen',
		'Steuben'    => 'Bath',
		'Tompkins'   => 'Ithaca',
		'Cayuga'     => 'Auburn',
		'Livingston' => 'Geneseo',
		'Chemung'    => 'Elmira',
		'Monroe'     => 'Rochester',
		'Onondaga'   => 'Syracuse',
		'Cortland'   => 'Cortland',
	);
	if ( preg_match( '/count(y|ies)/i', $text )
		&& preg_match( '/\b(' . implode( '|', array_keys( $seats ) ) . ')\b/', $text, $c ) ) {
		$place['city'] = $seats[ $c[1] ];
	}

	return $place;
}

/**
 * LinkedIn's workplace type: one of On-site, Hybrid, Remote.
 *
 * @param string $location Free-text job_location.
 * @return string
 */
function flxlm_ats_linkedin_workplace( $location ) {
	if ( preg_match( '/\bremote\b/i', (string) $location ) ) {
		return 'Remote';
	}
	if ( preg_match( '/\bhybrid\b/i', (string) $location ) ) {
		return 'Hybrid';
	}
	return 'On-site';
}

/**
 * LinkedIn's job type from our free-text job_type, or '' when it cannot be told
 * (the field is optional, so leaving it out beats guessing wrong).
 *
 * @param string $type Free-text job_type, e.g. "Freelance / Contract, Paid Per Story".
 * @return string
 */
function flxlm_ats_linkedin_jobtype( $type ) {
	$type = strtolower( (string) $type );
	if ( false !== strpos( $type, 'intern' ) ) {
		return 'INTERNSHIP';
	}
	if ( preg_match( '/freelance|contract|per story|stringer/', $type ) ) {
		return 'CONTRACT';
	}
	if ( preg_match( '/part[- ]?time/', $type ) ) {
		return 'PART_TIME';
	}
	if ( preg_match( '/full[- ]?time/', $type ) ) {
		return 'FULL_TIME';
	}
	return '';
}

/**
 * The structured pay range, or null when none is set. Same fields and the same
 * "minimum is required, maximum optional" rule as flxlm_careers_salary_display().
 *
 * @param mixed  $min  job_salary_min.
 * @param mixed  $max  job_salary_max.
 * @param string $unit job_salary_unit: HOUR, DAY, WEEK, MONTH or YEAR.
 * @return array{low:int, high:int, period:string}|null
 */
function flxlm_ats_linkedin_salary( $min, $max, $unit ) {
	if ( ! is_numeric( $min ) || (float) $min <= 0 ) {
		return null;
	}
	$periods = array(
		'HOUR'  => 'HOURLY',
		'DAY'   => 'DAILY',
		'WEEK'  => 'WEEKLY',
		'MONTH' => 'MONTHLY',
		'YEAR'  => 'YEARLY',
	);
	$unit = strtoupper( (string) $unit );
	$low  = (int) round( (float) $min );
	$high = ( is_numeric( $max ) && (float) $max > (float) $min ) ? (int) round( (float) $max ) : $low;

	return array(
		'low'    => $low,
		'high'   => $high,
		'period' => isset( $periods[ $unit ] ) ? $periods[ $unit ] : 'YEARLY',
	);
}

/**
 * Why a job cannot go in the feed, in words; empty when it can.
 *
 * @param array $job From flxlm_ats_linkedin_job_from_post().
 * @return string[]
 */
function flxlm_ats_linkedin_problems( $job ) {
	$problems = array();
	if ( '' === $job['title'] ) {
		$problems[] = 'no title';
	}
	$length = function_exists( 'mb_strlen' )
		? mb_strlen( trim( strip_tags( $job['description'] ) ), 'UTF-8' )
		: strlen( trim( strip_tags( $job['description'] ) ) );
	if ( $length < FLXLM_ATS_LINKEDIN_MIN_DESCRIPTION ) {
		$problems[] = 'description under ' . FLXLM_ATS_LINKEDIN_MIN_DESCRIPTION . ' characters';
	}
	if ( 0 !== strpos( (string) $job['applyUrl'], 'https://www.' ) ) {
		$problems[] = 'apply link does not start with https://www.';
	}
	if ( '' === (string) FLXLM_ATS_LINKEDIN_COMPANY_ID || '' === (string) FLXLM_ATS_LINKEDIN_POSTER_EMAIL ) {
		$problems[] = 'company id or poster email not configured';
	}
	return $problems;
}

/**
 * Wrap a value in CDATA, as LinkedIn's own example does, and drop characters
 * XML 1.0 forbids so one stray control character cannot break the whole feed.
 *
 * @param string $value Text.
 * @return string
 */
function flxlm_ats_linkedin_cdata( $value ) {
	$value = preg_replace( '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', (string) $value );
	return '<![CDATA[' . str_replace( ']]>', ']]]]><![CDATA[>', (string) $value ) . ']]>';
}

/**
 * Render the feed.
 *
 * @param array $jobs    Feed-ready jobs.
 * @param array $skipped Post id => reason, shown as comments.
 * @param int   $now     Unix time of this build.
 * @return string
 */
function flxlm_ats_linkedin_xml( array $jobs, array $skipped, $now ) {
	$tag = static function ( $name, $value, $indent = "\t\t" ) {
		return $indent . '<' . $name . '>' . flxlm_ats_linkedin_cdata( $value ) . '</' . $name . ">\n";
	};

	$out  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
	$out .= '<!-- FLX Local Media open jobs for LinkedIn Basic Jobs. Built from the flxlm-ats plugin (inc/linkedin-feed.php). '
		. count( $jobs ) . ' job(s) in this feed, ' . count( $skipped ) . " left out. -->\n";
	foreach ( $skipped as $id => $reason ) {
		// "--" is not allowed inside an XML comment.
		$out .= '<!-- Left out, post ' . (int) $id . ': ' . str_replace( '--', '-', (string) $reason ) . " -->\n";
	}

	$out .= "<source>\n";
	$out .= $tag( 'lastBuildDate', gmdate( 'D, d M Y H:i:s', (int) $now ) . ' GMT', "\t" );
	$out .= $tag( 'publisherUrl', 'https://www.flxlocalmedia.com/careers/', "\t" );
	$out .= $tag( 'publisher', FLXLM_ATS_LINKEDIN_COMPANY_NAME, "\t" );
	$out .= $tag( 'expectedJobCount', (string) count( $jobs ), "\t" );

	foreach ( $jobs as $job ) {
		$out .= "\t<job>\n";
		$out .= $tag( 'partnerJobId', $job['id'] );
		$out .= $tag( 'company', FLXLM_ATS_LINKEDIN_COMPANY_NAME );
		$out .= $tag( 'title', $job['title'] );
		$out .= $tag( 'description', $job['description'] );
		$out .= $tag( 'applyUrl', $job['applyUrl'] );
		$out .= $tag( 'companyId', FLXLM_ATS_LINKEDIN_COMPANY_ID );
		$out .= $tag( 'location', $job['city'] . ', ' . $job['state'] );
		$out .= $tag( 'city', $job['city'] );
		$out .= $tag( 'state', $job['state'] );
		$out .= $tag( 'country', $job['country'] );
		$out .= $tag( 'workplaceTypes', $job['workplace'] );
		if ( '' !== $job['jobtype'] ) {
			$out .= $tag( 'jobtype', $job['jobtype'] );
		}
		if ( 'INTERNSHIP' === $job['jobtype'] ) {
			$out .= $tag( 'experienceLevel', 'INTERNSHIP' );
		}
		if ( ! empty( $job['salary'] ) ) {
			$out .= "\t\t<salaries>\n\t\t\t<salary>\n";
			$out .= "\t\t\t\t<highEnd>\n" . $tag( 'amount', (string) $job['salary']['high'], "\t\t\t\t\t" ) . $tag( 'currencyCode', 'USD', "\t\t\t\t\t" ) . "\t\t\t\t</highEnd>\n";
			$out .= "\t\t\t\t<lowEnd>\n" . $tag( 'amount', (string) $job['salary']['low'], "\t\t\t\t\t" ) . $tag( 'currencyCode', 'USD', "\t\t\t\t\t" ) . "\t\t\t\t</lowEnd>\n";
			$out .= $tag( 'period', $job['salary']['period'], "\t\t\t\t" );
			$out .= $tag( 'type', 'BASE_SALARY', "\t\t\t\t" );
			$out .= "\t\t\t</salary>\n\t\t</salaries>\n";
		}
		$out .= $tag( 'listDate', $job['listDate'] );
		$out .= $tag( 'posterEmail', FLXLM_ATS_LINKEDIN_POSTER_EMAIL );
		$out .= "\t</job>\n";
	}

	$out .= "</source>\n";
	return $out;
}
