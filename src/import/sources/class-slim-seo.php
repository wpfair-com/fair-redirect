<?php
/**
 * Import from Slim SEO (#30): option `ss_redirects` (rows keyed by uniqid, in evaluation order), old
 * permalinks in post meta `_ss_old_permalink`, 404 log in `slim_seo_404`. See docs/IMPORT-SOURCES.md,
 * section slim-seo.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;
use Wpfair\Redirect\Path;
use Wpfair\Redirect\Redirect_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Slim SEO by eLightUp.
 */
class Slim_Seo extends Source {

	const OPTION = 'ss_redirects';
	const OLD    = '_ss_old_permalink';

	/**
	 * ID.
	 */
	public function id(): string {
		return 'slim-seo';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'Slim SEO';
	}

	/**
	 * Number of redirects plus old permalinks of posts.
	 */
	public function detect(): int {
		return count( $this->option_array( self::OPTION ) ) + $this->count_meta( self::OLD );
	}

	/**
	 * Redirects of the option first, then old permalinks.
	 *
	 * @param int $offset Items to skip.
	 * @param int $limit  Items at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read( int $offset, int $limit ): array {
		$rows     = array_values( $this->option_array( self::OPTION ) );
		$settings = $this->option_array( 'slim_seo' );
		$strict   = ! empty( $settings['case_sensitive'] );
		$items    = array();
		foreach ( array_slice( $rows, $offset, $limit ) as $index => $row ) {
			$items[] = $this->map( $row, $strict, $offset + $index );
		}
		$left = $limit - count( $items );
		if ( $left > 0 ) {
			foreach ( $this->meta_rows( self::OLD, max( 0, $offset - count( $rows ) ), $left ) as $old ) {
				$items[] = $this->old_permalink( $old['post_id'], $old['value'] );
			}
		}
		return $items;
	}

	/**
	 * One row of the option in our form. Slim SEO compares the URL without slashes at both ends.
	 *
	 * @param mixed $row      Row.
	 * @param bool  $strict   Whether Slim SEO matches case-sensitively.
	 * @param int   $position Position in Slim SEO's order.
	 * @return array<string,mixed>
	 */
	public function map( $row, bool $strict = false, int $position = 0 ): array {
		if ( ! is_array( $row ) ) {
			return $this->skip( '', __( 'This entry could not be read. Create the redirect by hand.', 'wpfair-redirect' ) );
		}
		$from = $this->text( $row['from'] ?? '' );
		$code = (int) ( $row['type'] ?? 301 );
		if ( ! in_array( $code, Redirect_Store::CODES, true ) ) {
			return $this->skip(
				$from,
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'Status code %d is not supported. Create the redirect by hand with another code.', 'wpfair-redirect' ),
					$code
				)
			);
		}
		// Without "ignore parameters" the query is part of the compared URL.
		$params    = ! empty( $row['ignoreParameters'] );
		$item      = array(
			'source'       => $from,
			'target'       => $this->text( $row['to'] ?? '' ),
			'status_code'  => $code,
			'enabled'      => ! empty( $row['enable'] ),
			'note'         => $this->text( $row['note'] ?? '' ),
			'ignore_case'  => ! $strict,
			'ignore_slash' => true,
			'query_mode'   => $params ? 'ignore' : 'exact',
			'position'     => $position,
		);
		$condition = (string) ( $row['condition'] ?? 'exact-match' );
		$modes     = array(
			'contain'    => 'contains',
			'start-with' => 'starts',
			'end-with'   => 'ends',
		);
		if ( isset( $modes[ $condition ] ) ) {
			return array(
				'source'     => $this->text_rule( $from, $modes[ $condition ] ),
				'match_type' => 'regex',
				'query_mode' => 'ignore',
			) + $item;
		}
		if ( 'regex' === $condition ) {
			// Slim SEO wraps the pattern as /…/i and matches the URL without its leading slash.
			$regex = (string) preg_replace( '#^\^(?!/)#', '^/', $from );
			if ( ! $this->regex_ok( $regex ) ) {
				return $this->skip( $from, __( 'This regular expression does not work in wpfair Redirect. Rewrite it and create the redirect by hand.', 'wpfair-redirect' ) );
			}
			return array(
				'source'      => $regex,
				'match_type'  => 'regex',
				'ignore_case' => true,
				'query_mode'  => 'ignore',
			) + $item;
		}
		return $item;
	}

	/**
	 * An old permalink of a post: Slim SEO sends it to the post's current URL when the old one is a 404.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $url     Old permalink.
	 * @return array<string,mixed>
	 */
	private function old_permalink( int $post_id, string $url ): array {
		$parts = Path::split( $this->text( $url ) );
		return array(
			'source'       => $parts['path'] . ( '' !== $parts['query'] ? '?' . $parts['query'] : '' ),
			'target_type'  => 'post',
			'target_id'    => $post_id,
			'status_code'  => 301,
			'ignore_slash' => true,
			'query_mode'   => 'ignore',
			'conditions'   => array(
				array(
					'type'  => 'not_found',
					'value' => 'yes',
				),
			),
		);
	}

	/**
	 * Number of 404 URLs.
	 */
	public function detect_404(): int {
		global $wpdb;
		$table = $this->table( 'slim_seo_404' );
		if ( ! $this->table_exists( $table ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads another plugin's table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT url) FROM %i', $table ) );
	}

	/**
	 * 404 log, one entry per URL. Slim SEO keeps no referrer; its dates are in the site's time zone.
	 *
	 * @param int $offset Entries to skip.
	 * @param int $limit  Entries at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read_404( int $offset, int $limit ): array {
		global $wpdb;
		$table = $this->table( 'slim_seo_404' );
		if ( ! $this->table_exists( $table ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads another plugin's table in batches.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT url, SUM(hit) AS hits, MIN(created_at) AS first_seen, MAX(updated_at) AS last_seen FROM %i GROUP BY url ORDER BY url ASC LIMIT %d OFFSET %d', $table, $limit, $offset ), ARRAY_A );
		return array_map(
			function ( $row ) {
				$parts = Path::split( (string) $row['url'] );
				return array(
					'url'        => $parts['path'] . ( '' !== $parts['query'] ? '?' . $parts['query'] : '' ),
					'hits'       => (int) $row['hits'],
					'first_seen' => $this->date( $row['first_seen'], true ),
					'last_seen'  => $this->date( $row['last_seen'], true ),
					'referrer'   => '',
				);
			},
			$rows
		);
	}
}
