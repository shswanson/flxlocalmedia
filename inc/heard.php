<?php
/**
 * Heard Around the World (/heard/): far-away listener reception reports for our AM stations,
 * shown as dots on a world map plus a story card each (fldn#3260).
 *
 * One source: flxlm_heard_reports() below. The page template, the map script (via
 * wp_localize_script) and the link on each station page all read it, so a new report is one
 * array entry plus its photos in assets/images/heard/.
 *
 * Privacy rule: a dot sits on the listening town, never a home address.
 *
 * @package flxlm
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Transmitter sites (FCC coordinates) for the AM stations that have reports.
 *
 * @return array call sign => array( lat, lng, label, station page slug )
 */
function flxlm_heard_transmitters() {
	return array(
		'WFLR' => array( 'lat' => 42.544528, 'lng' => -76.99275, 'label' => 'WFLR 1570 AM, Dundee NY', 'page' => 'finger-lakes-country' ),
		'WCGR' => array( 'lat' => 42.881167, 'lng' => -77.25025, 'label' => 'WCGR 1550 AM, Canandaigua NY', 'page' => 'the-lake' ),
	);
}

/**
 * Every reception report, newest first.
 *
 * @return array
 */
function flxlm_heard_reports() {
	return array(
		array(
			'id'        => 'norway',
			'station'   => 'WCGR',
			'tag'       => 'WCGR 1550 AM · Canandaigua',
			'title'     => 'Andøya, Norway, from a battery-powered shipping container',
			'who'       => 'OJ, Norway',
			'date'      => 'November 14, 2026',
			'place'     => 'Andøya, Norway',
			'lat'       => 69.31,
			'lng'       => 16.12,
			'miles'     => 'about 3,560 miles',
			'quote'     => 'This was a great catch for me. I am thrilled, catching such a weak signal on a crowded frequency, so far away!',
			'story'     => 'OJ listens from a small container far from man-made noise. He caught Elton John\'s "Mona Lisas and Mad Hatters" on The Lake at 4:31 PM, about 15 minutes before our 250-watt daytime signal signs off for the night, plus a promo for the flx.fm app.',
			'photos'    => array(
				array( 'src' => 'norway-1.jpg', 'alt' => 'OJ\'s battery-powered listening container in a field on Andøya', 'pos' => '50% 50%' ),
			),
			'audio'     => '',
			'log'       => array(
				'Station'       => 'WCGR 1550 AM, Canandaigua NY',
				'Heard at'      => 'Andøya, Norway',
				'Date and time' => 'Nov 14, 2026, 21:31 UTC (4:31 PM ET)',
				'Distance'      => 'about 3,560 miles',
				'Power'         => '250 watts, daytime only',
				'Status'        => 'Confirmed Dec 8, 2026',
			),
		),
		array(
			'id'        => 'finland',
			'station'   => 'WFLR',
			'tag'       => 'WFLR 1570 AM · Dundee',
			'title'     => 'Finnish Lapland, 200 miles above the Arctic Circle',
			'who'       => 'Timo Metso and Ismo Kauppi, Finnish DX Association',
			'date'      => 'November 6, 2026',
			'place'     => 'Aihkiniemi, Finland',
			'lat'       => 69.07,
			'lng'       => 28.67,
			'miles'     => '3,838 miles',
			'quote'     => 'We spent a week quite isolated in the famous Aihkiniemi radio monitoring base, nearly 200 miles north of the Arctic Circle in northern Finland. We both live in southern Finland but we annually take a week off from work to travel over 700 miles north to Lapland just to catch rare AM signals. This was our sixth annual trip.',
			'story'     => 'Timo and Ismo listen with Perseus and SDRplay receivers wired to long wire antennas about 1,000 yards long, strung through the forest. They caught WFLR\'s station ID at 4:30 PM Eastern.',
			'photos'    => array(
				array( 'src' => 'finland-1.jpg', 'alt' => 'Timo in the snow at the Aihkiniemi listening base, under a rainbow', 'pos' => '50% 80%' ),
				array( 'src' => 'finland-2.jpg', 'alt' => 'Ismo checking the long wire antennas at sunset', 'pos' => '50% 50%' ),
			),
			'audio'     => 'wflr-1570-finland-2026-11-06.mp3',
			'log'       => array(
				'Station'       => 'WFLR 1570 AM, Dundee NY',
				'Heard at'      => 'Aihkiniemi, Inari, Finland',
				'Date and time' => 'Nov 6, 2026, 21:30 UTC (4:30 PM ET)',
				'Distance'      => '3,838 miles',
				'Equipment'     => 'Microtelecom Perseus, SDRplay RSPdx R2, 1,000-yard long wires',
			),
		),
	);
}

/**
 * Reports for one station.
 *
 * @param string $call Call sign.
 * @return array
 */
function flxlm_heard_for_station( $call ) {
	return array_values(
		array_filter(
			flxlm_heard_reports(),
			function ( $r ) use ( $call ) {
				return strtoupper( $call ) === $r['station'];
			}
		)
	);
}

/**
 * Create the /heard/ page once, so a theme deploy is the whole release (no admin step).
 * Guarded by an option so it costs one autoloaded option read per request.
 */
function flxlm_heard_ensure_page() {
	if ( get_option( 'flxlm_heard_page_v1' ) ) {
		return;
	}
	$page = get_page_by_path( 'heard' );
	if ( ! $page ) {
		$id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_name'    => 'heard',
				'post_title'   => 'Heard Around the World',
				'post_content' => '',
				'post_author'  => 1,
			),
			true
		);
		if ( is_wp_error( $id ) ) {
			return;
		}
	} else {
		$id = $page->ID;
	}
	update_post_meta( $id, '_wp_page_template', 'page-templates/template-heard.php' );
	update_option( 'flxlm_heard_page_v1', (int) $id, true );
}
add_action( 'init', 'flxlm_heard_ensure_page', 20 );

/**
 * Map assets on the /heard/ page only.
 */
function flxlm_heard_enqueue() {
	if ( ! is_page_template( 'page-templates/template-heard.php' ) ) {
		return;
	}
	$dir = get_template_directory();
	$uri = get_template_directory_uri();
	wp_enqueue_style( 'leaflet', 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css', array(), '1.9.4' );
	wp_enqueue_style( 'flxlm-heard', $uri . '/assets/css/heard.css', array( 'flxlm-style', 'leaflet' ), filemtime( $dir . '/assets/css/heard.css' ) );
	wp_enqueue_script( 'leaflet', 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js', array(), '1.9.4', true );
	wp_enqueue_script( 'flxlm-heard-map', $uri . '/assets/js/heard-map.js', array( 'leaflet' ), filemtime( $dir . '/assets/js/heard-map.js' ), true );

	$dots = array();
	foreach ( flxlm_heard_reports() as $r ) {
		$dots[] = array(
			'id'      => $r['id'],
			'station' => $r['station'],
			'place'   => $r['place'],
			'lat'     => $r['lat'],
			'lng'     => $r['lng'],
			'miles'   => $r['miles'],
			'date'    => $r['date'],
		);
	}
	wp_localize_script(
		'flxlm-heard-map',
		'flxlmHeard',
		array(
			'tx'    => flxlm_heard_transmitters(),
			'heard' => $dots,
		)
	);
}
add_action( 'wp_enqueue_scripts', 'flxlm_heard_enqueue', 31 );

/**
 * The "Heard Around the World" link printed under a station page's coverage map.
 *
 * @param string $call Call sign of the station page.
 */
function flxlm_heard_station_link( $call ) {
	$reports = flxlm_heard_for_station( $call );
	if ( ! $reports ) {
		return;
	}
	$r     = $reports[0];
	$short = explode( ' · ', $r['tag'] )[0];
	$url = home_url( '/heard/#' . $r['id'] );
	?>
	<a class="st-heard" href="<?php echo esc_url( $url ); ?>">
		<span class="st-heard__kick">Heard Around the World</span>
		<span class="st-heard__line"><?php echo esc_html( $short . ' reached ' . $r['place'] . ', ' . $r['miles'] . ' away' ); ?></span>
		<span class="st-heard__go">See the map, photos and story <span aria-hidden="true">&rarr;</span></span>
	</a>
	<?php
}
