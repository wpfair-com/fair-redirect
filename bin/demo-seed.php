<?php
/**
 * Demo data for a fresh local install and for the listing screenshots: a handful of records per main
 * function, covering its important variants, so every tab, filter and state shows something
 * (.wpfair/.claude/rules/core.md, releases.md). Local only; bin/ is not part of the release ZIP. It replaces
 * the plugin's data and the site's posts and pages, so every run gives the same state. A pull request that
 * adds or changes a function extends this file.
 *
 * Run: `docker compose run --rm cli wp eval-file wp-content/plugins/wpfair-redirect/bin/demo-seed.php`.
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Error_Store;
use Wpfair\Redirect\Link_Scan;
use Wpfair\Redirect\Redirect_Store;
use Wpfair\Redirect\Trace;

defined( 'ABSPATH' ) || exit;

// WordPress caches the environment type for the whole request; tests/php/test-demo-seed.php sets this variable
// before it includes the file. WP-CLI's eval-file runs the file in its own scope, where it is never set.
if ( 'local' !== ( $wpfair_redirect_environment ?? wp_get_environment_type() ) ) {
	WP_CLI::error( 'Demo data runs only on a local site: it replaces the plugin\'s data.' );
}

global $wpdb;
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- local demo data.
// Every table of wpfair_redirect_tables(). TRUNCATE also resets the IDs, so a second run gives the same rows.
foreach ( wpfair_redirect_tables() as $wpfair_redirect_table ) {
	if ( false === $wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $wpfair_redirect_table ) ) ) {
		// Inserting anyway would append the rows below to the old ones.
		WP_CLI::error( 'The old rows of ' . $wpfair_redirect_table . ' could not be deleted, so nothing was added: ' . $wpdb->last_error );
	}
}
delete_transient( 'wpfair_redirect_health' );
// As after an activation: the next visit of the Plugins screen offers to import the redirects below (#224).
update_option( 'wpfair_redirect_onboarding', array( 'pending' => true ), false );
Trace::stop();
update_option( 'permalink_structure', '/%postname%/' );
update_option( 'blogname', 'wpfair.com' );
update_option( 'wpfair_redirect_settings', array_merge( wpfair_redirect_get_settings(), array( 'auto_posts' => false ) ) );
flush_rewrite_rules();

// Content the redirects point to.
foreach ( get_posts(
	array(
		'post_type'      => array( 'post', 'page' ),
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
	)
) as $wpfair_redirect_id ) {
	wp_delete_post( $wpfair_redirect_id, true );
}
$wpfair_redirect_pages = array();
foreach ( array(
	'about'          => 'About us',
	'contact'        => 'Contact',
	'shop'           => 'Shop',
	'brewing-guides' => 'Brewing guides',
	'wholesale'      => 'Wholesale',
	'privacy'        => 'Privacy policy',
) as $wpfair_redirect_slug => $wpfair_redirect_title ) {
	$wpfair_redirect_pages[ $wpfair_redirect_slug ] = wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => 'publish',
			'post_title'  => $wpfair_redirect_title,
			'post_name'   => $wpfair_redirect_slug,
		)
	);
}
foreach ( array(
	'how-to-brew-pour-over-coffee' => 'How to brew pour-over coffee',
	'cold-brew-at-home'            => 'Cold brew at home',
	'espresso-grind-size'          => 'Finding the right espresso grind size',
	'single-origin-ethiopia'       => 'Single origin: Ethiopia Yirgacheffe',
) as $wpfair_redirect_slug => $wpfair_redirect_title ) {
	wp_insert_post(
		array(
			'post_status' => 'publish',
			'post_title'  => $wpfair_redirect_title,
			'post_name'   => $wpfair_redirect_slug,
		)
	);
}

Redirect_Store::defer();
$wpfair_redirect_rows = array(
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
foreach ( $wpfair_redirect_rows as $wpfair_redirect_row ) {
	Redirect_Store::insert(
		array(
			'source'      => $wpfair_redirect_row[0],
			'target'      => $wpfair_redirect_row[1],
			'status_code' => $wpfair_redirect_row[2],
			'match_type'  => $wpfair_redirect_row[3],
			'group_name'  => $wpfair_redirect_row[4],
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
// A campaign with an end date: the list names it under the source (#183), like the condition of /menu.
Redirect_Store::insert(
	array(
		'source'      => '/advent-calendar',
		'target'      => '/shop/',
		'status_code' => 302,
		'group_name'  => 'Campaigns',
		'starts_at'   => gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS ),
		'ends_at'     => gmdate( 'Y-m-d 23:59:00', time() + 24 * DAY_IN_SECONDS ),
	)
);
foreach ( array(
	array( 'beans', 'https://shop.northwind.example/beans?utm_source=go', 'Shop' ),
	array( 'newsletter', 'https://northwind.example/newsletter/', 'Marketing' ),
	array( 'grinder', 'https://www.amazon.example/dp/B0GRINDER?tag=northwind-21', 'Affiliate' ),
	array( 'podcast', 'https://podcasts.example.com/northwind', 'Marketing' ),
	array( 'workshop', 'https://events.example.com/northwind-latte-art', 'Events' ),
) as $wpfair_redirect_link ) {
	Redirect_Store::insert(
		array(
			'source'     => $wpfair_redirect_link[0],
			'target'     => $wpfair_redirect_link[1],
			'kind'       => 'short',
			'group_name' => $wpfair_redirect_link[2],
		)
	);
}
// A redirect that came from the 404 log (that entry shows as fixed below) and one that is switched off.
$wpfair_redirect_fixed = Redirect_Store::insert(
	array(
		'source'     => '/espresso-guide',
		'target'     => '/espresso-grind-size/',
		'group_name' => 'Content',
		'note'       => 'From the 404 log.',
	)
);
Redirect_Store::insert(
	array(
		'source'      => '/summer-sale',
		'target'      => '/shop/',
		'status_code' => 302,
		'group_name'  => 'Campaigns',
		'enabled'     => false,
	)
);
Redirect_Store::resume();

// Thirty days of clicks: weekdays busier, short links with a campaign peak, bots a small share.
$wpfair_redirect_tables = wpfair_redirect_tables();
foreach ( Redirect_Store::query() as $wpfair_redirect_index => $wpfair_redirect_redirect ) {
	$wpfair_redirect_total = 0;
	$wpfair_redirect_short = 'short' === $wpfair_redirect_redirect['kind'];
	$wpfair_redirect_base  = $wpfair_redirect_short ? 20 + ( $wpfair_redirect_index * 7 ) % 25 : 3 + ( $wpfair_redirect_index * 5 ) % 14;
	for ( $wpfair_redirect_day = 29; $wpfair_redirect_day >= 0; $wpfair_redirect_day-- ) {
		$wpfair_redirect_time    = time() - $wpfair_redirect_day * DAY_IN_SECONDS;
		$wpfair_redirect_weekend = in_array( (int) gmdate( 'N', $wpfair_redirect_time ), array( 6, 7 ), true );
		$wpfair_redirect_peak    = $wpfair_redirect_short && $wpfair_redirect_day >= 8 && $wpfair_redirect_day <= 11 ? 2.6 : 1;
		$wpfair_redirect_hits    = (int) round( ( $wpfair_redirect_base * ( $wpfair_redirect_weekend ? 0.6 : 1 ) * $wpfair_redirect_peak ) * ( 0.8 + ( ( $wpfair_redirect_day * 37 + $wpfair_redirect_index * 11 ) % 40 ) / 100 ) );
		if ( $wpfair_redirect_hits < 1 ) {
			continue;
		}
		$wpfair_redirect_total += $wpfair_redirect_hits;
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (redirect_id, day, hits, mobile, bots) VALUES (%d, %s, %d, %d, %d)', $wpfair_redirect_tables['stats'], $wpfair_redirect_redirect['id'], gmdate( 'Y-m-d', $wpfair_redirect_time ), $wpfair_redirect_hits, (int) round( $wpfair_redirect_hits * 0.58 ), (int) round( $wpfair_redirect_hits * 0.06 ) ) );
	}
	$wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = %d, last_hit = %s WHERE id = %d', $wpfair_redirect_tables['redirects'], $wpfair_redirect_total + 40 * ( $wpfair_redirect_index % 5 ), gmdate( 'Y-m-d H:i:s', time() - ( 300 + $wpfair_redirect_index * 917 ) ), $wpfair_redirect_redirect['id'] ) );
	$wpfair_redirect_hosts = $wpfair_redirect_short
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
	foreach ( $wpfair_redirect_hosts as $wpfair_redirect_host => $wpfair_redirect_share ) {
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (redirect_id, day, host, path, page_hash, hits) VALUES (%d, %s, %s, %s, %s, %d)', $wpfair_redirect_tables['pages'], $wpfair_redirect_redirect['id'], gmdate( 'Y-m-d' ), $wpfair_redirect_host, '/', md5( $wpfair_redirect_host . '/' ), max( 1, (int) round( $wpfair_redirect_total * $wpfair_redirect_share ) ) ) );
	}
	// Device type, browser and country of the clicks, as Stats::count() stores them.
	foreach ( array(
		'device'  => array(
			'mobile'  => 0.52,
			'desktop' => 0.4,
			'tablet'  => 0.08,
		),
		'browser' => array(
			'chrome'  => 0.48,
			'safari'  => 0.34,
			'firefox' => 0.1,
			'edge'    => 0.08,
		),
		'country' => array(
			'DE'      => 0.41,
			'US'      => 0.27,
			'AT'      => 0.12,
			'unknown' => 0.2,
		),
	) as $wpfair_redirect_dimension => $wpfair_redirect_shares ) {
		foreach ( $wpfair_redirect_shares as $wpfair_redirect_value => $wpfair_redirect_share ) {
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (redirect_id, day, dimension, value, hits) VALUES (%d, %s, %s, %s, %d)', $wpfair_redirect_tables['breakdown'], $wpfair_redirect_redirect['id'], gmdate( 'Y-m-d' ), $wpfair_redirect_dimension, $wpfair_redirect_value, max( 1, (int) round( $wpfair_redirect_total * $wpfair_redirect_share ) ) ) );
		}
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
) as $wpfair_redirect_url => $wpfair_redirect_entry ) {
	Error_Store::merge(
		array(
			'url'        => $wpfair_redirect_url,
			'hits'       => $wpfair_redirect_entry[0],
			'first_seen' => gmdate( 'Y-m-d H:i:s', time() - 21 * DAY_IN_SECONDS ),
			'last_seen'  => gmdate( 'Y-m-d H:i:s', time() - ( 3600 * $wpfair_redirect_entry[0] ) % 86400 ),
			'referrer'   => $wpfair_redirect_entry[1],
		)
	);
}
$wpdb->query( $wpdb->prepare( 'UPDATE %i SET imported_hits = 0', $wpfair_redirect_tables['errors'] ) );
// Every status of the log: one entry ignored, one fixed by the redirect above, the rest open.
$wpfair_redirect_errors = array_column( Error_Store::query(), 'id', 'url' );
Error_Store::set_status( array( $wpfair_redirect_errors['/wp-content/menu.pdf'] ), 'ignored' );
if ( is_int( $wpfair_redirect_fixed ) ) {
	Error_Store::set_status( array( $wpfair_redirect_errors['/espresso-guide'] ), 'fixed', $wpfair_redirect_fixed );
}

// Broken links: a post with links of every kind the Broken links tab tells apart, read by the scan and
// answered as a check would (no request leaves the site): internal 404, internal link through a redirect,
// external 404 and 503 after their failed checks, an ignored one and a working one, a missing image with its
// alt text and an ACF Link field (its title is the link text, the field the place).
$wpfair_redirect_post = wp_insert_post(
	array(
		'post_status'  => 'publish',
		'post_title'   => 'Where to buy our beans',
		'post_name'    => 'where-to-buy',
		'post_content' => implode(
			"\n",
			array(
				'<p><a href="/brewing-guides/aeropress">AeroPress guide</a></p>',
				'<p><a href="/store">Our store</a></p>',
				'<p><a href="/about/">About us</a></p>',
				'<p><a href="https://beans-supplier.example/catalog">Supplier catalog</a></p>',
				'<p><a href="https://old-roaster.example/">Our old roaster</a></p>',
				'<p><a href="https://partner.example/2023-offer">Partner offer 2023</a></p>',
				'<p><img src="/wp-content/uploads/2023/05/roastery-team.jpg" alt="Our team at the roastery"></p>',
			)
		),
		// What ACF stores for a Link field named cta; the scan reads it without ACF active.
		'meta_input'   => array(
			'cta'  => array(
				'title'  => 'Download the wholesale price list',
				'url'    => '/wholesale/price-list.pdf',
				'target' => '',
			),
			'_cta' => 'field_wpfair_redirect_demo_cta',
		),
	)
);
Link_Scan::scan_post( $wpfair_redirect_post );
foreach ( array(
	home_url( '/brewing-guides/aeropress' )  => array( 404, '', 0, 0 ),
	home_url( '/store' )                     => array( 301, home_url( '/shop/' ), 0, 0 ),
	home_url( '/about/' )                    => array( 200, '', 0, 0 ),
	'https://beans-supplier.example/catalog' => array( 404, '', 2, 0 ),
	'https://old-roaster.example/'           => array( 503, '', 2, 0 ),
	'https://partner.example/2023-offer'     => array( 410, '', 2, 1 ),
	home_url( '/wp-content/uploads/2023/05/roastery-team.jpg' ) => array( 404, '', 0, 0 ),
	home_url( '/wholesale/price-list.pdf' )  => array( 404, '', 0, 0 ),
) as $wpfair_redirect_url => $wpfair_redirect_answer ) {
	$wpfair_redirect_checked = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
	$wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %d, location = %s, checked = %s, failures = %d, failed = IF(%d > 0, %s, NULL), ignored = %d WHERE url_hash = %s', $wpfair_redirect_tables['links'], $wpfair_redirect_answer[0], $wpfair_redirect_answer[1], $wpfair_redirect_checked, $wpfair_redirect_answer[2], $wpfair_redirect_answer[2], $wpfair_redirect_checked, $wpfair_redirect_answer[3], md5( $wpfair_redirect_url ) ) );
}
update_option(
	Link_Scan::STATE,
	array_merge(
		Link_Scan::state(),
		array(
			'phase'    => 'done',
			'started'  => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
			'finished' => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS + 40 ),
			'scanned'  => count(
				get_posts(
					array(
						'post_type'      => array( 'post', 'page' ),
						'posts_per_page' => -1,
						'fields'         => 'ids',
					)
				)
			),
			'checked'  => 8,
		)
	),
	false
);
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

// The first-visit tour counts as seen for every user, so screenshots show the screens (the Tour pattern keeps
// the flag in @wordpress/preferences, which WordPress stores in this user option).
foreach ( get_users( array( 'fields' => 'ID' ) ) as $wpfair_redirect_user ) {
	$wpfair_redirect_prefs                                 = get_user_option( 'persisted_preferences', (int) $wpfair_redirect_user );
	$wpfair_redirect_prefs                                 = is_array( $wpfair_redirect_prefs ) ? $wpfair_redirect_prefs : array();
	$wpfair_redirect_prefs['wpfair-redirect']['tour-main'] = true;
	update_user_option( (int) $wpfair_redirect_user, 'persisted_preferences', $wpfair_redirect_prefs );
}

// Automatic redirects were off only while the demo content was created.
update_option( 'wpfair_redirect_settings', array_merge( wpfair_redirect_get_settings(), array( 'auto_posts' => true ) ) );

WP_CLI::success( sprintf( 'Demo data replaced: %d redirects and short links, %d URLs in the 404 log, %d broken links.', Redirect_Store::count(), Error_Store::count(), Link_Scan::open_count() ) );
