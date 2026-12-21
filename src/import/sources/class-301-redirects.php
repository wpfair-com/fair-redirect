<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- the file is named after the source ID; a class name cannot start with a digit.
/**
 * Import from 301 Redirects & 404 Error Log by WebFactory (#25): table `{prefix}ts_redirects` (older
 * installs: `ts_redirects` without prefix), 404 log in the option `301_redirects_404_log`. See
 * docs/IMPORT-SOURCES.md, section 301-redirects (WebFactory).
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;
use Wpfair\Redirect\Redirect_Store;

defined( 'ABSPATH' ) || exit;

/**
 * 301 Redirects & 404 Error Log by WebFactory.
 */
class Redirects_301 extends Source {

	/**
	 * ID.
	 */
	public function id(): string {
		return '301-redirects';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return '301 Redirects & 404 Error Log';
	}

	/**
	 * Drops its table and the 404 log when it is deleted.
	 */
	public function drops_data(): bool {
		return true;
	}

	/**
	 * Number of redirects.
	 */
	public function detect(): int {
		$table = $this->redirects_table();
		return '' === $table ? 0 : $this->count_rows( $table );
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
		$table = $this->redirects_table();
		return '' === $table ? array() : array_map( array( $this, 'map' ), $this->rows( $table, $offset, $limit ) );
	}

	/**
	 * One row in our form. The plugin compares the full request URL with the old link as typed: case,
	 * trailing slash and query must be the same, and the code is always 301.
	 *
	 * @param array<string,mixed> $row Row of the table.
	 * @return array<string,mixed>
	 */
	public function map( array $row ): array {
		return array(
			'source'       => $this->text( $row['old_link'] ?? '' ),
			'target'       => $this->text( $row['new_link'] ?? '' ),
			'status_code'  => 301,
			'ignore_case'  => false,
			'ignore_slash' => false,
			'query_mode'   => 'exact',
			'note'         => $this->text( $row['title'] ?? '' ),
			'group_name'   => $this->text( $row['section'] ?? '' ),
		);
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
		foreach ( $this->option_array( '301_redirects_404_log' ) as $entry ) {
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
	 * The plugin's table: with the site's prefix, or without one on installs the plugin has not
	 * migrated yet. '' when neither exists.
	 */
	private function redirects_table(): string {
		foreach ( array( $this->table( 'ts_redirects' ), 'ts_redirects' ) as $table ) {
			if ( $this->table_exists( $table ) ) {
				return $table;
			}
		}
		return '';
	}
}
