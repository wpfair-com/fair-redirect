<?php
/**
 * Import from Redirection (#18): tables `redirection_items` and `redirection_groups`, 404 log in
 * `redirection_404`. See docs/IMPORT-SOURCES.md, section Redirection.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;

defined( 'ABSPATH' ) || exit;

/**
 * Redirection by John Godley.
 */
class Redirection extends Source {

	/**
	 * Plugin-wide flag defaults; Redirection does not store flags equal to them per redirect.
	 *
	 * @var array<string,mixed>|null
	 */
	private ?array $defaults = null;

	/**
	 * ID.
	 */
	public function id(): string {
		return 'redirection';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'Redirection';
	}

	/**
	 * Deletes its tables when it is deleted.
	 */
	public function drops_data(): bool {
		return true;
	}

	/**
	 * Number of redirects.
	 */
	public function detect(): int {
		return $this->count_rows( $this->table( 'redirection_items' ) );
	}

	/**
	 * Number of distinct 404 URLs.
	 */
	public function detect_404(): int {
		global $wpdb;
		$table = $this->table( 'redirection_404' );
		if ( ! $this->table_exists( $table ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads another plugin's table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT url) FROM %i', $table ) );
	}

	/**
	 * Redirects with their group.
	 *
	 * @param int $offset Rows to skip.
	 * @param int $limit  Rows at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read( int $offset, int $limit ): array {
		global $wpdb;
		$items  = $this->table( 'redirection_items' );
		$groups = $this->table( 'redirection_groups' );
		if ( ! $this->table_exists( $items ) ) {
			return array();
		}
		if ( $this->table_exists( $groups ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads another plugin's tables in batches.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT i.*, g.name AS group_name, g.status AS group_status, g.module_id FROM %i i LEFT JOIN %i g ON g.id = i.group_id ORDER BY i.id ASC LIMIT %d OFFSET %d', $items, $groups, $limit, $offset ), ARRAY_A );
		} else {
			$rows = $this->rows( $items, $offset, $limit );
		}
		return array_map( array( $this, 'map' ), $rows );
	}

	/**
	 * Flag defaults from `redirection_options`.
	 *
	 * @return array<string,mixed>
	 */
	private function defaults(): array {
		if ( null === $this->defaults ) {
			$options        = $this->option_array( 'redirection_options' );
			$this->defaults = array(
				'flag_case'     => (bool) ( $options['flag_case'] ?? false ),
				'flag_trailing' => (bool) ( $options['flag_trailing'] ?? false ),
				'flag_query'    => (string) ( $options['flag_query'] ?? 'exact' ),
				'flag_regex'    => (bool) ( $options['flag_regex'] ?? false ),
			);
		}
		return $this->defaults;
	}

	/**
	 * One row of Redirection in our form.
	 *
	 * @param array<string,mixed> $row Row with group columns.
	 * @return array<string,mixed>
	 */
	public function map( array $row ): array {
		$source = rawurldecode( $this->text( $row['url'] ) );
		$data   = json_decode( (string) ( $row['match_data'] ?? '' ), true );
		$flags  = array_merge( $this->defaults(), is_array( $data['source'] ?? null ) ? $data['source'] : array() );
		$regex  = (bool) (int) $row['regex'] || ! empty( $flags['flag_regex'] );
		$query  = array(
			'exact'      => 'exact',
			'exactorder' => 'exact',
			'ignore'     => 'ignore',
			'pass'       => 'pass',
		)[ $flags['flag_query'] ] ?? 'exact';

		$base = array(
			'source'       => $source,
			'match_type'   => $regex ? 'regex' : 'exact',
			'ignore_case'  => (bool) $flags['flag_case'],
			'ignore_slash' => (bool) $flags['flag_trailing'],
			'query_mode'   => $query,
			'enabled'      => 'enabled' === $row['status'] && 'disabled' !== ( $row['group_status'] ?? 'enabled' ) && in_array( (int) ( $row['module_id'] ?? 1 ), array( 0, 1 ), true ),
			'group_name'   => (string) ( $row['group_name'] ?? '' ),
			'note'         => $this->text( $row['title'] ?? '' ),
			'position'     => (int) $row['position'],
		);

		$code = (int) $row['action_code'];
		switch ( $row['action_type'] ) {
			case 'url':
				if ( ! in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
					return $this->skip( $source, __( 'Status code 304 is not supported. Create the redirect with another code.', 'wpfair-redirect' ) );
				}
				break;
			case 'error':
				if ( ! in_array( $code, array( 410, 451 ), true ) ) {
					return $this->skip( $source, __( 'Only the errors 410 and 451 can be imported; the page shows its normal 404 error without a redirect.', 'wpfair-redirect' ) );
				}
				return array( 'status_code' => $code ) + $base;
			default:
				return $this->skip( $source, __( 'The actions "pass-through", "random post" and "do nothing" have no equivalent and are not imported.', 'wpfair-redirect' ) );
		}

		$base['status_code'] = $code;
		if ( 'url' === $row['match_type'] ) {
			$target = $this->unserialize_plain( $row['action_data'] );
			$target = is_array( $target ) ? (string) ( $target['url'] ?? '' ) : (string) $target;
			return array( 'target' => $this->text( $target ) ) + $base;
		}
		return $this->conditional( $row, $base, $source );
	}

	/**
	 * Redirects with a condition: one redirect for the target when the condition matches, and one without
	 * condition for the target when it does not.
	 *
	 * @param array<string,mixed> $row    Row.
	 * @param array<string,mixed> $base   Mapped fields.
	 * @param string              $source Source for skip reasons.
	 * @return array<string,mixed>
	 */
	private function conditional( array $row, array $base, string $source ): array {
		$data = $this->unserialize_plain( $row['action_data'] );
		if ( ! is_array( $data ) ) {
			return $this->skip( $source, __( 'The condition data of this redirect could not be read.', 'wpfair-redirect' ) );
		}
		$pair    = static function ( array $condition, string $from, string $notfrom ) use ( $base ): array {
			$many = array();
			if ( '' !== $from ) {
				$many[] = array(
					'target'     => $from,
					'conditions' => array( $condition ),
				) + $base;
			}
			if ( '' !== $notfrom ) {
				$many[] = array( 'target' => $notfrom ) + $base;
			}
			return array( 'many' => $many );
		};
		$from    = $this->text( $data['url_from'] ?? '' );
		$notfrom = $this->text( $data['url_notfrom'] ?? '' );
		switch ( $row['match_type'] ) {
			case 'login':
				return $pair(
					array(
						'type'  => 'login',
						'value' => 'in',
					),
					$this->text( $data['logged_in'] ?? '' ),
					$this->text( $data['logged_out'] ?? '' )
				);
			case 'role':
				// A missing role would make the condition, and with it the redirect, invalid.
				if ( ! wp_roles()->is_role( (string) ( $data['role'] ?? '' ) ) ) {
					return $this->skip(
						$source,
						sprintf(
							/* translators: %s: user role */
							__( 'The user role %s of this rule does not exist on this site. Create the redirect by hand with a role that exists.', 'wpfair-redirect' ),
							(string) ( $data['role'] ?? '' )
						)
					);
				}
				return $pair(
					array(
						'type'  => 'role',
						'value' => (string) ( $data['role'] ?? '' ),
					),
					$from,
					$notfrom
				);
			case 'language':
				return $pair(
					array(
						'type'  => 'language',
						'value' => (string) ( $data['language'] ?? '' ),
					),
					$from,
					$notfrom
				);
			case 'referrer':
			case 'agent':
				if ( ! empty( $data['regex'] ) ) {
					break;
				}
				return $pair(
					array(
						'type'     => $row['match_type'],
						'operator' => 'contains',
						'value'    => (string) ( $data[ $row['match_type'] ] ?? '' ),
					),
					$from,
					$notfrom
				);
			case 'cookie':
				if ( ! empty( $data['regex'] ) || '' !== (string) ( $data['value'] ?? '' ) ) {
					break;
				}
				return $pair(
					array(
						'type'     => 'cookie',
						'operator' => 'exists',
						'value'    => (string) ( $data['name'] ?? '' ),
					),
					$from,
					$notfrom
				);
			case 'page':
				return array(
					'target'     => $this->text( $data['url'] ?? '' ),
					'conditions' => array(
						array(
							'type'  => 'not_found',
							'value' => 'yes',
						),
					),
				) + $base;
		}
		return $this->skip( $source, __( 'This condition (header, server, IP, custom filter, or a regular expression in a condition) has no equivalent and is not imported.', 'wpfair-redirect' ) );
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
		$table = $this->table( 'redirection_404' );
		if ( ! $this->table_exists( $table ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads another plugin's table in batches.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT url, COUNT(*) AS hits, MIN(created) AS first_seen, MAX(created) AS last_seen, MAX(referrer) AS referrer FROM %i GROUP BY url ORDER BY url ASC LIMIT %d OFFSET %d', $table, $limit, $offset ), ARRAY_A );
		return array_map(
			fn( $row ) => array(
				'url'        => (string) $row['url'],
				'hits'       => (int) $row['hits'],
				'first_seen' => $this->date( $row['first_seen'] ),
				'last_seen'  => $this->date( $row['last_seen'] ),
				'referrer'   => (string) $row['referrer'],
			),
			$rows
		);
	}
}
