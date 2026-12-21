<?php
/**
 * Import from Quick Page/Post Redirect (#26): "Quick Redirects" in the option `quickppr_redirects`
 * (request => destination), "Individual Redirects" in the post meta `_pprredirect_*`. See
 * docs/IMPORT-SOURCES.md, section Quick Page/Post Redirect Plugin (`quick-pagepost-redirect-plugin`).
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;
use Wpfair\Redirect\Redirect_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Quick Page/Post Redirect Plugin by anadnet.
 */
class Quick_Pagepost_Redirect extends Source {

	/** Placeholder the plugin shows in an empty destination field; never redirected. */
	const PLACEHOLDER = 'http://www.example.com';

	/**
	 * ID.
	 */
	public function id(): string {
		return 'quick-pagepost-redirect';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'Quick Page/Post Redirect';
	}

	/**
	 * What the global settings of the plugin changed for every redirect.
	 */
	public function notes(): string {
		$notes = array();
		if ( '1' === (string) get_option( 'ppr_override-active' ) ) {
			$notes[] = __( 'All redirects are turned off in Quick Page/Post Redirect, so they are imported turned off.', 'wpfair-redirect' );
		}
		if ( '' !== (string) get_option( 'ppr_override-URL', '' ) ) {
			$notes[] = __( 'Quick Page/Post Redirect sends every redirect to one URL. The import keeps the target of each redirect instead.', 'wpfair-redirect' );
		}
		return implode( ' ', $notes );
	}

	/**
	 * Number of Quick Redirects plus posts with an Individual Redirect.
	 */
	public function detect(): int {
		return count( $this->option_array( 'quickppr_redirects' ) ) + $this->count_individual();
	}

	/**
	 * Quick Redirects first, then Individual Redirects.
	 *
	 * @param int $offset Items to skip.
	 * @param int $limit  Items at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read( int $offset, int $limit ): array {
		$quick = $this->option_array( 'quickppr_redirects' );
		$items = array();
		foreach ( array_slice( $quick, $offset, $limit, true ) as $request => $destination ) {
			$items[] = $this->map_quick( (string) $request, (string) $destination );
		}
		$left = $limit - count( $items );
		if ( $left > 0 ) {
			foreach ( $this->individual( max( 0, $offset - count( $quick ) ), $left ) as $row ) {
				$items[] = $this->map_individual( $row['post_id'], $row['value'] );
			}
		}
		return $items;
	}

	/**
	 * One Quick Redirect: always 301, trailing slash ignored, the request's query passed on unless the
	 * request in the list has a query of its own.
	 *
	 * @param string $request     Request as stored, a path or a full URL.
	 * @param string $destination Destination as stored.
	 * @return array<string,mixed>
	 */
	public function map_quick( string $request, string $destination ): array {
		$source = $this->text( $request );
		$target = $this->text( $destination );
		return array(
			'source'       => $source,
			'target'       => '' === $target ? '/' : $target,
			'status_code'  => 301,
			'ignore_case'  => '1' !== (string) get_option( 'ppr_override-casesensitive' ),
			'ignore_slash' => true,
			'query_mode'   => str_contains( $source, '?' ) ? 'exact' : 'pass',
			'enabled'      => '1' !== (string) get_option( 'ppr_override-active' ),
		);
	}

	/**
	 * One Individual Redirect: the post's permalink today becomes the source.
	 *
	 * @param int    $post_id     Post.
	 * @param string $destination Value of `_pprredirect_url`.
	 * @return array<string,mixed>
	 */
	public function map_individual( int $post_id, string $destination ): array {
		$post   = get_post( $post_id );
		$link   = $post ? get_permalink( $post ) : false;
		$source = Redirect_Store::clean_source( $link ? $link : '/?p=' . $post_id );
		if ( ! $post || ! $link || 'publish' !== $post->post_status ) {
			return $this->skip( $source, __( 'The post of this redirect is not published, so visitors never reached it. Publish the post and create the redirect by hand if you need it.', 'wpfair-redirect' ) );
		}
		$destination = $this->text( $destination );
		if ( self::PLACEHOLDER === $destination ) {
			return $this->skip( $source, __( 'This redirect has no target. Create it by hand if you need it.', 'wpfair-redirect' ) );
		}
		$type     = (string) get_post_meta( $post_id, '_pprredirect_type', true );
		$override = (string) get_option( 'ppr_override-redirect-type', '' );
		if ( '' !== $override && '0' !== $override ) {
			$type = $override;
		}
		if ( 'meta' === $type ) {
			return $this->skip( $source, __( 'Meta refresh redirects have no equivalent. Create the redirect by hand with status code 302.', 'wpfair-redirect' ) );
		}
		$item = array(
			'source'       => $source,
			// The plugin sends 302 when no type was saved.
			'status_code'  => in_array( (int) $type, array( 301, 302, 303, 307, 308 ), true ) ? (int) $type : 302,
			'ignore_case'  => true,
			'ignore_slash' => true,
			'query_mode'   => 'ignore',
			'enabled'      => '1' === (string) get_post_meta( $post_id, '_pprredirect_active', true ) && '1' !== (string) get_option( 'ppr_override-active' ),
			/* translators: 1: post title, 2: post ID. */
			'note'         => sprintf( __( 'Redirect of the post "%1$s" (ID %2$d).', 'wpfair-redirect' ), $post->post_title, $post_id ),
		);
		// The same reading of the destination as the plugin: URL, "www." without scheme, post ID, path, or a
		// page name below the home URL.
		if ( ctype_digit( $destination ) ) {
			return array(
				'target_type' => 'post',
				'target_id'   => (int) $destination,
			) + $item;
		}
		if ( str_starts_with( $destination, 'www' ) ) {
			$destination = 'http://' . $destination;
		} elseif ( ! preg_match( '#^https?://#', $destination ) ) {
			$destination = '/' . ltrim( $destination, '/' );
		}
		return array( 'target' => $destination ) + $item;
	}

	/**
	 * Posts that are not in the trash with a destination in `_pprredirect_url`.
	 *
	 * @param int $offset Rows to skip.
	 * @param int $limit  Rows at most.
	 * @return array<int,array{post_id: int, value: string}>
	 */
	private function individual( int $offset, int $limit ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one indexed lookup by meta key, in batches; the plugin skips posts in the trash.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT m.post_id, m.meta_value FROM %i m INNER JOIN %i p ON p.ID = m.post_id WHERE m.meta_key = %s AND m.meta_value <> '' AND p.post_status <> 'trash' ORDER BY m.meta_id ASC LIMIT %d OFFSET %d", $wpdb->postmeta, $wpdb->posts, '_pprredirect_url', $limit, $offset ), ARRAY_A );
		return array_map(
			static fn( $row ) => array(
				'post_id' => (int) $row['post_id'],
				'value'   => (string) $row['meta_value'],
			),
			$rows
		);
	}

	/**
	 * Number of posts with an Individual Redirect.
	 */
	private function count_individual(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one indexed count by meta key.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i m INNER JOIN %i p ON p.ID = m.post_id WHERE m.meta_key = %s AND m.meta_value <> '' AND p.post_status <> 'trash'", $wpdb->postmeta, $wpdb->posts, '_pprredirect_url' ) );
	}
}
