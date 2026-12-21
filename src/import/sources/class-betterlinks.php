<?php
/**
 * Import from BetterLinks (#32): table `betterlinks`, categories in `betterlinks_terms` and
 * `betterlinks_terms_relationships`, settings in the JSON option `betterlinks_links`. See
 * docs/IMPORT-SOURCES.md, section betterlinks.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;

defined( 'ABSPATH' ) || exit;

/**
 * BetterLinks by WPDeveloper.
 */
class Betterlinks extends Source {

	/**
	 * Settings from `betterlinks_links`.
	 *
	 * @var array<string,mixed>|null
	 */
	private ?array $settings = null;

	/**
	 * ID.
	 */
	public function id(): string {
		return 'betterlinks';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'BetterLinks';
	}

	/**
	 * What is not imported.
	 */
	public function notes(): string {
		return __( 'Click logs are not imported; the counters of the imported links start at 0.', 'wpfair-redirect' );
	}

	/**
	 * Number of published links.
	 */
	public function detect(): int {
		return $this->count_rows( $this->table( 'betterlinks' ), 'link_status = %s', array( 'publish' ) );
	}

	/**
	 * Published links with their first category.
	 *
	 * @param int $offset Rows to skip.
	 * @param int $limit  Rows at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read( int $offset, int $limit ): array {
		global $wpdb;
		$links     = $this->table( 'betterlinks' );
		$terms     = $this->table( 'betterlinks_terms' );
		$relations = $this->table( 'betterlinks_terms_relationships' );
		if ( ! $this->table_exists( $links ) ) {
			return array();
		}
		if ( $this->table_exists( $terms ) && $this->table_exists( $relations ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads another plugin's tables in batches.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT l.*, (SELECT t.term_name FROM %i r INNER JOIN %i t ON t.ID = r.term_id WHERE r.link_id = l.ID AND t.term_type = 'category' ORDER BY t.ID ASC LIMIT 1) AS group_name FROM %i l WHERE l.link_status = %s ORDER BY l.ID ASC LIMIT %d OFFSET %d", $relations, $terms, $links, 'publish', $limit, $offset ), ARRAY_A );
		} else {
			$rows = $this->rows( $links, $offset, $limit, 'link_status = %s', array( 'publish' ), 'ID' );
		}
		return array_map( array( $this, 'map' ), $rows );
	}

	/**
	 * Settings of BetterLinks: wildcards on or off, case-sensitive slugs.
	 *
	 * @return array<string,mixed>
	 */
	private function settings(): array {
		if ( null === $this->settings ) {
			$value          = get_option( 'betterlinks_links', '' );
			$value          = is_string( $value ) ? json_decode( $value, true ) : $value;
			$this->settings = is_array( $value ) ? $value : array();
		}
		return $this->settings;
	}

	/**
	 * One link in our form.
	 *
	 * @param array<string,mixed> $row Row of `betterlinks` with `group_name`.
	 * @return array<string,mixed>
	 */
	public function map( array $row ): array {
		$settings = $this->settings();
		$short    = trim( $this->text( $row['short_url'] ?? '' ), '/' );
		$source   = '/' . $short;
		$item     = array(
			'source'       => $source,
			'target'       => $this->text( $row['target_url'] ?? '' ),
			'kind'         => 'short',
			'status_code'  => $this->code( (string) ( $row['redirect_type'] ?? '' ) ),
			'nofollow'     => filter_var( $row['nofollow'] ?? false, FILTER_VALIDATE_BOOLEAN ),
			'ignore_case'  => empty( $settings['is_case_sensitive'] ),
			// BetterLinks trims the trailing slash of the request before it compares.
			'ignore_slash' => true,
			'query_mode'   => filter_var( $row['param_forwarding'] ?? false, FILTER_VALIDATE_BOOLEAN ) ? 'pass' : 'ignore',
			'group_name'   => $this->text( $row['group_name'] ?? '' ),
			'note'         => trim( $this->text( $row['link_title'] ?? '' ) . "\n" . $this->text( $row['link_note'] ?? '' ) ),
			'ends_at'      => $this->expires( $row['expire'] ?? '' ),
		);
		// A wildcard link `docs/*` matches every path below `docs/`; `/*` in the target takes the rest.
		if ( ! empty( $row['wildcards'] ) && str_contains( $short, '/*' ) ) {
			if ( empty( $settings['wildcards'] ) ) {
				return $this->skip( $source, __( 'Wildcards were turned off in BetterLinks, so this link never matched. It is not imported.', 'wpfair-redirect' ) );
			}
			$item['kind']       = 'redirect';
			$item['match_type'] = 'wildcard';
		}
		return $item;
	}

	/**
	 * Status code of a redirect type. A cloaked link ends at the target in a frame and becomes 307, as
	 * BetterLinks sends it without Pro; unknown values get 302 like in BetterLinks itself.
	 *
	 * @param string $type Stored redirect type.
	 */
	private function code( string $type ): int {
		$type = strtolower( trim( $type ) );
		if ( in_array( $type, array( '301', '302', '307', '308' ), true ) ) {
			return (int) $type;
		}
		return 'cloak' === $type ? 307 : 302;
	}

	/**
	 * End date of a link with a date expiry (BetterLinks Pro), or null.
	 *
	 * @param mixed $value Stored `expire` value, JSON or serialized.
	 */
	private function expires( $value ): ?string {
		$data = is_string( $value ) ? json_decode( $value, true ) : null;
		if ( ! is_array( $data ) ) {
			$data = $this->unserialize_plain( $value );
		}
		if ( ! is_array( $data ) || empty( $data['status'] ) || 'date' !== ( $data['type'] ?? '' ) || empty( $data['date'] ) ) {
			return null;
		}
		return $this->date( (string) $data['date'], true );
	}
}
