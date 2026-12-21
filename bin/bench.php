<?php
/**
 * Benchmark of the redirect lookup (#46): what wpfair Redirect adds to a page view with many exact and
 * pattern redirects. Local only, and nothing stays: every row is written inside one transaction that is
 * rolled back at the end.
 *
 * Run: `docker compose run --rm cli wp eval-file wp-content/plugins/wpfair-redirect/bin/bench.php`.
 *
 * Optional arguments after the file: exact counts and pattern counts, for example
 * `... bench.php 0,100,10000,100000 0,100,1000,10000`.
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Conditions;
use Wpfair\Redirect\Matcher;
use Wpfair\Redirect\Path;
use Wpfair\Redirect\Redirect_Store;

defined( 'ABSPATH' ) || exit;

if ( 'local' !== wp_get_environment_type() ) {
	WP_CLI::error( 'The benchmark runs only on a local site.' );
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- local benchmark on the plugin's own table.
global $wpdb;
$wpfair_redirect_args     = $args ?? array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- set by wp eval-file.
$wpfair_redirect_exacts   = array_map( 'intval', explode( ',', $wpfair_redirect_args[0] ?? '0,100,10000,100000' ) );
$wpfair_redirect_patterns = array_map( 'intval', explode( ',', $wpfair_redirect_args[1] ?? '0,100,1000,10000' ) );
$wpfair_redirect_runs     = 300;
$wpfair_redirect_table    = Redirect_Store::table();

/**
 * Inserts rows in chunks of 1,000, straight into the table: Redirect_Store::insert() checks each row and
 * would make the setup slower than the benchmark.
 *
 * @param int    $from  First number.
 * @param int    $count Rows.
 * @param string $type  exact or pattern.
 */
$wpfair_redirect_fill = static function ( int $from, int $count, string $type ) use ( $wpdb, $wpfair_redirect_table ): void {
	$now = gmdate( 'Y-m-d H:i:s' );
	for ( $offset = 0; $offset < $count; $offset += 1000 ) {
		$values = array();
		$last   = $from + min( $count, $offset + 1000 );
		for ( $i = $from + $offset; $i < $last; $i++ ) {
			if ( 'exact' === $type ) {
				$source = "/bench/page-$i";
				$hash   = Path::hash( $source, true, true );
				$match  = 'exact';
				$target = "/bench/new-$i/";
			} else {
				// Half wildcards, half regexes, each under its own first path segment, as real sites have them.
				$source = 0 === $i % 2 ? "/section-$i/*" : "^/archive-$i/(\\d+)/(.*)$";
				$hash   = md5( $source );
				$match  = 0 === $i % 2 ? 'wildcard' : 'regex';
				$target = 0 === $i % 2 ? "/moved-$i/*" : "/moved-$i/\$2";
			}
			$values[] = $wpdb->prepare( '(%s,%s,%s,1,1,%s,%s,%s,301,%s,1,%d,%s,%s)', $source, $hash, $match, 'pass', 'url', $target, '', $i, $now, $now );
		}
		$wpdb->query( "INSERT INTO $wpfair_redirect_table (source, source_hash, match_type, ignore_case, ignore_slash, query_mode, target_type, target, status_code, conditions, enabled, position, created_at, updated_at) VALUES " . implode( ',', $values ) );
	}
};

/**
 * Average time of a callback in microseconds.
 *
 * @param callable $run  Callback.
 * @param int      $runs Runs.
 */
$wpfair_redirect_time = static function ( callable $run, int $runs ): float {
	$start = hrtime( true );
	for ( $i = 0; $i < $runs; $i++ ) {
		$run();
	}
	return ( hrtime( true ) - $start ) / $runs / 1000;
};

$wpfair_redirect_context = Conditions::context();
$wpfair_redirect_rows    = array();
$wpdb->query( 'START TRANSACTION' );
try {
	$wpdb->query( "DELETE FROM $wpfair_redirect_table" );
	$wpfair_redirect_have = array(
		'exact'   => 0,
		'pattern' => 0,
	);
	foreach ( $wpfair_redirect_patterns as $wpfair_redirect_pattern_count ) {
		foreach ( $wpfair_redirect_exacts as $wpfair_redirect_exact_count ) {
			if ( $wpfair_redirect_exact_count > $wpfair_redirect_have['exact'] ) {
				$wpfair_redirect_fill( $wpfair_redirect_have['exact'], $wpfair_redirect_exact_count - $wpfair_redirect_have['exact'], 'exact' );
				$wpfair_redirect_have['exact'] = $wpfair_redirect_exact_count;
			} elseif ( $wpfair_redirect_exact_count < $wpfair_redirect_have['exact'] ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM $wpfair_redirect_table WHERE match_type = 'exact' AND position >= %d", $wpfair_redirect_exact_count ) );
				$wpfair_redirect_have['exact'] = $wpfair_redirect_exact_count;
			}
			if ( $wpfair_redirect_pattern_count > $wpfair_redirect_have['pattern'] ) {
				$wpfair_redirect_fill( $wpfair_redirect_have['pattern'], $wpfair_redirect_pattern_count - $wpfair_redirect_have['pattern'], 'pattern' );
				$wpfair_redirect_have['pattern'] = $wpfair_redirect_pattern_count;
			}
			$wpfair_redirect_cache = Redirect_Store::rebuild();
			$wpfair_redirect_raw   = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name = %s", Redirect_Store::CACHE ) );

			$wpfair_redirect_last   = $wpfair_redirect_pattern_count - 1;
			$wpfair_redirect_row    = array(
				'exact'           => $wpfair_redirect_exact_count,
				'patterns'        => $wpfair_redirect_pattern_count,
				'cache_kb'        => round( strlen( (string) $wpfair_redirect_raw ) / 1024, 1 ),
				'cache_load_us'   => round( $wpfair_redirect_time( static fn() => maybe_unserialize( $wpfair_redirect_raw ), 50 ), 1 ),
				'miss_us'         => round( $wpfair_redirect_time( static fn() => Matcher::find( '/no-redirect-here/page', $wpfair_redirect_context ), $wpfair_redirect_runs ), 1 ),
				'exact_hit_us'    => $wpfair_redirect_exact_count ? round( $wpfair_redirect_time( static fn() => Matcher::find( '/bench/page-' . intdiv( $wpfair_redirect_exact_count, 2 ), $wpfair_redirect_context ), $wpfair_redirect_runs ), 1 ) : '–',
				'last_pattern_us' => $wpfair_redirect_pattern_count ? round(
					$wpfair_redirect_time(
						static fn() => Matcher::find( 0 === $wpfair_redirect_last % 2 ? "/section-$wpfair_redirect_last/a/b" : "/archive-$wpfair_redirect_last/12/b", $wpfair_redirect_context ),
						$wpfair_redirect_runs
					),
					1
				) : '–',
			);
			$wpfair_redirect_rows[] = $wpfair_redirect_row;
			WP_CLI::log( implode( "\t", $wpfair_redirect_row ) );
		}
	}
} finally {
	$wpdb->query( 'ROLLBACK' );
	wp_cache_flush();
}
// phpcs:enable

WP_CLI::log( '' );
WP_CLI\Utils\format_items( 'table', $wpfair_redirect_rows, array_keys( $wpfair_redirect_rows[0] ?? array() ) );
WP_CLI::log( sprintf( 'Times are averages in microseconds over %d lookups (cache load: 50), PHP %s, %s.', $wpfair_redirect_runs, PHP_VERSION, $wpdb->db_server_info() ) );
WP_CLI::log( sprintf( 'Rolled back: %d redirects in the table, as before.', Redirect_Store::count() ) );
