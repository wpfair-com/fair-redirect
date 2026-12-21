<?php
/**
 * Import from ThirstyAffiliates (#35): post type `thirstylink` with `_ta_*` meta, categories in the
 * taxonomy `thirstylink-category`, link prefix and defaults in `ta_*` options. See
 * docs/IMPORT-SOURCES.md, section thirstyaffiliates.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;

defined( 'ABSPATH' ) || exit;

/**
 * ThirstyAffiliates by Caseproof.
 */
class Thirstyaffiliates extends Source {

	const TYPE     = 'thirstylink';
	const TAXONOMY = 'thirstylink-category';
	const STATUSES = array( 'publish' );

	/**
	 * ID.
	 */
	public function id(): string {
		return 'thirstyaffiliates';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'ThirstyAffiliates';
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
		return $this->count_posts( self::TYPE, self::STATUSES );
	}

	/**
	 * Published links.
	 *
	 * @param int $offset Posts to skip.
	 * @param int $limit  Posts at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read( int $offset, int $limit ): array {
		$links = $this->posts( self::TYPE, self::STATUSES, $offset, $limit );
		$cats  = $this->categories( array_map( static fn( $link ) => (int) $link['post']['ID'], $links ) );
		$items = array();
		foreach ( $links as $link ) {
			$items[] = $this->map( $link, $cats[ (int) $link['post']['ID'] ] ?? array() );
		}
		return $items;
	}

	/**
	 * Categories per link, ordered by name like WordPress returns them; read with SQL because the
	 * taxonomy is registered only while ThirstyAffiliates is active.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int,array<int,array{id: int, name: string, slug: string}>>
	 */
	private function categories( array $ids ): array {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the taxonomy is not registered while the other plugin is inactive; $in holds placeholders only.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT r.object_id, t.term_id, t.name, t.slug FROM %i r INNER JOIN %i tt ON tt.term_taxonomy_id = r.term_taxonomy_id INNER JOIN %i t ON t.term_id = tt.term_id WHERE tt.taxonomy = %s AND r.object_id IN ($in) ORDER BY t.name ASC, t.term_id ASC", array_merge( array( $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms, self::TAXONOMY ), $ids ) ), ARRAY_A );
		$cats = array();
		foreach ( $rows as $row ) {
			$cats[ (int) $row['object_id'] ][] = array(
				'id'   => (int) $row['term_id'],
				'name' => (string) $row['name'],
				'slug' => (string) $row['slug'],
			);
		}
		return $cats;
	}

	/**
	 * Link prefix of the cloaked URLs, `recommends` unless changed.
	 */
	private function prefix(): string {
		$prefix = (string) get_option( 'ta_link_prefix', 'recommends' );
		if ( 'custom' === $prefix ) {
			$prefix = (string) get_option( 'ta_link_prefix_custom', 'recommends' );
		}
		return '' !== trim( $prefix, '/ ' ) ? trim( $prefix, '/ ' ) : 'recommends';
	}

	/**
	 * A yes/no setting of a link: its own value, or the global option, which can depend on the category.
	 *
	 * @param string                                                $value  Stored value: yes, no or global.
	 * @param string                                                $option Global option.
	 * @param array<int,array{id: int, name: string, slug: string}> $cats   Categories of the link.
	 */
	private function toggle( string $value, string $option, array $cats ): bool {
		if ( 'global' !== $value && '' !== $value ) {
			return 'yes' === $value;
		}
		$global = (string) get_option( $option, 'no' );
		if ( 'category' === $global ) {
			$selected = $this->unserialize_plain( get_option( $option . '_category', array() ) );
			$selected = is_array( $selected ) ? array_map( 'intval', $selected ) : array();
			return (bool) array_intersect( $selected, array_column( $cats, 'id' ) );
		}
		return 'yes' === $global;
	}

	/**
	 * One link in our form.
	 *
	 * @param array{post: array<string,mixed>, meta: array<string,string>} $link Post and meta.
	 * @param array<int,array{id: int, name: string, slug: string}>        $cats Categories of the link.
	 * @return array<string,mixed>
	 */
	public function map( array $link, array $cats = array() ): array {
		$meta = $link['meta'];
		$path = $this->prefix() . '/';
		// With "Show category in slug" the URL holds the link's category: the one chosen, or the first.
		if ( 'yes' === get_option( 'ta_show_cat_in_slug' ) && $cats ) {
			$slug  = trim( (string) ( $meta['_ta_category_slug'] ?? '' ) );
			$path .= ( '' !== $slug ? $slug : $cats[0]['slug'] ) . '/';
		}
		$source = '/' . $path . $link['post']['post_name'];
		$target = $this->text( $meta['_ta_destination_url'] ?? '' );
		if ( '' === $target ) {
			return $this->skip( $source, __( 'This link has no destination URL, so it never redirected. Add the URL in ThirstyAffiliates and import again.', 'wpfair-redirect' ) );
		}
		$type = (string) ( $meta['_ta_redirect_type'] ?? 'global' );
		if ( 'global' === $type || '' === $type ) {
			$type = (string) get_option( 'ta_link_redirect_type', '302' );
		}
		return array(
			'source'       => $source,
			'target'       => $target,
			'kind'         => 'short',
			'status_code'  => in_array( (int) $type, array( 301, 302, 307, 308 ), true ) ? (int) $type : 302,
			'nofollow'     => $this->toggle( (string) ( $meta['_ta_no_follow'] ?? 'global' ), 'ta_no_follow', $cats ),
			'ignore_case'  => true,
			'ignore_slash' => true,
			'query_mode'   => $this->toggle( (string) ( $meta['_ta_pass_query_str'] ?? 'global' ), 'ta_pass_query_str', $cats ) ? 'pass' : 'ignore',
			'group_name'   => $cats[0]['name'] ?? '',
			'note'         => $this->text( $link['post']['post_title'] ),
		);
	}
}
