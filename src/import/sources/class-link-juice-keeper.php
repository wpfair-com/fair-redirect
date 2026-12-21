<?php
/**
 * Import from Link Juice Keeper (#37): no per-URL redirects, only the 404 log in table `link_juice_keeper`
 * (one row per request, paths escaped with esc_url(), dates in the site's time zone). See
 * docs/IMPORT-SOURCES.md, section link-juice-keeper.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;
use Wpfair\Redirect\Path;

defined( 'ABSPATH' ) || exit;

/**
 * Link Juice Keeper by George Pattichis.
 */
class Link_Juice_Keeper extends Source {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'link-juice-keeper';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'Link Juice Keeper';
	}

	/**
	 * Deletes its table and options when it is deleted.
	 */
	public function drops_data(): bool {
		return true;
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
		$table = $this->table( 'link_juice_keeper' );
		if ( ! $this->table_exists( $table ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads another plugin's table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT url) FROM %i', $table ) );
	}

	/**
	 * 404 log, one entry per URL.
	 *
	 * @param int $offset Entries to skip.
	 * @param int $limit  Entries at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read_404( int $offset, int $limit ): array {
		global $wpdb;
		$table = $this->table( 'link_juice_keeper' );
		if ( ! $this->table_exists( $table ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads another plugin's table in batches.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT url, COUNT(*) AS hits, MIN(date) AS first_seen, MAX(date) AS last_seen, MAX(ref) AS referrer FROM %i GROUP BY url ORDER BY url ASC LIMIT %d OFFSET %d', $table, $limit, $offset ), ARRAY_A );
		return array_map(
			function ( $row ) {
				$parts = Path::split( $this->text( $row['url'] ) );
				return array(
					'url'        => $parts['path'] . ( '' !== $parts['query'] ? '?' . $parts['query'] : '' ),
					'hits'       => (int) $row['hits'],
					'first_seen' => $this->date( $row['first_seen'], true ),
					'last_seen'  => $this->date( $row['last_seen'], true ),
					'referrer'   => $this->text( $row['referrer'] ),
				);
			},
			$rows
		);
	}
}
