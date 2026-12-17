<?php
/**
 * Template Name: Heard Around the World
 *
 * Far-away listener reception reports for our AM stations: a world map with a dot per
 * listening town and a line back to the tower, then one story card per report.
 * Data: flxlm_heard_reports() in inc/heard.php (fldn#3260).
 *
 * @package flxlm
 */

$reports   = flxlm_heard_reports();
$countries = array();
foreach ( $reports as $r ) {
	$parts                    = explode( ', ', $r['place'] );
	$countries[ end( $parts ) ] = true;
}
$img = get_template_directory_uri() . '/assets/images/heard/';
$aud = get_template_directory_uri() . '/assets/audio/heard/';

$stats = '<div class="hw-stats">'
	. '<div><strong>' . count( $reports ) . '</strong>reception reports</div>'
	. '<div><strong>' . count( $countries ) . '</strong>countries</div>'
	. '<div><strong>3,838 mi</strong>farthest catch</div>'
	. '</div>';

flxlm_pg_begin(
	array(
		'accent'     => 'navy',
		'eyebrow'    => 'Our stations · AM radio',
		'title'      => 'Heard Around the World',
		'lead'       => 'Our AM signals are built to cover the Finger Lakes. After dark, the sky carries them much farther. Radio hobbyists around the world send us their recordings, photos and stories. Here is everywhere we have been heard.',
		'hero_extra' => $stats,
		'cta'        => false,
	)
);
get_header();
flxlm_pg_open();
?>

<section class="section hw-map-section" aria-label="Map of where our stations have been heard">
	<div class="container">
		<div id="heard-map" class="hw-map" role="img" aria-label="World map with a dot at each town where a listener heard one of our AM stations, and a line back to the station's tower"></div>
		<p class="hw-legend">
			<span class="hw-dot hw-dot--tx" aria-hidden="true"></span>Our tower
			<span class="hw-dot hw-dot--rx" aria-hidden="true"></span>Where we were heard
			<span class="hw-legend__note">Dots mark the listening town, never a home address.</span>
		</p>
	</div>
</section>

<section class="section section--gray">
	<div class="container">
		<div class="section__header">
			<span class="flx-eyebrow">Reception reports</span>
			<h2 class="section__title">The stories behind the dots</h2>
		</div>

		<?php foreach ( $reports as $r ) : ?>
			<article class="hw-card" id="<?php echo esc_attr( $r['id'] ); ?>">
				<header class="hw-card__top">
					<span class="hw-tag"><?php echo esc_html( $r['tag'] ); ?></span>
					<h3 class="hw-card__title"><?php echo esc_html( $r['title'] ); ?></h3>
					<p class="hw-card__sub"><?php echo esc_html( $r['who'] . ' · ' . $r['date'] ); ?></p>
				</header>
				<div class="hw-photos hw-photos--<?php echo (int) count( $r['photos'] ); ?>">
					<?php foreach ( $r['photos'] as $ph ) : ?>
						<img src="<?php echo esc_url( $img . $ph['src'] ); ?>" alt="<?php echo esc_attr( $ph['alt'] ); ?>" style="object-position:<?php echo esc_attr( $ph['pos'] ); ?>" loading="lazy" decoding="async">
					<?php endforeach; ?>
				</div>
				<div class="hw-card__body">
					<div>
						<blockquote class="hw-quote">&ldquo;<?php echo esc_html( $r['quote'] ); ?>&rdquo;</blockquote>
						<p><?php echo esc_html( $r['story'] ); ?></p>
						<?php if ( '' !== $r['audio'] ) : ?>
							<audio class="hw-audio" controls preload="none" src="<?php echo esc_url( $aud . $r['audio'] ); ?>"></audio>
							<p class="hw-card__sub">Their recording of <?php echo esc_html( $r['station'] ); ?>, as heard in <?php echo esc_html( $r['place'] ); ?></p>
						<?php endif; ?>
					</div>
					<table class="hw-log">
						<?php foreach ( $r['log'] as $k => $v ) : ?>
							<tr><th scope="row"><?php echo esc_html( $k ); ?></th><td><?php echo esc_html( $v ); ?></td></tr>
						<?php endforeach; ?>
					</table>
				</div>
			</article>
		<?php endforeach; ?>
	</div>
</section>

<section class="section">
	<div class="container">
		<div class="hw-cta">
			<div>
				<span class="flx-eyebrow">Listening from far away?</span>
				<h2 class="section__title">Send us your reception report</h2>
				<p>Tell us the date, the time in UTC, the frequency, where you were listening, and what you heard. A recording and a photo of your setup help. We check every report against our program log and send a confirmation.</p>
			</div>
			<a class="flx-btn flx-btn--plan" href="mailto:lday@flxlocalmedia.com?subject=Reception%20report">
				<span class="flx-btn__tx"><b>Send a reception report</b><small>We reply to every one</small></span>
				<span class="flx-btn__ic" aria-hidden="true">&rarr;</span>
			</a>
		</div>
	</div>
</section>

<?php
flxlm_pg_close();
get_footer();
