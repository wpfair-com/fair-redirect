<?php
/**
 * Import from Squirrly SEO (#36): table `qss`, one row per URL with the SEO settings serialized in `seo`
 * (keys `redirect`, `redirect_type`, `doseo`) and the object in `post`. See docs/IMPORT-SOURCES.md,
 * section squirrly-seo.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/trait-post-redirect.php';

/**
 * Squirrly SEO by Squirrly.
 */
class Squirrly_Seo extends Source {

	use Post_Redirect;

	/** Rows of this site whose settings hold a non-empty redirect. */
	const WHERE = 'blog_id = %d AND seo LIKE %s AND seo NOT LIKE %s';

	/**
	 * ID.
	 */
	public function id(): string {
		return 'squirrly-seo';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'Squirrly SEO';
	}

	/**
	 * What users should know.
	 */
	public function notes(): string {
		return __( 'Each redirect starts at the current address of its post or term. Redirects of unpublished posts, and of pages whose SEO settings are turned off in Squirrly SEO, are imported turned off.', 'wpfair-redirect' );
	}

	/**
	 * Number of redirects.
	 */
	public function detect(): int {
		return $this->count_rows( $this->table( 'qss' ), self::WHERE, $this->values() );
	}

	/**
	 * Redirects in the order the rows were created.
	 *
	 * @param int $offset Rows to skip.
	 * @param int $limit  Rows at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read( int $offset, int $limit ): array {
		return array_map( array( $this, 'map' ), $this->rows( $this->table( 'qss' ), $offset, $limit, self::WHERE, $this->values() ) );
	}

	/**
	 * Values of the WHERE clause: this site, a `redirect` key with a string, not the empty string.
	 *
	 * @return array<int,mixed>
	 */
	private function values(): array {
		global $wpdb;
		return array(
			get_current_blog_id(),
			'%' . $wpdb->esc_like( 's:8:"redirect";s:' ) . '%',
			'%' . $wpdb->esc_like( 's:8:"redirect";s:0:"";' ) . '%',
		);
	}

	/**
	 * One row in our form.
	 *
	 * @param array<string,mixed> $row Row.
	 * @return array<string,mixed>
	 */
	public function map( array $row ): array {
		$url = $this->text( $row['URL'] ?? '' );
		$seo = $this->unserialize_plain( $row['seo'] );
		if ( ! is_array( $seo ) ) {
			return $this->skip( $url, __( 'The SEO settings of this page could not be read.', 'wpfair-redirect' ) );
		}
		$target = (string) ( $seo['redirect'] ?? '' );
		$code   = (int) ( $seo['redirect_type'] ?? 0 );
		$code   = $code ? $code : 301;
		if ( ! in_array( $code, array( 301, 302, 307 ), true ) ) {
			return $this->skip( $url, __( 'Squirrly SEO only sends the status codes 301, 302 and 307, so this redirect never ran.', 'wpfair-redirect' ) );
		}
		$object = $this->unserialize_plain( $row['post'] ?? '' );
		$object = is_array( $object ) ? $object : array();
		if ( ! empty( $object['ID'] ) && get_post( (int) $object['ID'] ) ) {
			$item = $this->post_redirect( (int) $object['ID'], $target, $code );
		} elseif ( ! empty( $object['term_id'] ) ) {
			$item = $this->term_redirect( (int) $object['term_id'], $target, $code );
		} else {
			// Homepage, archives and other pages without an object keep the URL Squirrly stored.
			$item = $this->own_address( $url, $target, $code );
		}
		if ( ! isset( $item['skip'] ) && ! (int) ( $seo['doseo'] ?? 1 ) ) {
			$item['enabled'] = false;
		}
		return $item;
	}
}
