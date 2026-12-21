<?php
/**
 * Import from The SEO Framework (#34): the redirect field of posts (post meta `redirect`), terms (term meta
 * `autodescription-term-settings`), authors (user meta `autodescription-user-settings`), post type
 * archives and the homepage (option `autodescription-site-settings`). Always 301. See
 * docs/IMPORT-SOURCES.md, section autodescription (The SEO Framework).
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/trait-post-redirect.php';

/**
 * The SEO Framework by Sybre Waaijer.
 */
class The_Seo_Framework extends Source {

	use Post_Redirect;

	const SITE = 'autodescription-site-settings';
	const TERM = 'autodescription-term-settings';
	const USER = 'autodescription-user-settings';

	/**
	 * ID.
	 */
	public function id(): string {
		return 'the-seo-framework';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'The SEO Framework';
	}

	/**
	 * What users should know.
	 */
	public function notes(): string {
		return __( 'Each redirect starts at the current address of its post, term or archive. Redirects of unpublished posts are imported turned off.', 'wpfair-redirect' );
	}

	/**
	 * Number of redirects: homepage and archives, terms, authors, posts.
	 */
	public function detect(): int {
		return count( $this->site_items() ) + $this->count_settings( 'term' ) + $this->count_settings( 'user' ) + $this->count_meta( 'redirect' );
	}

	/**
	 * Redirects in the order homepage and archives, terms, authors, posts. The homepage comes first because
	 * it wins over the redirect of a static front page in The SEO Framework.
	 *
	 * @param int $offset Items to skip.
	 * @param int $limit  Items at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read( int $offset, int $limit ): array {
		$site  = $this->site_items();
		$parts = array(
			array( count( $site ), static fn( $o, $l ) => array_slice( $site, $o, $l ) ),
			array( $this->count_settings( 'term' ), fn( $o, $l ) => $this->settings_items( 'term', $o, $l ) ),
			array( $this->count_settings( 'user' ), fn( $o, $l ) => $this->settings_items( 'user', $o, $l ) ),
			array( $this->count_meta( 'redirect' ), fn( $o, $l ) => array_map( fn( $row ) => $this->post_redirect( $row['post_id'], $row['value'] ), $this->meta_rows( 'redirect', $o, $l ) ) ),
		);
		$items = array();
		foreach ( $parts as list( $count, $reader ) ) {
			if ( $limit <= 0 ) {
				break;
			}
			if ( $offset >= $count ) {
				$offset -= $count;
				continue;
			}
			$batch  = $reader( $offset, $limit );
			$items  = array_merge( $items, $batch );
			$limit -= count( $batch );
			$offset = 0;
		}
		return $items;
	}

	/**
	 * Homepage and post type archive redirects from the site settings.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function site_items(): array {
		$settings = $this->option_array( self::SITE );
		$items    = array();
		$home     = $this->text( $settings['homepage_redirect'] ?? '' );
		if ( '' !== $home ) {
			$items[] = array( 'note' => __( 'Homepage', 'wpfair-redirect' ) ) + $this->own_address( home_url( '/' ), $home, 301 );
		}
		foreach ( (array) ( $settings['pta'] ?? array() ) as $type => $meta ) {
			$target = $this->text( is_array( $meta ) ? ( $meta['redirect'] ?? '' ) : '' );
			if ( '' === $target ) {
				continue;
			}
			$link = get_post_type_archive_link( (string) $type );
			if ( ! $link ) {
				$items[] = $this->skip( (string) $type, __( 'This post type is not registered or has no archive. Activate the plugin that adds it and import again.', 'wpfair-redirect' ) );
				continue;
			}
			$items[] = array(
				'note' => sprintf(
					/* translators: %s: post type name */
					__( 'Archive of the post type %s', 'wpfair-redirect' ),
					$type
				),
			) + $this->own_address( $link, $target, 301 );
		}
		return $items;
	}

	/**
	 * Table, ID column and meta key of the term or user settings.
	 *
	 * @param string $kind term or user.
	 * @return array{0: string, 1: string, 2: string, 3: string}
	 */
	private function settings_table( string $kind ): array {
		global $wpdb;
		return 'term' === $kind
			? array( $wpdb->termmeta, 'term_id', 'meta_id', self::TERM )
			: array( $wpdb->usermeta, 'user_id', 'umeta_id', self::USER );
	}

	/**
	 * Number of terms or users whose serialized settings hold a non-empty redirect.
	 *
	 * @param string $kind term or user.
	 */
	private function count_settings( string $kind ): int {
		global $wpdb;
		list( $table, , , $key ) = $this->settings_table( $kind );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one count by meta key; the LIKE filters the serialized redirect value.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE meta_key = %s AND meta_value LIKE %s AND meta_value NOT LIKE %s', $table, $key, $this->has_redirect(), $this->empty_redirect() ) );
	}

	/**
	 * Term or author redirects.
	 *
	 * @param string $kind   term or user.
	 * @param int    $offset Rows to skip.
	 * @param int    $limit  Rows at most.
	 * @return array<int,array<string,mixed>>
	 */
	private function settings_items( string $kind, int $offset, int $limit ): array {
		global $wpdb;
		list( $table, $id, $order, $key ) = $this->settings_table( $kind );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- reads by meta key in batches, see count_settings().
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT %i AS object_id, meta_value FROM %i WHERE meta_key = %s AND meta_value LIKE %s AND meta_value NOT LIKE %s ORDER BY %i ASC LIMIT %d OFFSET %d', $id, $table, $key, $this->has_redirect(), $this->empty_redirect(), $order, $limit, $offset ), ARRAY_A );
		$items = array();
		foreach ( $rows as $row ) {
			$settings = $this->unserialize_plain( $row['meta_value'] );
			$target   = is_array( $settings ) ? (string) ( $settings['redirect'] ?? '' ) : '';
			$object   = (int) $row['object_id'];
			if ( 'term' === $kind ) {
				$items[] = $this->term_redirect( $object, $target );
				continue;
			}
			$user = get_userdata( $object );
			if ( ! $user ) {
				$items[] = $this->skip( '?author=' . $object, __( 'The author of this redirect was deleted, so the redirect never ran.', 'wpfair-redirect' ) );
				continue;
			}
			$items[] = array(
				'note' => sprintf(
					/* translators: %s: display name of the author */
					__( 'Author archive of %s', 'wpfair-redirect' ),
					$user->display_name
				),
			) + $this->own_address( get_author_posts_url( $object ), $target, 301 );
		}
		return $items;
	}

	/**
	 * LIKE pattern for a serialized `redirect` key with a string value.
	 */
	private function has_redirect(): string {
		global $wpdb;
		return '%' . $wpdb->esc_like( 's:8:"redirect";s:' ) . '%';
	}

	/**
	 * LIKE pattern for a serialized empty `redirect` value.
	 */
	private function empty_redirect(): string {
		global $wpdb;
		return '%' . $wpdb->esc_like( 's:8:"redirect";s:0:"";' ) . '%';
	}
}
