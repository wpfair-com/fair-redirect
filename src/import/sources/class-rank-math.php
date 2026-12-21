<?php
/**
 * Import from Rank Math (#19): table `rank_math_redirections` with serialized `sources`, 404 log in
 * `rank_math_404_logs`. See docs/IMPORT-SOURCES.md, section Rank Math SEO.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;
use Wpfair\Redirect\Path;
use Wpfair\Redirect\Redirect_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Rank Math SEO; redirects and the 404 monitor are modules of the free plugin.
 */
class Rank_Math extends Source {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'rank-math';
	}

	/**
	 * Active means the plugin and its module Redirections; with the module off it keeps its data, but
	 * redirects nothing.
	 */
	public function active(): bool {
		return parent::active() && in_array( 'redirections', (array) get_option( 'rank_math_modules', array() ), true );
	}

	/**
	 * Rank Math redirects on `wp`, before wpfair Redirect on `template_redirect`; its module has to go off.
	 */
	public function turn_off(): string {
		return __( 'In Rank Math › Dashboard, turn off the module Redirections. Rank Math redirects before wpfair Redirect while it is on.', 'wpfair-redirect' );
	}

	/**
	 * Rank Math's module list.
	 */
	public function turn_off_url(): string {
		return admin_url( 'admin.php?page=rank-math' );
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'Rank Math';
	}

	/**
	 * Number of redirects; trashed rows are waiting for deletion.
	 */
	public function detect(): int {
		return $this->count_rows( $this->table( 'rank_math_redirections' ), 'status <> %s', array( 'trashed' ) );
	}

	/**
	 * Number of distinct 404 URLs; in advanced mode Rank Math keeps one row per hit.
	 */
	public function detect_404(): int {
		global $wpdb;
		$table = $this->table( 'rank_math_404_logs' );
		if ( ! $this->table_exists( $table ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads another plugin's table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT uri) FROM %i', $table ) );
	}

	/**
	 * Redirects in Rank Math's order (last updated first); one row can hold several sources.
	 *
	 * @param int $offset Rows to skip.
	 * @param int $limit  Rows at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read( int $offset, int $limit ): array {
		global $wpdb;
		$table = $this->table( 'rank_math_redirections' );
		if ( ! $this->table_exists( $table ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads another plugin's table in batches.
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status <> %s ORDER BY updated DESC, id DESC LIMIT %d OFFSET %d', $table, 'trashed', $limit, $offset ), ARRAY_A );
		$items = array();
		foreach ( $rows as $index => $row ) {
			$items[] = $this->map( $row, $offset + $index );
		}
		return $items;
	}

	/**
	 * One row of Rank Math in our form: one redirect per source.
	 *
	 * @param array<string,mixed> $row      Row.
	 * @param int                 $position Position in Rank Math's order.
	 * @return array<string,mixed>
	 */
	public function map( array $row, int $position = 0 ): array {
		$sources = $this->unserialize_plain( $row['sources'] ?? '' );
		$code    = (int) $row['header_code'];
		$label   = is_array( $sources ) ? implode( ', ', array_map( fn( $s ) => $this->text( $s['pattern'] ?? '' ), array_filter( $sources, 'is_array' ) ) ) : '';
		if ( ! is_array( $sources ) || '' === $label ) {
			return $this->skip( (string) ( $row['id'] ?? '' ), __( 'The sources of this redirect could not be read. Create it by hand.', 'wpfair-redirect' ) );
		}
		if ( ! in_array( $code, Redirect_Store::CODES, true ) ) {
			return $this->skip(
				$label,
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'Status code %d is not supported. Create the redirect by hand with another code.', 'wpfair-redirect' ),
					$code
				)
			);
		}
		// Rank Math cuts the query before matching and appends it to the target.
		$base = array(
			'target'       => str_replace( '\\\\', '\\', $this->text( $row['url_to'] ?? '' ) ),
			'status_code'  => $code,
			'enabled'      => 'active' === $row['status'],
			'ignore_slash' => true,
			'query_mode'   => 'pass',
			'position'     => $position,
		);
		$many = array();
		foreach ( $sources as $source ) {
			if ( is_array( $source ) ) {
				$many[] = $this->source( $source, $base );
			}
		}
		return array( 'many' => $many );
	}

	/**
	 * One source of a row. Only exact sources honour "ignore case"; the rest match case-sensitively.
	 *
	 * @param array<string,mixed> $source Source with pattern, comparison and ignore.
	 * @param array<string,mixed> $base   Fields of the row.
	 * @return array<string,mixed>
	 */
	private function source( array $source, array $base ): array {
		// contains, start and end patterns are stored HTML-encoded.
		$pattern = $this->text( $source['pattern'] ?? '' );
		$type    = (string) ( $source['comparison'] ?? 'exact' );
		if ( '' === $pattern ) {
			return $this->skip( $pattern, __( 'This source is empty and never matched.', 'wpfair-redirect' ) );
		}
		switch ( $type ) {
			case 'contains':
			case 'start':
			case 'end':
				return array(
					'source'      => $this->text_rule(
						$pattern,
						array(
							'start' => 'starts',
							'end'   => 'ends',
						)[ $type ] ?? 'contains'
					),
					'match_type'  => 'regex',
					'ignore_case' => false,
				) + $base;
			case 'regex':
				// Rank Math matches against the path without its leading slash; ours has one.
				$regex = (string) preg_replace( '#^\^(?!/)#', '^/', stripslashes( $pattern ) );
				if ( ! $this->regex_ok( $regex, false ) ) {
					return $this->skip( $pattern, __( 'This regular expression does not work in wpfair Redirect. Rewrite it and create the redirect by hand.', 'wpfair-redirect' ) );
				}
				return array(
					'source'      => $regex,
					'match_type'  => 'regex',
					'ignore_case' => false,
				) + $base;
		}
		if ( str_starts_with( $pattern, '#' ) ) {
			return $this->skip( $pattern, __( 'Browsers never send the part after # to the site, so this source never matched.', 'wpfair-redirect' ) );
		}
		return array(
			'source'      => $pattern,
			'ignore_case' => 'case' === ( $source['ignore'] ?? '' ),
		) + $base;
	}

	/**
	 * 404 log, one entry per URL. Rank Math stores local time.
	 *
	 * @param int $offset Entries to skip.
	 * @param int $limit  Entries at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read_404( int $offset, int $limit ): array {
		global $wpdb;
		$table = $this->table( 'rank_math_404_logs' );
		if ( ! $this->table_exists( $table ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads another plugin's table in batches.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT uri, SUM(times_accessed) AS hits, MIN(accessed) AS first_seen, MAX(accessed) AS last_seen, MAX(referer) AS referrer FROM %i GROUP BY uri ORDER BY uri ASC LIMIT %d OFFSET %d', $table, $limit, $offset ), ARRAY_A );
		return array_map(
			function ( $row ) {
				$parts = Path::split( (string) $row['uri'] );
				return array(
					'url'        => $parts['path'] . ( '' !== $parts['query'] ? '?' . $parts['query'] : '' ),
					'hits'       => (int) $row['hits'],
					'first_seen' => $this->date( $row['first_seen'], true ),
					'last_seen'  => $this->date( $row['last_seen'], true ),
					'referrer'   => (string) $row['referrer'],
				);
			},
			$rows
		);
	}
}
