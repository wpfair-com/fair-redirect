<?php
/**
 * Import from All in One SEO Pro (#21): table `aioseo_redirects`, 404 log in `aioseo_redirects_404_logs`.
 * The Pro schema is not public; the columns come from Rank Math's importer, and further columns are read
 * only when they exist. See docs/IMPORT-SOURCES.md, section All in One SEO (AIOSEO).
 *
 * @package Fair\Redirect
 */

namespace Fair\Redirect\Import\Sources;

use Fair\Redirect\Import\Source;
use Fair\Redirect\Path;
use Fair\Redirect\Redirect_Store;

defined( 'ABSPATH' ) || exit;

/**
 * All in One SEO Pro; Lite has no redirects.
 */
class Aioseo extends Source {

	/**
	 * Columns per table, per request.
	 *
	 * @var array<string,string[]>
	 */
	private array $columns = array();

	/**
	 * ID.
	 */
	public function id(): string {
		return 'aioseo';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'All in One SEO Pro';
	}

	/**
	 * The table layout is known from other importers only.
	 */
	public function notes(): string {
		return __( 'All in One SEO Pro does not document how it stores redirects, so check the dry run before you import. Redirects with custom rules are not imported.', 'fair-redirect' );
	}

	/**
	 * Number of redirects.
	 */
	public function detect(): int {
		return $this->count_rows( $this->table( 'aioseo_redirects' ) );
	}

	/**
	 * Redirects.
	 *
	 * @param int $offset Rows to skip.
	 * @param int $limit  Rows at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read( int $offset, int $limit ): array {
		return array_map( array( $this, 'map' ), $this->rows( $this->table( 'aioseo_redirects' ), $offset, $limit ) );
	}

	/**
	 * One row in our form.
	 *
	 * @param array<string,mixed> $row Row.
	 * @return array<string,mixed>
	 */
	public function map( array $row ): array {
		$source = $this->text( $row['source_url'] ?? '' );
		$code   = (int) ( $row['type'] ?? 301 );
		// Rank Math reads source_url_match as the match type; a boolean `regex` column may hold it instead.
		$match = strtolower( (string) ( $row['source_url_match'] ?? '' ) );
		$regex = 'regex' === $match || ! empty( $row['regex'] );
		$rules = json_decode( (string) ( $row['custom_rules'] ?? '' ), true );
		if ( ! empty( $rules ) ) {
			return $this->skip( $source, __( 'Custom rules of All in One SEO have no exact equivalent. Create the redirect by hand with conditions.', 'fair-redirect' ) );
		}
		if ( ! in_array( $code, Redirect_Store::CODES, true ) ) {
			return $this->skip(
				$source,
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'Status code %d is not supported. Create the redirect by hand with another code.', 'fair-redirect' ),
					$code
				)
			);
		}
		$item = array(
			'source'      => $source,
			'target'      => $this->text( $row['target_url'] ?? '' ),
			'status_code' => $code,
			'ignore_case' => ! empty( $row['ignore_case'] ),
			'enabled'     => ! empty( $row['enabled'] ),
		);
		if ( isset( $row['ignore_slash'] ) ) {
			$item['ignore_slash'] = (bool) $row['ignore_slash'];
		}
		$query = array(
			'exact'  => 'exact',
			'ignore' => 'ignore',
			'pass'   => 'pass',
		)[ (string) ( $row['query_param'] ?? '' ) ] ?? null;
		if ( $query ) {
			$item['query_mode'] = $query;
		}
		if ( isset( $row['group'] ) ) {
			$item['group_name'] = (string) $row['group'];
		}

		if ( $regex ) {
			list( $pattern, $case ) = $this->split_regex( $source );
			$pattern                = (string) preg_replace( '#^\^(?!/)#', '^/', $pattern );
			$case                   = $case || $item['ignore_case'];
			if ( ! $this->regex_ok( $pattern, $case ) ) {
				return $this->skip( $source, __( 'This regular expression does not work in Fair Redirect. Rewrite it and create the redirect by hand.', 'fair-redirect' ) );
			}
			return array(
				'source'      => $pattern,
				'match_type'  => 'regex',
				'ignore_case' => $case,
			) + $item;
		}
		$modes = array(
			'contains' => 'contains',
			'start'    => 'starts',
			'starts'   => 'starts',
			'end'      => 'ends',
			'ends'     => 'ends',
		);
		if ( isset( $modes[ $match ] ) ) {
			return array(
				'source'     => $this->text_rule( $source, $modes[ $match ] ),
				'match_type' => 'regex',
			) + $item;
		}
		return $item;
	}

	/**
	 * Number of distinct 404 URLs in the per-hit log.
	 */
	public function detect_404(): int {
		global $wpdb;
		$table = $this->table( 'aioseo_redirects_404_logs' );
		if ( ! $this->log_readable( $table ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads another plugin's table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT url) FROM %i', $table ) );
	}

	/**
	 * 404 log, one entry per URL; AIOSEO stores UTC.
	 *
	 * @param int $offset Entries to skip.
	 * @param int $limit  Entries at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read_404( int $offset, int $limit ): array {
		global $wpdb;
		$table = $this->table( 'aioseo_redirects_404_logs' );
		if ( ! $this->log_readable( $table ) ) {
			return array();
		}
		// The referrer column is not confirmed; without it the URL stands in and is dropped below.
		$referrer = in_array( 'referrer', $this->columns( $table ), true ) ? 'referrer' : 'url';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads another plugin's table in batches.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT url, COUNT(*) AS hits, MIN(created) AS first_seen, MAX(created) AS last_seen, MAX(%i) AS referrer FROM %i GROUP BY url ORDER BY url ASC LIMIT %d OFFSET %d', $referrer, $table, $limit, $offset ), ARRAY_A );
		return array_map(
			function ( $row ) use ( $referrer ) {
				$parts = Path::split( (string) $row['url'] );
				return array(
					'url'        => $parts['path'] . ( '' !== $parts['query'] ? '?' . $parts['query'] : '' ),
					'hits'       => (int) $row['hits'],
					'first_seen' => $this->date( $row['first_seen'] ),
					'last_seen'  => $this->date( $row['last_seen'] ),
					'referrer'   => 'referrer' === $referrer ? (string) $row['referrer'] : '',
				);
			},
			$rows
		);
	}

	/**
	 * Whether the log has the columns this import reads; its layout is not confirmed.
	 *
	 * @param string $table Full table name.
	 */
	private function log_readable( string $table ): bool {
		$columns = $this->columns( $table );
		return in_array( 'url', $columns, true ) && in_array( 'created', $columns, true );
	}

	/**
	 * Column names of a table, empty when it does not exist.
	 *
	 * @param string $table Full table name.
	 * @return string[]
	 */
	private function columns( string $table ): array {
		global $wpdb;
		if ( ! isset( $this->columns[ $table ] ) ) {
			$this->columns[ $table ] = array();
			if ( $this->table_exists( $table ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads another plugin's schema, once per request.
				$this->columns[ $table ] = array_map( 'strtolower', (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) ) );
			}
		}
		return $this->columns[ $table ];
	}
}
