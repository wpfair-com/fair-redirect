<?php
/**
 * Import from URL Shortify (#35): table `kc_us_links`, groups in `kc_us_groups` and
 * `kc_us_links_groups`, settings in the option `kc_us_settings`. See docs/IMPORT-SOURCES.md, section
 * url-shortify.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;

defined( 'ABSPATH' ) || exit;

/**
 * URL Shortify by KaizenCoders.
 */
class Url_Shortify extends Source {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'url-shortify';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'URL Shortify';
	}

	/**
	 * What is not imported.
	 */
	public function notes(): string {
		return __( 'Click logs are not imported; the counters of the imported links start at 0.', 'wpfair-redirect' );
	}

	/**
	 * Number of active links.
	 */
	public function detect(): int {
		return $this->count_rows( $this->table( 'kc_us_links' ), 'status = %d', array( 1 ) );
	}

	/**
	 * Active links with their first group.
	 *
	 * @param int $offset Rows to skip.
	 * @param int $limit  Rows at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read( int $offset, int $limit ): array {
		global $wpdb;
		$links     = $this->table( 'kc_us_links' );
		$groups    = $this->table( 'kc_us_groups' );
		$relations = $this->table( 'kc_us_links_groups' );
		if ( ! $this->table_exists( $links ) ) {
			return array();
		}
		if ( $this->table_exists( $groups ) && $this->table_exists( $relations ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads another plugin's tables in batches.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT l.*, (SELECT g.name FROM %i r INNER JOIN %i g ON g.id = r.group_id WHERE r.link_id = l.id ORDER BY g.id ASC LIMIT 1) AS group_name FROM %i l WHERE l.status = %d ORDER BY l.id ASC LIMIT %d OFFSET %d', $relations, $groups, $links, 1, $limit, $offset ), ARRAY_A );
		} else {
			$rows = $this->rows( $links, $offset, $limit, 'status = %d', array( 1 ) );
		}
		$settings       = $this->unserialize_plain( get_option( 'kc_us_settings', array() ) );
		$case_sensitive = is_array( $settings ) && ! empty( $settings['general_settings_case_sensitive_slug'] );
		return array_map( fn( $row ) => $this->map( $row, $case_sensitive ), $rows );
	}

	/**
	 * One link in our form.
	 *
	 * @param array<string,mixed> $row            Row of `kc_us_links` with `group_name`.
	 * @param bool                $case_sensitive Whether slugs are case-sensitive (a Pro setting).
	 * @return array<string,mixed>
	 */
	public function map( array $row, bool $case_sensitive = false ): array {
		$source = '/' . trim( $this->text( $row['slug'] ?? '' ), '/' );
		if ( '' !== (string) ( $row['password'] ?? '' ) ) {
			return $this->skip( $source, __( 'This link is protected by a password, which wpfair Redirect does not support. Remove the password in URL Shortify and import again, or create the link by hand.', 'wpfair-redirect' ) );
		}
		$type = trim( (string) ( $row['redirect_type'] ?? '' ) );
		return array(
			'source'       => $source,
			'target'       => $this->text( $row['url'] ?? '' ),
			'kind'         => 'short',
			// Types other than 301, 302 and 307 come from Pro; without it, URL Shortify sends them as 302.
			'status_code'  => in_array( $type, array( '301', '302', '307', '308' ), true ) ? (int) $type : 302,
			'nofollow'     => (bool) (int) ( $row['nofollow'] ?? 0 ),
			'ignore_case'  => ! $case_sensitive,
			// URL Shortify trims slashes from the request before it looks up the slug.
			'ignore_slash' => true,
			'query_mode'   => (int) ( $row['params_forwarding'] ?? 0 ) ? 'pass' : 'ignore',
			'group_name'   => $this->text( $row['group_name'] ?? '' ),
			'note'         => trim( $this->text( $row['name'] ?? '' ) . "\n" . $this->text( $row['description'] ?? '' ) ),
			'ends_at'      => $this->date( $row['expires_at'] ?? '', true ),
		);
	}
}
