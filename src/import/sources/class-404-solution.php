<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- named after the source ID; a class name cannot start with a digit.
/**
 * Import from 404 Solution (#36): tables `abj404_redirects` and `abj404_redirect_conditions`, 404 log in
 * `abj404_logsv2`. See docs/IMPORT-SOURCES.md, section 404-solution.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;
use Wpfair\Redirect\Path;

defined( 'ABSPATH' ) || exit;

/**
 * 404 Solution by Aaron J.
 */
class Solution_404 extends Source {

	/** Statuses of redirects: manual, automatic, regex. Captured, ignored and "later" rows are 404 URLs. */
	const STATUSES = array( 1, 2, 6 );

	/** Status of a redirect the plugin created by guessing a similar page. */
	const AUTO = 2;

	/** Status of a regex redirect. */
	const REGEX = 6;

	/**
	 * ID.
	 */
	public function id(): string {
		return '404-solution';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return '404 Solution';
	}

	/**
	 * What users should know.
	 */
	public function notes(): string {
		return __( 'Redirects that 404 Solution created by guessing a similar page are imported too, with a note. Check them in the list after the import.', 'wpfair-redirect' );
	}

	/**
	 * Number of redirects, without trash and captured 404 URLs.
	 */
	public function detect(): int {
		return $this->count_rows( $this->table( 'abj404_redirects' ), 'disabled = 0 AND status IN (%d, %d, %d)', self::STATUSES );
	}

	/**
	 * Number of distinct URLs that showed a 404 page.
	 */
	public function detect_404(): int {
		global $wpdb;
		$table = $this->table( 'abj404_logsv2' );
		if ( ! $this->table_exists( $table ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads another plugin's table.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT requested_url) FROM %i WHERE dest_url = '404'", $table ) );
	}

	/**
	 * Redirects with their conditions.
	 *
	 * @param int $offset Rows to skip.
	 * @param int $limit  Rows at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read( int $offset, int $limit ): array {
		$rows       = $this->rows( $this->table( 'abj404_redirects' ), $offset, $limit, 'disabled = 0 AND status IN (%d, %d, %d)', self::STATUSES );
		$conditions = $this->conditions( array_map( 'intval', array_column( $rows, 'id' ) ) );
		$settings   = $this->option_array( 'abj404_settings' );
		$fallback   = (int) ( $settings['default_redirect'] ?? 301 );
		$items      = array();
		foreach ( $rows as $row ) {
			$items[] = $this->map( $row, $conditions[ (int) $row['id'] ] ?? array(), $fallback );
		}
		return $items;
	}

	/**
	 * Conditions of a batch of redirects, keyed by redirect ID, in their order.
	 *
	 * @param int[] $ids Redirect IDs.
	 * @return array<int,array<int,array<string,mixed>>>
	 */
	private function conditions( array $ids ): array {
		global $wpdb;
		$table = $this->table( 'abj404_redirect_conditions' );
		if ( ! $ids || ! $this->table_exists( $table ) ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- reads another plugin's table for one batch; $in holds placeholders only.
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE redirect_id IN ($in) ORDER BY sort_order ASC, id ASC", array_merge( array( $table ), $ids ) ), ARRAY_A );
		$by_id = array();
		foreach ( $rows as $row ) {
			$by_id[ (int) $row['redirect_id'] ][] = $row;
		}
		return $by_id;
	}

	/**
	 * One redirect in our form.
	 *
	 * @param array<string,mixed>            $row        Row.
	 * @param array<int,array<string,mixed>> $conditions Its conditions.
	 * @param int                            $fallback   Status code for rows without one.
	 * @return array<string,mixed>
	 */
	public function map( array $row, array $conditions, int $fallback ): array {
		$source = $this->text( $row['url'] );
		$code   = (int) $row['code'] ? (int) $row['code'] : $fallback;
		$item   = array(
			'source'       => $source,
			'status_code'  => $code,
			'ignore_case'  => true,
			'ignore_slash' => true,
			'starts_at'    => $this->date( $row['start_ts'] ?? null ),
			'ends_at'      => $this->date( $row['end_ts'] ?? null ),
		);
		if ( self::REGEX === (int) $row['status'] ) {
			// 404 Solution wraps the pattern in delimiters without flags and matches it against the path.
			if ( ! $this->regex_ok( $source, false ) ) {
				return $this->skip( $source, __( 'This regular expression does not work in wpfair Redirect. Create the redirect again with the match type Regex or Wildcard.', 'wpfair-redirect' ) );
			}
			$item['match_type']  = 'regex';
			$item['ignore_case'] = false;
		} elseif ( str_contains( $source, '?' ) ) {
			// A source with a query must match it exactly.
			$item['query_mode'] = 'exact';
		}
		if ( self::AUTO === (int) $row['status'] ) {
			$score        = $row['score'] ?? null;
			$item['note'] = null === $score || '' === $score
				? __( 'Created automatically by 404 Solution.', 'wpfair-redirect' )
				: sprintf(
					/* translators: %s: match score from 0 to 100 */
					__( 'Created automatically by 404 Solution (match score %s).', 'wpfair-redirect' ),
					(string) (float) $score
				);
		}

		if ( in_array( $code, array( 410, 451 ), true ) ) {
			return $this->with_conditions( $item, $conditions, $source );
		}
		if ( ! in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
			return $this->skip(
				$source,
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'The status code %d is not supported. Create the redirect with 301, 302, 307, 308, 410 or 451.', 'wpfair-redirect' ),
					$code
				)
			);
		}
		$dest = (string) $row['final_dest'];
		switch ( (int) $row['type'] ) {
			case 1:
				$item['target_type'] = 'post';
				$item['target_id']   = (int) $dest;
				break;
			case 2:
			case 3:
				$item['target_type'] = 'term';
				$item['target_id']   = (int) $dest;
				break;
			case 4:
				$item['target'] = $this->text( $dest );
				break;
			case 5:
				$item['target'] = '/';
				break;
			default:
				return $this->skip( $source, __( 'This rule only shows the 404 page and has no target. The URL appears in the 404 errors tab instead.', 'wpfair-redirect' ) );
		}
		return $this->with_conditions( $item, $conditions, $source );
	}

	/**
	 * Adds the conditions, or skips the redirect when one of them has no equivalent: leaving it out would
	 * redirect visitors the other plugin did not redirect.
	 *
	 * @param array<string,mixed>            $item       Mapped redirect.
	 * @param array<int,array<string,mixed>> $conditions Conditions of 404 Solution.
	 * @param string                         $source     Source for skip reasons.
	 * @return array<string,mixed>
	 */
	private function with_conditions( array $item, array $conditions, string $source ): array {
		$mapped = array();
		foreach ( $conditions as $index => $condition ) {
			if ( $index > 0 && 'OR' === strtoupper( trim( (string) $condition['logic'] ) ) ) {
				return $this->skip( $source, __( 'Conditions combined with OR are not supported; wpfair Redirect checks all conditions together. Create this redirect again with one redirect per condition.', 'wpfair-redirect' ) );
			}
			$operator = (string) $condition['operator'];
			$value    = (string) $condition['value'];
			$one      = null;
			switch ( $condition['condition_type'] ) {
				case 'login_status':
					if ( in_array( $value, array( 'logged_in', 'logged_out' ), true ) ) {
						$one = array(
							'type'  => 'login',
							'value' => 'logged_in' === $value ? 'in' : 'out',
						);
					}
					break;
				case 'user_role':
					$one = array(
						'type'     => 'role',
						'operator' => 'not_equals' === $operator ? 'not' : 'is',
						'value'    => $value,
					);
					break;
				case 'referrer':
				case 'user_agent':
					if ( in_array( $operator, array( 'contains', 'not_contains' ), true ) ) {
						$one = array(
							'type'     => 'referrer' === $condition['condition_type'] ? 'referrer' : 'agent',
							'operator' => $operator,
							'value'    => $value,
						);
					}
					break;
			}
			if ( null === $one ) {
				return $this->skip( $source, __( 'This redirect has a condition wpfair Redirect cannot check (IP range, HTTP header, or an exact or regex match on referrer or user agent). Create it again with the conditions wpfair Redirect offers.', 'wpfair-redirect' ) );
			}
			$mapped[] = $one;
		}
		if ( $mapped ) {
			$item['conditions'] = $mapped;
		}
		return $item;
	}

	/**
	 * 404 log, one entry per URL: the requests that ended on the 404 page.
	 *
	 * @param int $offset Entries to skip.
	 * @param int $limit  Entries at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read_404( int $offset, int $limit ): array {
		global $wpdb;
		$table = $this->table( 'abj404_logsv2' );
		if ( ! $this->table_exists( $table ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads another plugin's table in batches.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT requested_url, COUNT(*) AS hits, MIN(timestamp) AS first_seen, MAX(timestamp) AS last_seen, MAX(referrer) AS referrer FROM %i WHERE dest_url = '404' GROUP BY requested_url ORDER BY requested_url ASC LIMIT %d OFFSET %d", $table, $limit, $offset ), ARRAY_A );
		return array_map(
			function ( $row ) {
				$parts = Path::split( (string) $row['requested_url'] );
				return array(
					'url'        => $parts['path'] . ( '' !== $parts['query'] ? '?' . $parts['query'] : '' ),
					'hits'       => (int) $row['hits'],
					'first_seen' => $this->date( $row['first_seen'] ),
					'last_seen'  => $this->date( $row['last_seen'] ),
					'referrer'   => (string) $row['referrer'],
				);
			},
			$rows
		);
	}
}
