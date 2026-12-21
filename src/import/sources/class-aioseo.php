<?php
/**
 * Import from All in One SEO Pro (#21): table `aioseo_redirects`, 404 log in `aioseo_redirects_404_logs`.
 * The redirect row is checked against the admin code of All in One SEO Pro 4.4.5.1, which reads and edits it;
 * the code that stores it and the 404 log is a separate addon. See docs/IMPORT-SOURCES.md, section
 * All in One SEO (AIOSEO).
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;
use Wpfair\Redirect\Path;
use Wpfair\Redirect\Redirect_Store;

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
	 * What the import leaves out.
	 */
	public function notes(): string {
		return __( 'Redirects with custom rules are imported only when the rule is the login status or one user role. The 404 log is read only when its layout is the one wpfair Redirect knows.', 'wpfair-redirect' );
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
	 * One row in our form. Columns: `source_url` (path with leading slash, or a regex without delimiters
	 * matched against it), `target_url`, `type` (status code, 0 = pass through), `query_param`, `group`,
	 * `regex`, `ignore_slash`, `ignore_case`, `enabled`, `custom_rules` (JSON).
	 *
	 * @param array<string,mixed> $row Row.
	 * @return array<string,mixed>
	 */
	public function map( array $row ): array {
		$source = $this->text( $row['source_url'] ?? '' );
		$code   = (int) ( $row['type'] ?? 301 );
		if ( 0 === $code ) {
			return $this->skip( $source, __( 'Pass through shows the target without a redirect. wpfair Redirect only redirects, so this one is not imported.', 'wpfair-redirect' ) );
		}
		if ( ! in_array( $code, Redirect_Store::CODES, true ) ) {
			return $this->skip(
				$source,
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'Status code %d is not supported. Create the redirect by hand with another code.', 'wpfair-redirect' ),
					$code
				)
			);
		}
		$query = array(
			'exact'  => 'exact',
			'ignore' => 'ignore',
			'pass'   => 'pass',
		)[ (string) ( $row['query_param'] ?? 'ignore' ) ] ?? null;
		if ( ! $query ) {
			return $this->skip( $source, __( 'This redirect treats UTM parameters apart from all others. wpfair Redirect treats all parameters alike; create the redirect by hand with the setting that fits.', 'wpfair-redirect' ) );
		}
		$conditions = $this->conditions( (string) ( $row['custom_rules'] ?? '' ) );
		if ( is_string( $conditions ) ) {
			return $this->skip( $source, $conditions );
		}
		$item = array(
			'source'       => $source,
			'target'       => $this->text( $row['target_url'] ?? '' ),
			'status_code'  => $code,
			'ignore_case'  => ! empty( $row['ignore_case'] ),
			'ignore_slash' => ! empty( $row['ignore_slash'] ),
			'query_mode'   => $query,
			'enabled'      => ! empty( $row['enabled'] ),
		);
		if ( $conditions ) {
			$item['conditions'] = $conditions;
		}
		$group = array(
			'modified' => __( 'Modified posts', 'wpfair-redirect' ),
			'404'      => __( '404 errors', 'wpfair-redirect' ),
		)[ (string) ( $row['group'] ?? '' ) ] ?? '';
		if ( '' !== $group ) {
			$item['group_name'] = $group;
		}
		if ( empty( $row['regex'] ) ) {
			return $item;
		}
		list( $pattern, $case ) = $this->split_regex( $source );
		$pattern                = (string) preg_replace( '#^\^(?!/)#', '^/', $pattern );
		$case                   = $case || $item['ignore_case'];
		if ( ! $this->regex_ok( $pattern, $case ) ) {
			return $this->skip( $source, __( 'This regular expression does not work in wpfair Redirect. Rewrite it and create the redirect by hand.', 'wpfair-redirect' ) );
		}
		return array(
			'source'      => $pattern,
			'match_type'  => 'regex',
			'ignore_case' => $case,
		) + $item;
	}

	/**
	 * Custom rules as conditions: empty for none, the reason to skip when one has no exact equivalent. Only
	 * a single rule is mapped, since how All in One SEO combines several is not in the code we checked.
	 *
	 * @param string $json Stored rules.
	 * @return array<int,array<string,string>>|string
	 */
	private function conditions( string $json ): array|string {
		$none  = __( 'This custom rule has no exact equivalent. Create the redirect by hand with conditions.', 'wpfair-redirect' );
		$rules = json_decode( $json, true );
		if ( ! is_array( $rules ) || ! array_is_list( $rules ) ) {
			return '' === trim( $json ) ? array() : $none;
		}
		// Anything but the documented form skips the redirect: dropping a rule would make it apply more widely.
		$kept = array();
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) ) {
				return $none;
			}
			// The editor keeps an empty row when the last rule is removed.
			if ( empty( $rule['type'] ) && empty( $rule['value'] ) && empty( $rule['key'] ) ) {
				continue;
			}
			if ( empty( $rule['type'] ) ) {
				return $none;
			}
			$kept[] = $rule;
		}
		$rules = $kept;
		if ( ! $rules ) {
			return array();
		}
		if ( count( $rules ) > 1 ) {
			return $none;
		}
		$rule  = $rules[0];
		$value = $rule['value'] ?? '';
		if ( 'login' === $rule['type'] && in_array( $value, array( 'loggedin', 'loggedout' ), true ) ) {
			return array(
				array(
					'type'  => 'login',
					'value' => 'loggedin' === $value ? 'in' : 'out',
				),
			);
		}
		// Several roles mean any of them; a condition holds one.
		$roles = (array) $value;
		if ( 'role' === $rule['type'] && 1 === count( $roles ) && is_string( $roles[0] ) && '' !== $roles[0] ) {
			// The condition would fall back to another role when this one is gone.
			if ( ! wp_roles()->is_role( $roles[0] ) ) {
				return sprintf(
					/* translators: %s: user role */
					__( 'The user role %s of this rule does not exist on this site. Create the redirect by hand with a role that exists.', 'wpfair-redirect' ),
					$roles[0]
				);
			}
			return array(
				array(
					'type'  => 'role',
					'value' => $roles[0],
				),
			);
		}
		return $none;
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
