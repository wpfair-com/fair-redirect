<?php
/**
 * Import from 301 Redirects – Redirect Manager by WebFactory (#25): table `{prefix}redirects`, on very
 * old sites the option `eps_redirects`, 404 log in the option `eps_redirects_404_log`. See
 * docs/IMPORT-SOURCES.md, section 301 Redirects – Redirect Manager (`eps-301-redirects`, WebFactory).
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;
use Wpfair\Redirect\Redirect_Store;

defined( 'ABSPATH' ) || exit;

/**
 * 301 Redirects – Redirect Manager by WebFactory.
 */
class Eps_301_Redirects extends Source {

	/** Columns that tell the plugin's table apart from another plugin's table of the same name. */
	const COLUMNS = array( 'url_from', 'url_to', 'status', 'type', 'count' );

	/**
	 * Whether `{prefix}redirects` is the plugin's table, per instance.
	 *
	 * @var bool|null
	 */
	private ?bool $own_table = null;

	/**
	 * ID.
	 */
	public function id(): string {
		return 'eps-301-redirects';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return '301 Redirects – Redirect Manager';
	}

	/**
	 * Drops its table and the 404 log when it is deleted.
	 */
	public function drops_data(): bool {
		return true;
	}

	/**
	 * Number of redirects: rows of the table, or entries of the option on sites that never migrated.
	 */
	public function detect(): int {
		if ( $this->own_table() ) {
			return $this->count_rows( $this->table( 'redirects' ), 'status <> %s', array( '404' ) );
		}
		return count( $this->option_array( 'eps_redirects' ) );
	}

	/**
	 * Number of distinct URLs in the 404 log.
	 */
	public function detect_404(): int {
		return count( $this->log() );
	}

	/**
	 * Redirects in the order of the table.
	 *
	 * @param int $offset Rows to skip.
	 * @param int $limit  Rows at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read( int $offset, int $limit ): array {
		if ( ! $this->own_table() ) {
			$items = array();
			// Before 2.0 the plugin kept `from => to` in an option; its own migration made every pair a 301.
			foreach ( array_slice( $this->option_array( 'eps_redirects' ), $offset, $limit, true ) as $from => $to ) {
				$items[] = $this->map(
					array(
						'url_from' => (string) $from,
						'url_to'   => urldecode( (string) $to ),
						'status'   => '301',
						'type'     => 'url',
					)
				);
			}
			return $items;
		}
		return array_map( array( $this, 'map' ), $this->rows( $this->table( 'redirects' ), $offset, $limit, 'status <> %s', array( '404' ) ) );
	}

	/**
	 * One row in our form.
	 *
	 * @param array<string,mixed> $row Row of the table.
	 * @return array<string,mixed>
	 */
	public function map( array $row ): array {
		// The plugin compares `/` . urldecode( html_entity_decode( url_from ) ), lowercased, without trailing slash.
		$source = '/' . ltrim( urldecode( $this->text( $row['url_from'] ?? '' ) ), '/' );
		$target = $this->text( $row['url_to'] ?? '' );
		$status = (string) ( $row['status'] ?? '301' );
		$item   = array(
			'source'       => $source,
			'ignore_case'  => true,
			'ignore_slash' => true,
			// The rule is compared with the full request URI, query included.
			'query_mode'   => 'exact',
			'status_code'  => in_array( $status, array( '301', '302', '307' ), true ) ? (int) $status : 301,
			// `inactive` is "Off" in the plugin; other strings are not valid codes, so they come in disabled too.
			'enabled'      => in_array( $status, array( '301', '302', '307' ), true ),
		);
		if ( 'url' !== ( $row['type'] ?? 'url' ) || ctype_digit( $target ) ) {
			if ( ! ctype_digit( $target ) ) {
				return $this->skip( $source, __( 'The target post of this redirect could not be read. Create the redirect again with the target URL.', 'wpfair-redirect' ) );
			}
			return array(
				'target_type' => 'post',
				'target_id'   => (int) $target,
			) + $item;
		}
		return array( 'target' => $target ) + $item;
	}

	/**
	 * 404 log, one entry per URL.
	 *
	 * @param int $offset Entries to skip.
	 * @param int $limit  Entries at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read_404( int $offset, int $limit ): array {
		return array_slice( $this->log(), $offset, $limit );
	}

	/**
	 * The 404 log grouped by URL. Entries carry a timestamp in the site's time zone, the URL and the agent.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function log(): array {
		$entries = array();
		foreach ( $this->option_array( 'eps_redirects_404_log' ) as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['url'] ) ) {
				continue;
			}
			$url  = Redirect_Store::clean_source( (string) $entry['url'] );
			$time = isset( $entry['timestamp'] ) ? $this->date( gmdate( 'Y-m-d H:i:s', (int) $entry['timestamp'] ), true ) : null;
			if ( ! isset( $entries[ $url ] ) ) {
				$entries[ $url ] = array(
					'url'        => $url,
					'hits'       => 0,
					'first_seen' => $time,
					'last_seen'  => $time,
					'referrer'   => '',
				);
			}
			++$entries[ $url ]['hits'];
			if ( $time ) {
				$entries[ $url ]['first_seen'] = min( $entries[ $url ]['first_seen'] ?? $time, $time );
				$entries[ $url ]['last_seen']  = max( $entries[ $url ]['last_seen'] ?? $time, $time );
			}
		}
		return array_values( $entries );
	}

	/**
	 * Whether `{prefix}redirects` exists and has the plugin's columns; the name is generic.
	 */
	private function own_table(): bool {
		global $wpdb;
		if ( null === $this->own_table ) {
			$table           = $this->table( 'redirects' );
			$this->own_table = false;
			if ( $this->table_exists( $table ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- reads another plugin's schema, once per request; the values come as one array.
				$found           = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = %s AND column_name IN (%s, %s, %s, %s, %s)', array_merge( array( $table ), self::COLUMNS ) ) );
				$this->own_table = count( self::COLUMNS ) === $found;
			}
		}
		return $this->own_table;
	}
}
