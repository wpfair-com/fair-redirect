<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- the file is named after the source ID; a class name cannot start with a digit.
/**
 * Import from 404 to 301 (#28): since version 4 the tables `{prefix}404_to_301_redirects` and
 * `{prefix}404_to_301_logs`; version 3 kept 404 errors with an optional redirect each in the table
 * `{prefix}404_to_301`. See docs/IMPORT-SOURCES.md, section 404-to-301.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;
use Wpfair\Redirect\Redirect_Store;

defined( 'ABSPATH' ) || exit;

/**
 * 404 to 301 by Joel James, now part of AIOSEO.
 */
class Redirect_404_To_301 extends Source {

	/**
	 * ID.
	 */
	public function id(): string {
		return '404-to-301';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return '404 to 301';
	}

	/**
	 * Drops its tables and options when it is deleted.
	 */
	public function drops_data(): bool {
		return true;
	}

	/**
	 * Number of redirects. Version 4 copies the redirects of version 3 into its table on update, so the
	 * old table counts only while the new one is missing.
	 */
	public function detect(): int {
		$table = $this->table( '404_to_301_redirects' );
		if ( $this->table_exists( $table ) ) {
			return $this->count_rows( $table );
		}
		return $this->count_rows( $this->table( '404_to_301' ), "redirect IS NOT NULL AND redirect <> ''" );
	}

	/**
	 * Number of 404 log entries: one per URL in version 4, plus the URLs of version 3 not yet moved.
	 */
	public function detect_404(): int {
		return $this->count_rows( $this->table( '404_to_301_logs' ) ) + $this->count_legacy_404();
	}

	/**
	 * Redirects in the order of the table.
	 *
	 * @param int $offset Rows to skip.
	 * @param int $limit  Rows at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read( int $offset, int $limit ): array {
		$table = $this->table( '404_to_301_redirects' );
		if ( $this->table_exists( $table ) ) {
			return array_map( array( $this, 'map' ), $this->rows( $table, $offset, $limit ) );
		}
		return array_map( array( $this, 'map_legacy' ), $this->rows( $this->table( '404_to_301' ), $offset, $limit, "redirect IS NOT NULL AND redirect <> ''" ) );
	}

	/**
	 * One redirect of version 4 in our form.
	 *
	 * @param array<string,mixed> $row Row of `404_to_301_redirects`.
	 * @return array<string,mixed>
	 */
	public function map( array $row ): array {
		$source = (string) $row['source'];
		$code   = (int) $row['redirect_type'];
		// Only "require" compares the query; every other mode matches the path alone.
		$path = 'require' === $row['query_handling'] ? $source : (string) strtok( $source, '?' );
		$item = array(
			'source'       => $path,
			'ignore_case'  => true,
			'ignore_slash' => true,
			// ignore drops the request's query, preserve passes it on, require matches the query of the source.
			'query_mode'   => array(
				'ignore'   => 'ignore',
				'preserve' => 'pass',
				'require'  => 'exact',
			)[ (string) $row['query_handling'] ] ?? 'ignore',
			'status_code'  => $code,
			'enabled'      => (bool) (int) $row['is_active'],
			'note'         => $this->text( $row['notes'] ?? '' ),
		);
		if ( ! in_array( $code, Redirect_Store::CODES, true ) ) {
			return $this->skip( $source, __( 'This status code is not supported. Create the redirect with 301, 302, 303, 307, 308, 410 or 451.', 'wpfair-redirect' ) );
		}

		switch ( (string) $row['match_type'] ) {
			case 'prefix':
				// Every URL that starts with the source; the target stays the same.
				$item['match_type'] = 'wildcard';
				$item['source']     = untrailingslashit( $path ) . '*';
				break;
			case 'regex':
				// A pattern that starts with / or # has delimiters; a bare one was wrapped in # without flags.
				$pattern = $source;
				$case    = false;
				if ( str_starts_with( $source, '/' ) || str_starts_with( $source, '#' ) ) {
					list( $pattern, $case ) = $this->split_regex( $source );
				}
				if ( ! $this->regex_ok( $pattern, $case ) ) {
					return $this->skip( $source, __( 'The regular expression could not be converted. Create the redirect again with a valid pattern.', 'wpfair-redirect' ) );
				}
				$item['match_type']  = 'regex';
				$item['source']      = $pattern;
				$item['ignore_case'] = $case;
				break;
			case 'exact':
				break;
			default:
				return $this->skip( $source, __( 'This match type is unknown and is not imported. Create the redirect by hand.', 'wpfair-redirect' ) );
		}

		if ( in_array( $code, Redirect_Store::NO_TARGET, true ) ) {
			return $item;
		}
		switch ( (string) $row['target_type'] ) {
			case 'link':
				// ${1} is the same capture as $1.
				return array( 'target' => (string) preg_replace( '/\$\{(\d+)\}/', '\$$1', $this->text( $row['target_url'] ) ) ) + $item;
			case 'page':
				return array(
					'target_type' => 'post',
					'target_id'   => (int) $row['target_page_id'],
				) + $item;
		}
		return $this->skip( $source, __( 'This redirect has no target and does not end with 410 or 451, so it never redirected.', 'wpfair-redirect' ) );
	}

	/**
	 * One redirect of version 3: a 404 URL with a redirect, the status code in the serialized `options`.
	 *
	 * @param array<string,mixed> $row Row of `404_to_301`.
	 * @return array<string,mixed>
	 */
	public function map_legacy( array $row ): array {
		$options = $this->unserialize_plain( $row['options'] ?? '' );
		$code    = is_array( $options ) ? (int) ( $options['type'] ?? 301 ) : 301;
		return array(
			'source'       => (string) $row['url'],
			'target'       => $this->text( $row['redirect'] ),
			'status_code'  => in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ? $code : 301,
			'ignore_case'  => true,
			'ignore_slash' => true,
			'query_mode'   => 'ignore',
		);
	}

	/**
	 * 404 log: the URLs of version 4 first, then those of version 3.
	 *
	 * @param int $offset Entries to skip.
	 * @param int $limit  Entries at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read_404( int $offset, int $limit ): array {
		$table   = $this->table( '404_to_301_logs' );
		$current = $this->count_rows( $table );
		$entries = array();
		if ( $offset < $current ) {
			foreach ( $this->rows( $table, $offset, $limit ) as $row ) {
				$entries[] = array(
					'url'        => Redirect_Store::clean_source( (string) $row['url'] ),
					'hits'       => (int) $row['hits'],
					'first_seen' => $this->date( $row['created_at'] ),
					'last_seen'  => $this->date( $row['updated_at'] ),
					'referrer'   => (string) $row['ref'],
				);
			}
		}
		$left = $limit - count( $entries );
		if ( $left > 0 ) {
			$entries = array_merge( $entries, $this->legacy_404( max( 0, $offset - $current ), $left ) );
		}
		return $entries;
	}

	/**
	 * 404 log of version 3, one row per hit, grouped by URL.
	 *
	 * @param int $offset Entries to skip.
	 * @param int $limit  Entries at most.
	 * @return array<int,array<string,mixed>>
	 */
	private function legacy_404( int $offset, int $limit ): array {
		global $wpdb;
		$table = $this->table( '404_to_301' );
		if ( ! $this->table_exists( $table ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads another plugin's table in batches.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT url, COUNT(*) AS hits, MIN(date) AS first_seen, MAX(date) AS last_seen, MAX(ref) AS referrer FROM %i GROUP BY url ORDER BY url ASC LIMIT %d OFFSET %d', $table, $limit, $offset ), ARRAY_A );
		return array_map(
			fn( $row ) => array(
				'url'        => Redirect_Store::clean_source( (string) $row['url'] ),
				'hits'       => (int) $row['hits'],
				'first_seen' => $this->date( $row['first_seen'] ),
				'last_seen'  => $this->date( $row['last_seen'] ),
				// Version 3 wrote "N/A" when there was no referrer.
				'referrer'   => 'n/a' === strtolower( trim( (string) $row['referrer'] ) ) ? '' : (string) $row['referrer'],
			),
			$rows
		);
	}

	/**
	 * Number of distinct URLs in the 404 log of version 3.
	 */
	private function count_legacy_404(): int {
		global $wpdb;
		$table = $this->table( '404_to_301' );
		if ( ! $this->table_exists( $table ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads another plugin's table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT url) FROM %i', $table ) );
	}
}
