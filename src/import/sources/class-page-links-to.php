<?php
/**
 * Import from Page Links To (#34): post meta `_links_to` on any post type, always 301. See
 * docs/IMPORT-SOURCES.md, section page-links-to.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/trait-post-redirect.php';

/**
 * Page Links To by Mark Jaquith.
 */
class Page_Links_To extends Source {

	use Post_Redirect;

	const KEY = '_links_to';

	/**
	 * ID.
	 */
	public function id(): string {
		return 'page-links-to';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'Page Links To';
	}

	/**
	 * What users should know.
	 */
	public function notes(): string {
		return __( 'Each redirect starts at the current address of its post; redirects of unpublished posts are imported turned off. Page Links To also changes links in menus and can open them in a new tab; wpfair Redirect imports only the redirect.', 'wpfair-redirect' );
	}

	/**
	 * Number of posts with a link.
	 */
	public function detect(): int {
		return $this->count_meta( self::KEY );
	}

	/**
	 * One redirect per post.
	 *
	 * @param int $offset Rows to skip.
	 * @param int $limit  Rows at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read( int $offset, int $limit ): array {
		$items = array();
		foreach ( $this->meta_rows( self::KEY, $offset, $limit ) as $row ) {
			$target = $this->text( $row['value'] );
			// Page Links To turns "www.example.com" into an http URL when it sends the visitor.
			if ( str_starts_with( $target, 'www.' ) ) {
				$target = 'http://' . $target;
			}
			$items[] = $this->post_redirect( $row['post_id'], $target );
		}
		return $items;
	}
}
