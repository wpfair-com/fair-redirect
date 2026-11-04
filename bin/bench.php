<?php
/**
 * Benchmark of the redirect lookup (#46): what Fair Redirect adds to a page view with many exact and
 * pattern redirects. Local only, and nothing stays: every row is written inside one transaction that is
 * rolled back at the end.
 *
 * Run: `docker compose run --rm cli wp eval-file wp-content/plugins/fair-redirect/bin/bench.php`.
 *
 * Optional arguments after the file: exact counts and pattern counts, for example
 * `... bench.php 0,100,10000,100000 0,100,1000,10000`.
 *
 * @package Fair\Redirect
 */

use Fair\Redirect\Conditions;
use Fair\Redirect\Matcher;
use Fair\Redirect\Path;
use Fair\Redirect\Redirect_Store;

defined( 'ABSPATH' ) || exit;

if ( 'local' !== wp_get_environment_type() ) {
	WP_CLI::error( 'The benchmark runs only on a local site.' );
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- local benchmark on the plugin's own table.
global $wpdb;
$fair_redirect_args     = $args ?? array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- set by wp eval-file.
$fair_redirect_exacts   = array_map( 'intval', explode( ',', $fair_redirect_args[0] ?? '0,100,10000,100000' ) );
$fair_redirect_patterns = array_map( 'intval', explode( ',', $fair_redirect_args[1] ?? '0,100,1000,10000' ) );
$fair_redirect_runs     = 300;
$fair_redirect_table    = Redirect_Store::table();

/**
 * Inserts rows in chunks of 1,000, straight into the table: Redirect_Store::insert() checks each row and
 * would make the setup slower than the benchmark.
 *
 * @param int    $from  First number.
 * @param int    $count Rows.
 * @param string $type  exact or pattern.
 */
$fair_redirect_fill = static function ( int $from, int $count, string $type ) use ( $wpdb, $fair_redirect_table ): void {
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
		$wpdb->query( "INSERT INTO $fair_redirect_table (source, source_hash, match_type, ignore_case, ignore_slash, query_mode, target_type, target, status_code, conditions, enabled, position, created_at, updated_at) VALUES " . implode( ',', $values ) );
	}
};

/**
 * Average time of a callback in microseconds.
 *
 * @param callable $run  Callback.
 * @param int      $runs Runs.
 */
$fair_redirect_time = static function ( callable $run, int $runs ): float {
	$start = hrtime( true );
	for ( $i = 0; $i < $runs; $i++ ) {
		$run();
	}
	return ( hrtime( true ) - $start ) / $runs / 1000;
};

$fair_redirect_context = Conditions::context();
$fair_redirect_rows    = array();
$wpdb->query( 'START TRANSACTION' );
try {
	$wpdb->query( "DELETE FROM $fair_redirect_table" );
	$fair_redirect_have = array(
		'exact'   => 0,
		'pattern' => 0,
	);
	foreach ( $fair_redirect_patterns as $fair_redirect_pattern_count ) {
		foreach ( $fair_redirect_exacts as $fair_redirect_exact_count ) {
			if ( $fair_redirect_exact_count > $fair_redirect_have['exact'] ) {
				$fair_redirect_fill( $fair_redirect_have['exact'], $fair_redirect_exact_count - $fair_redirect_have['exact'], 'exact' );
				$fair_redirect_have['exact'] = $fair_redirect_exact_count;
			} elseif ( $fair_redirect_exact_count < $fair_redirect_have['exact'] ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM $fair_redirect_table WHERE match_type = 'exact' AND position >= %d", $fair_redirect_exact_count ) );
				$fair_redirect_have['exact'] = $fair_redirect_exact_count;
			}
			if ( $fair_redirect_pattern_count > $fair_redirect_have['pattern'] ) {
				$fair_redirect_fill( $fair_redirect_have['pattern'], $fair_redirect_pattern_count - $fair_redirect_have['pattern'], 'pattern' );
				$fair_redirect_have['pattern'] = $fair_redirect_pattern_count;
			}
			$fair_redirect_cache = Redirect_Store::rebuild();
			$fair_redirect_raw   = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name = %s", Redirect_Store::CACHE ) );

			$fair_redirect_last   = $fair_redirect_pattern_count - 1;
			$fair_redirect_row    = array(
				'exact'           => $fair_redirect_exact_count,
				'patterns'        => $fair_redirect_pattern_count,
				'cache_kb'        => round( strlen( (string) $fair_redirect_raw ) / 1024, 1 ),
				'cache_load_us'   => round( $fair_redirect_time( static fn() => maybe_unserialize( $fair_redirect_raw ), 50 ), 1 ),
				'miss_us'         => round( $fair_redirect_time( static fn() => Matcher::find( '/no-redirect-here/page', $fair_redirect_context ), $fair_redirect_runs ), 1 ),
				'exact_hit_us'    => $fair_redirect_exact_count ? round( $fair_redirect_time( static fn() => Matcher::find( '/bench/page-' . intdiv( $fair_redirect_exact_count, 2 ), $fair_redirect_context ), $fair_redirect_runs ), 1 ) : '–',
				'last_pattern_us' => $fair_redirect_pattern_count ? round(
					$fair_redirect_time(
						static fn() => Matcher::find( 0 === $fair_redirect_last % 2 ? "/section-$fair_redirect_last/a/b" : "/archive-$fair_redirect_last/12/b", $fair_redirect_context ),
						$fair_redirect_runs
					),
					1
				) : '–',
			);
			$fair_redirect_rows[] = $fair_redirect_row;
			WP_CLI::log( implode( "\t", $fair_redirect_row ) );
		}
	}
} finally {
	$wpdb->query( 'ROLLBACK' );
	wp_cache_flush();
}
// phpcs:enable

WP_CLI::log( '' );
WP_CLI\Utils\format_items( 'table', $fair_redirect_rows, array_keys( $fair_redirect_rows[0] ?? array() ) );
WP_CLI::log( sprintf( 'Times are averages in microseconds over %d lookups (cache load: 50), PHP %s, %s.', $fair_redirect_runs, PHP_VERSION, $wpdb->db_server_info() ) );
WP_CLI::log( sprintf( 'Rolled back: %d redirects in the table, as before.', Redirect_Store::count() ) );
