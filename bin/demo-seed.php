<?php
/**
 * Demo data for screenshots on the local site: `docker compose run --rm cli wp eval-file
 * wp-content/plugins/fair-redirect/bin/demo-seed.php`. Deletes every redirect, 404 entry, statistic
 * and trace entry of the site first. Local only; bin/ is not part of the release ZIP.
 *
 * @package Fair\Redirect
 */

use Fair\Redirect\Error_Store;
use Fair\Redirect\Redirect_Store;
use Fair\Redirect\Trace;

defined( 'ABSPATH' ) || exit;

if ( 'local' !== wp_get_environment_type() ) {
	WP_CLI::error( 'Demo data only on a local site.' );
}

global $wpdb;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- local demo data.
foreach ( fair_redirect_tables() as $fair_redirect_table ) {
	$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $fair_redirect_table ) );
}
delete_transient( 'fair_redirect_health' );
delete_option( 'fair_redirect_onboarding' );
Trace::stop();
update_option( 'permalink_structure', '/%postname%/' );
update_option( 'blogname', 'Northwind Coffee' );
update_option( 'fair_redirect_settings', array_merge( fair_redirect_get_settings(), array( 'auto_posts' => false ) ) );
flush_rewrite_rules();

// Content the redirects point to.
foreach ( get_posts(
	array(
		'post_type'      => array( 'post', 'page' ),
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
	)
) as $fair_redirect_id ) {
	wp_delete_post( $fair_redirect_id, true );
}
$fair_redirect_pages = array();
foreach ( array(
	'about'          => 'About us',
	'contact'        => 'Contact',
	'shop'           => 'Shop',
	'brewing-guides' => 'Brewing guides',
	'wholesale'      => 'Wholesale',
	'privacy'        => 'Privacy policy',
) as $fair_redirect_slug => $fair_redirect_title ) {
	$fair_redirect_pages[ $fair_redirect_slug ] = wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => 'publish',
			'post_title'  => $fair_redirect_title,
			'post_name'   => $fair_redirect_slug,
		)
	);
}
foreach ( array(
	'how-to-brew-pour-over-coffee' => 'How to brew pour-over coffee',
	'cold-brew-at-home'            => 'Cold brew at home',
	'espresso-grind-size'          => 'Finding the right espresso grind size',
	'single-origin-ethiopia'       => 'Single origin: Ethiopia Yirgacheffe',
) as $fair_redirect_slug => $fair_redirect_title ) {
	wp_insert_post(
		array(
			'post_status' => 'publish',
			'post_title'  => $fair_redirect_title,
			'post_name'   => $fair_redirect_slug,
		)
	);
}

Redirect_Store::defer();
$fair_redirect_rows = array(
	array( '/about-us.html', '/about/', 301, 'exact', 'Old site' ),
	array( '/contact.php', '/contact/', 301, 'exact', 'Old site' ),
	array( '/blog/*', '/*', 301, 'wildcard', 'Old site' ),
	array( '^/product/(\d+)$', '/shop/?product=$1', 301, 'regex', 'Old site' ),
	array( '/store', '/shop/', 301, 'exact', 'Old site' ),
	array( '/coffee-subscription', '/shop/', 302, 'exact', 'Campaigns' ),
	array( '/black-friday', '/shop/', 307, 'exact', 'Campaigns' ),
	array( '/guides/pour-over', '/how-to-brew-pour-over-coffee/', 301, 'exact', 'Content' ),
	array( '/b2b', '/wholesale/', 301, 'exact', 'Content' ),
	array( '/data-protection', '/privacy/', 301, 'exact', 'Content' ),
	array( '/seasonal-blend-2024', '', 410, 'exact', 'Content' ),
);
foreach ( $fair_redirect_rows as $fair_redirect_row ) {
	Redirect_Store::insert(
		array(
			'source'      => $fair_redirect_row[0],
			'target'      => $fair_redirect_row[1],
			'status_code' => $fair_redirect_row[2],
			'match_type'  => $fair_redirect_row[3],
			'group_name'  => $fair_redirect_row[4],
		)
	);
}
Redirect_Store::insert(
	array(
		'source'     => '/menu',
		'target'     => '/shop/?view=mobile',
		'group_name' => 'Content',
		'note'       => 'Phones get the compact menu.',
		'conditions' => array(
			array(
				'type'  => 'device',
				'value' => 'mobile',
			),
		),
	)
);
foreach ( array(
	array( 'beans', 'https://shop.northwind.example/beans?utm_source=go', 'Shop' ),
	array( 'newsletter', 'https://northwind.example/newsletter/', 'Marketing' ),
	array( 'grinder', 'https://www.amazon.example/dp/B0GRINDER?tag=northwind-21', 'Affiliate' ),
	array( 'podcast', 'https://podcasts.example.com/northwind', 'Marketing' ),
	array( 'workshop', 'https://events.example.com/northwind-latte-art', 'Events' ),
) as $fair_redirect_link ) {
	Redirect_Store::insert(
		array(
			'source'     => $fair_redirect_link[0],
			'target'     => $fair_redirect_link[1],
			'kind'       => 'short',
			'group_name' => $fair_redirect_link[2],
		)
	);
}
Redirect_Store::resume();

// Thirty days of clicks: weekdays busier, short links with a campaign peak, bots a small share.
$fair_redirect_tables = fair_redirect_tables();
foreach ( Redirect_Store::query() as $fair_redirect_index => $fair_redirect_redirect ) {
	$fair_redirect_total = 0;
	$fair_redirect_short = 'short' === $fair_redirect_redirect['kind'];
	$fair_redirect_base  = $fair_redirect_short ? 20 + ( $fair_redirect_index * 7 ) % 25 : 3 + ( $fair_redirect_index * 5 ) % 14;
	for ( $fair_redirect_day = 29; $fair_redirect_day >= 0; $fair_redirect_day-- ) {
		$fair_redirect_time    = time() - $fair_redirect_day * DAY_IN_SECONDS;
		$fair_redirect_weekend = in_array( (int) gmdate( 'N', $fair_redirect_time ), array( 6, 7 ), true );
		$fair_redirect_peak    = $fair_redirect_short && $fair_redirect_day >= 8 && $fair_redirect_day <= 11 ? 2.6 : 1;
		$fair_redirect_hits    = (int) round( ( $fair_redirect_base * ( $fair_redirect_weekend ? 0.6 : 1 ) * $fair_redirect_peak ) * ( 0.8 + ( ( $fair_redirect_day * 37 + $fair_redirect_index * 11 ) % 40 ) / 100 ) );
		if ( $fair_redirect_hits < 1 ) {
			continue;
		}
		$fair_redirect_total += $fair_redirect_hits;
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (redirect_id, day, hits, mobile, bots) VALUES (%d, %s, %d, %d, %d)', $fair_redirect_tables['stats'], $fair_redirect_redirect['id'], gmdate( 'Y-m-d', $fair_redirect_time ), $fair_redirect_hits, (int) round( $fair_redirect_hits * 0.58 ), (int) round( $fair_redirect_hits * 0.06 ) ) );
	}
	$wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = %d, last_hit = %s WHERE id = %d', $fair_redirect_tables['redirects'], $fair_redirect_total + 40 * ( $fair_redirect_index % 5 ), gmdate( 'Y-m-d H:i:s', time() - ( 300 + $fair_redirect_index * 917 ) ), $fair_redirect_redirect['id'] ) );
	$fair_redirect_hosts = $fair_redirect_short
		? array(
			'www.instagram.com' => 0.38,
			'mail.example.com'  => 0.24,
			't.co'              => 0.14,
			'www.youtube.com'   => 0.09,
		)
		: array(
			'www.google.com' => 0.55,
			'duckduckgo.com' => 0.08,
			'www.bing.com'   => 0.06,
		);
	foreach ( $fair_redirect_hosts as $fair_redirect_host => $fair_redirect_share ) {
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (redirect_id, day, host, path, page_hash, hits) VALUES (%d, %s, %s, %s, %s, %d)', $fair_redirect_tables['pages'], $fair_redirect_redirect['id'], gmdate( 'Y-m-d' ), $fair_redirect_host, '/', md5( $fair_redirect_host . '/' ), max( 1, (int) round( $fair_redirect_total * $fair_redirect_share ) ) ) );
	}
}

// 404 errors a real site collects.
foreach ( array(
	'/cold-brew-recipe'         => array( 64, 'https://www.pinterest.com/' ),
	'/espresso-guide'           => array( 41, 'https://www.google.com/' ),
	'/shop/gift-cards'          => array( 23, 'https://northwind.example/newsletter/' ),
	'/events/latte-art-2023'    => array( 12, 'https://www.facebook.com/' ),
	'/wp-content/menu.pdf'      => array( 9, '' ),
	'/brewing-guides/aeropress' => array( 7, 'https://www.reddit.com/' ),
) as $fair_redirect_url => $fair_redirect_entry ) {
	Error_Store::merge(
		array(
			'url'        => $fair_redirect_url,
			'hits'       => $fair_redirect_entry[0],
			'first_seen' => gmdate( 'Y-m-d H:i:s', time() - 21 * DAY_IN_SECONDS ),
			'last_seen'  => gmdate( 'Y-m-d H:i:s', time() - ( 3600 * $fair_redirect_entry[0] ) % 86400 ),
			'referrer'   => $fair_redirect_entry[1],
		)
	);
}
$wpdb->query( $wpdb->prepare( 'UPDATE %i SET imported_hits = 0', $fair_redirect_tables['errors'] ) );
// phpcs:enable

// Another plugin's redirects, so the import has something to offer.
update_option(
	'301_redirects',
	array(
		'/old-shop'       => '/shop/',
		'/about-company'  => '/about/',
		'/team'           => '/about/',
		'/coffee-blog/*'  => '/*',
		'/contact-us'     => '/contact/',
		'/wholesale-info' => '/wholesale/',
		'/store'          => '/shop/',
	)
);
update_option( '301_redirects_wildcard', 'true' );

// Automatic redirects were off only while the demo content was created.
update_option( 'fair_redirect_settings', array_merge( fair_redirect_get_settings(), array( 'auto_posts' => true ) ) );

WP_CLI::success( sprintf( 'Demo data: %d redirects and short links, 6 URLs in the 404 log.', Redirect_Store::count() ) );
