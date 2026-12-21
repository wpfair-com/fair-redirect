<?php
/**
 * Import from All 404 Redirect to Homepage (#37): no per-URL redirects, only the 404 log in table
 * `redirects_404` (full URLs, one row per URL, visitor and hour). See docs/IMPORT-SOURCES.md, section
 * all-404-redirect-to-homepage.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;
use Wpfair\Redirect\Path;

defined( 'ABSPATH' ) || exit;

/**
 * All 404 Redirect to Homepage by wp-buy (Clogica).
 */
class All_404_Redirect_To_Homepage extends Source {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'all-404-redirect-to-homepage';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'All 404 Redirect to Homepage';
	}

	/**
	 * Why only the log comes in.
	 */
	public function notes(): string {
		return __( 'The rule that sends every 404 error to one page is not imported, because it hides real errors. The 404 errors tab shows these URLs instead, so you can redirect each one where it belongs.', 'wpfair-redirect' );
	}

	/**
	 * No per-URL redirects.
	 */
	public function detect(): int {
		return 0;
	}

	/**
	 * No per-URL redirects.
	 *
	 * @param int $offset Unused.
	 * @param int $limit  Unused.
	 * @return array<int,array<string,mixed>>
	 */
	public function read( int $offset, int $limit ): array {
		unset( $offset, $limit );
		return array();
	}

	/**
	 * Number of distinct logged URLs.
	 */
	public function detect_404(): int {
		global $wpdb;
		$table = $this->table( 'redirects_404' );
		if ( ! $this->table_exists( $table ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads another plugin's table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT url) FROM %i', $table ) );
	}

	/**
	 * 404 log, one entry per URL. `last_redirected` is in the site's time zone; `created_at` is a MySQL
	 * timestamp and taken as UTC.
	 *
	 * @param int $offset Entries to skip.
	 * @param int $limit  Entries at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read_404( int $offset, int $limit ): array {
		global $wpdb;
		$table = $this->table( 'redirects_404' );
		if ( ! $this->table_exists( $table ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads another plugin's table in batches.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT url, SUM(count) AS hits, MIN(created_at) AS first_seen, MAX(last_redirected) AS last_seen, MAX(referrer) AS referrer FROM %i GROUP BY url ORDER BY url ASC LIMIT %d OFFSET %d', $table, $limit, $offset ), ARRAY_A );
		return array_map(
			function ( $row ) {
				$parts = Path::split( (string) $row['url'] );
				$last  = $this->date( $row['last_seen'], true );
				$first = $this->date( $row['first_seen'] ) ?? $last;
				return array(
					'url'        => $parts['path'] . ( '' !== $parts['query'] ? '?' . $parts['query'] : '' ),
					'hits'       => (int) $row['hits'],
					'first_seen' => $first && $last && $first > $last ? $last : $first,
					'last_seen'  => $last,
					'referrer'   => (string) $row['referrer'],
				);
			},
			$rows
		);
	}
}
