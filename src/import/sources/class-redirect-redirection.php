<?php
/**
 * Import from Redirection by Socialdude, slug redirect-redirection (#29): tables `irrp_redirections` and
 * `irrp_redirectionmeta`, 404 log in `irrp_redirection_logs`. See docs/IMPORT-SOURCES.md, section
 * redirect-redirection.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;
use Wpfair\Redirect\Redirect_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Redirection by Socialdude (not the plugin Redirection by John Godley).
 */
class Redirect_Redirection extends Source {

	/** Log rows of a 404 error that was not redirected. */
	const LOG_404 = 'is_404_no_redirect';

	/**
	 * ID.
	 */
	public function id(): string {
		return 'redirect-redirection';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'Redirection (Socialdude)';
	}

	/**
	 * Drops its tables when it is deleted.
	 */
	public function drops_data(): bool {
		return true;
	}

	/**
	 * Number of redirects and rules.
	 */
	public function detect(): int {
		return $this->count_rows( $this->table( 'irrp_redirections' ) );
	}

	/**
	 * Number of distinct URLs that ended in a 404 error.
	 */
	public function detect_404(): int {
		global $wpdb;
		$table = $this->table( 'irrp_redirection_logs' );
		if ( ! $this->table_exists( $table ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads another plugin's table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT request_url) FROM %i WHERE log_code = %s', $table, self::LOG_404 ) );
	}

	/**
	 * Redirects with their settings from the meta table.
	 *
	 * @param int $offset Rows to skip.
	 * @param int $limit  Rows at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read( int $offset, int $limit ): array {
		$rows  = $this->rows( $this->table( 'irrp_redirections' ), $offset, $limit );
		$meta  = $this->meta( array_map( 'intval', array_column( $rows, 'id' ) ) );
		$items = array();
		foreach ( $rows as $row ) {
			$items[] = $this->map( $row, $meta[ (int) $row['id'] ] ?? array() );
		}
		return $items;
	}

	/**
	 * One redirect in our form.
	 *
	 * @param array<string,mixed> $row  Row of `irrp_redirections`.
	 * @param array<string,mixed> $meta Its settings, serialized values already read.
	 * @return array<string,mixed>
	 */
	public function map( array $row, array $meta ): array {
		$from = $this->text( $row['from'] ?? '' );
		if ( 'redirection' !== ( $row['type'] ?? 'redirection' ) ) {
			return $this->skip( $from, __( 'Rules (contains, starts with, regular expression, permalink structure, all 404 errors) have no equivalent and are not imported. Create them again as wildcard or regex redirects.', 'wpfair-redirect' ) );
		}
		// `match` is the path of `from`, which is a full URL; the query of `from` counts when parameters are compared.
		$query  = (string) wp_parse_url( $from, PHP_URL_QUERY );
		$source = $this->text( $row['match'] ?? '' ) . ( '' !== $query ? '?' . $query : '' );
		$code   = empty( $meta['redirect_code'] ) ? 301 : (int) $meta['redirect_code'];
		if ( ! in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
			return $this->skip( $source, __( 'Status code 304 is not a redirect and is not imported. Create the redirect with another code.', 'wpfair-redirect' ) );
		}
		$query_mode = 'exact';
		if ( ! empty( $meta['ignore_parameters'] ) ) {
			$query_mode = empty( $meta['pass_on_parameters'] ) ? 'ignore' : 'pass';
		}
		$conditions = $this->conditions( $meta );
		if ( null === $conditions ) {
			return $this->skip( $source, __( 'The conditions of this redirect (IP, server, cookie, an exact referrer or agent, several roles or languages, or "when these are not the case") have no equivalent. Create the redirect by hand with the conditions that fit.', 'wpfair-redirect' ) );
		}
		return array(
			'source'       => $source,
			'target'       => $this->text( $row['to'] ?? '' ),
			'status_code'  => $code,
			'ignore_case'  => ! empty( $meta['ignore_case'] ),
			// The plugin compares both sides without trailing slash, whatever the setting says.
			'ignore_slash' => true,
			'query_mode'   => $query_mode,
			'enabled'      => 1 === (int) ( $row['status'] ?? 1 ),
			'conditions'   => $conditions,
		);
	}

	/**
	 * Conditions from the rule groups. All enabled groups must pass ("are the case"); a group without an
	 * equivalent makes the whole redirect null.
	 *
	 * @param array<string,mixed> $meta Settings of the redirect.
	 * @return array<int,array<string,string>>|null
	 */
	private function conditions( array $meta ): ?array {
		if ( empty( $meta['inclusion_exclusion_rules'] ) ) {
			return array();
		}
		$group = static fn( int $n ): array => is_array( $meta[ 'rules_group' . $n ] ?? null ) && ! empty( $meta[ 'rules_group' . $n ]['enabled'] ) ? $meta[ 'rules_group' . $n ] : array();
		$on    = array_filter( array_map( $group, range( 1, 8 ) ) );
		if ( ! $on ) {
			return array();
		}
		if ( 'are_case' !== ( $meta['redirect_options'] ?? '' ) || array_diff( array_keys( $on ), array( 0, 1, 7 ) ) ) {
			return null;
		}
		$conditions = array();
		if ( isset( $on[0] ) ) {
			$login = (string) ( $on[0]['login_info'] ?? '' );
			if ( ! in_array( $login, array( 'logged_in', 'not_logged_in' ), true ) ) {
				return null;
			}
			$conditions[] = array(
				'type'  => 'login',
				'value' => 'logged_in' === $login ? 'in' : 'out',
			);
		}
		if ( isset( $on[1] ) ) {
			$role = stripslashes( (string) ( $on[1]['role_name'] ?? '' ) );
			$list = json_decode( $role, true );
			if ( is_array( $list ) ) {
				if ( 1 !== count( $list ) ) {
					return null;
				}
				$role = (string) reset( $list );
			}
			$operator = array(
				'has'           => 'is',
				'does_not_have' => 'not',
			)[ $on[1]['role'] ?? '' ] ?? '';
			if ( '' === $operator || '' === $role ) {
				return null;
			}
			$conditions[] = array(
				'type'     => 'role',
				'operator' => $operator,
				'value'    => $role,
			);
		}
		if ( isset( $on[7] ) ) {
			$languages = array_filter( array_map( 'trim', explode( ',', (string) ( $on[7]['language_value'] ?? '' ) ) ) );
			$operator  = array(
				'matches'        => 'is',
				'does_not_match' => 'not',
			)[ $on[7]['language'] ?? '' ] ?? '';
			if ( 1 !== count( $languages ) || '' === $operator ) {
				return null;
			}
			$conditions[] = array(
				'type'     => 'language',
				'operator' => $operator,
				'value'    => strtolower( (string) reset( $languages ) ),
			);
		}
		return $conditions;
	}

	/**
	 * Settings of several redirects, keyed by redirect ID and meta key.
	 *
	 * @param int[] $ids Redirect IDs.
	 * @return array<int,array<string,mixed>>
	 */
	private function meta( array $ids ): array {
		global $wpdb;
		$table = $this->table( 'irrp_redirectionmeta' );
		if ( ! $ids || ! $this->table_exists( $table ) ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- reads another plugin's table for one batch; $in holds placeholders only.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT redirect_id, meta_key, meta_value FROM %i WHERE redirect_id IN ($in) ORDER BY meta_id ASC", array_merge( array( $table ), $ids ) ), ARRAY_A );
		$meta = array();
		foreach ( $rows as $row ) {
			$meta[ (int) $row['redirect_id'] ][ (string) $row['meta_key'] ] = $this->unserialize_plain( $row['meta_value'] );
		}
		return $meta;
	}

	/**
	 * 404 log, one entry per URL. `request_date` is the first hit in the site's time zone; a repeated hit
	 * sets `request_timestamp` to the Unix time and adds to `count`.
	 *
	 * @param int $offset Entries to skip.
	 * @param int $limit  Entries at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read_404( int $offset, int $limit ): array {
		global $wpdb;
		$table = $this->table( 'irrp_redirection_logs' );
		if ( ! $this->table_exists( $table ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads another plugin's table in batches.
		$rows    = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT request_url, SUM(COALESCE(%i, 1)) AS hits, MIN(request_date) AS first_seen, MAX(request_timestamp) AS last_time FROM %i WHERE log_code = %s GROUP BY request_url ORDER BY request_url ASC LIMIT %d OFFSET %d', 'count', $table, self::LOG_404, $limit, $offset ), ARRAY_A );
		$entries = array();
		foreach ( $rows as $row ) {
			$first = $this->date( $row['first_seen'], true );
			$last  = (int) $row['hits'] > 1 ? $this->date( (int) $row['last_time'] ) : $first;
			if ( $first && $last && $last < $first ) {
				$last = $first;
			}
			$entries[] = array(
				'url'        => Redirect_Store::clean_source( (string) $row['request_url'] ),
				'hits'       => (int) $row['hits'],
				'first_seen' => $first,
				'last_seen'  => $last,
				'referrer'   => '',
			);
		}
		return $entries;
	}
}
