<?php
/**
 * Redirects for the server export check (#45, tests/server/check.sh), in the group "Server check".
 * `wp eval-file … cases.php add` creates them and prints their IDs, `… cases.php remove` deletes them.
 * Local only.
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Redirect_Store;

defined( 'ABSPATH' ) || exit;

if ( 'local' !== wp_get_environment_type() ) {
	WP_CLI::error( 'The server check runs only on a local site.' );
}

$wpfair_redirect_group = 'Server check';
foreach ( Redirect_Store::query( array( 'group_name' => $wpfair_redirect_group ) ) as $wpfair_redirect_row ) {
	Redirect_Store::delete( array( $wpfair_redirect_row['id'] ) );
}
if ( 'add' !== ( $args[0] ?? '' ) ) { // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- set by wp eval-file.
	return;
}

// Each case: source, target, and what differs from the defaults (exact, ignore case and slash, pass, 301).
$wpfair_redirect_cases = array(
	array( '/sc-old', '/sc-new/' ),
	array(
		'/sc-Case',
		'/sc-case-target/',
		array(
			'ignore_case' => false,
			'status_code' => 302,
		),
	),
	array( '/sc-slash/', '/sc-slash-target/', array( 'ignore_slash' => false ) ),
	array( '/sc-search?q=coffee', '/sc-shop/', array( 'query_mode' => 'ignore' ) ),
	array(
		'/sc-filter?a=1&b=2',
		'/sc-filtered/',
		array(
			'query_mode'  => 'exact',
			'status_code' => 307,
		),
	),
	array(
		'/sc-strict',
		'/sc-strict-target/',
		array(
			'query_mode'  => 'exact',
			'status_code' => 308,
		),
	),
	array(
		'/sc-ignore',
		'/sc-ignored/',
		array(
			'query_mode'  => 'ignore',
			'status_code' => 303,
		),
	),
	array( '/sc-fragment', '/sc-page/#top' ),
	array( '/sc-external', 'https://example.com/landing' ),
	array( '/sc-gone', '', array( 'status_code' => 410 ) ),
	array( '/sc-legal', '', array( 'status_code' => 451 ) ),
	array( '/sc-kaffee-größe', '/sc-kaffee/' ),
	array( '/sc-with space', '/sc-space/' ),
	array( '/sc-percent%25literal', '/sc-percent/' ),
	array( '/sc-blog/*', '/sc-news/*', array( 'match_type' => 'wildcard' ) ),
	array( '/sc-two/*/*', '/sc-pair/*/*', array( 'match_type' => 'wildcard' ) ),
	array(
		'/sc-docs/*/old',
		'/sc-help/*/new',
		array(
			'match_type'  => 'wildcard',
			'status_code' => 302,
		),
	),
	array(
		'/sc-files/*',
		'/sc-archive/*',
		array(
			'match_type' => 'wildcard',
			'query_mode' => 'ignore',
		),
	),
	array(
		'^/sc-product/(\d+)$',
		'/sc-shop/?p=$1',
		array(
			'match_type' => 'regex',
			'query_mode' => 'ignore',
		),
	),
	array( '^/sc-cat/(.+?)/?$', '/sc-topics/$1/', array( 'match_type' => 'regex' ) ),
	array( 'sc-legacy-(\d+)$', '/sc-item-$1', array( 'match_type' => 'regex' ) ),
	array(
		'^/sc-exact-regex$',
		'/sc-er/',
		array(
			'match_type' => 'regex',
			'query_mode' => 'exact',
		),
	),
	array(
		'^/sc-Upper/(.*)',
		'/sc-upper/$1',
		array(
			'match_type'  => 'regex',
			'ignore_case' => false,
		),
	),
	// Left out, with a reason.
	array(
		'/sc-conditions',
		'/x/',
		array(
			'conditions' => array(
				array(
					'type'     => 'device',
					'operator' => 'is',
					'value'    => 'mobile',
				),
			),
		),
	),
	array( '/sc-schedule', '/x/', array( 'ends_at' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ) ),
	array( '/sc-off', '/x/', array( 'enabled' => false ) ),
	array( '/sc-pass-source?q=1', '/x/' ),
	array( '/sc-pass-target', '/x/?ref=1' ),
);
$wpfair_redirect_ids = array();
foreach ( $wpfair_redirect_cases as $wpfair_redirect_case ) {
	$wpfair_redirect_id = Redirect_Store::insert(
		array_merge(
			array(
				'source'     => $wpfair_redirect_case[0],
				'target'     => $wpfair_redirect_case[1],
				'group_name' => $wpfair_redirect_group,
			),
			$wpfair_redirect_case[2] ?? array()
		)
	);
	if ( is_wp_error( $wpfair_redirect_id ) ) {
		WP_CLI::error( $wpfair_redirect_case[0] . ': ' . $wpfair_redirect_id->get_error_message() );
	}
	$wpfair_redirect_ids[] = $wpfair_redirect_id;
}
WP_CLI::line( implode( ',', $wpfair_redirect_ids ) );
