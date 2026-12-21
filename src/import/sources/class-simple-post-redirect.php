<?php
/**
 * Import from Simple Post Redirect (#34): post meta `me_spr_post_redirect`,
 * always 301. See docs/IMPORT-SOURCES.md, section simple-post-redirect.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/trait-post-redirect.php';

/**
 * Simple Post Redirect by Mohit Agarwal ("Simple Page Redirect" in its readme).
 */
class Simple_Post_Redirect extends Source {

	use Post_Redirect;

	const KEY = 'me_spr_post_redirect';

	/**
	 * ID.
	 */
	public function id(): string {
		return 'simple-post-redirect';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'Simple Post Redirect';
	}

	/**
	 * What users should know.
	 */
	public function notes(): string {
		return __( 'Each redirect starts at the current address of its post. Redirects of unpublished posts are imported turned off.', 'wpfair-redirect' );
	}

	/**
	 * Number of posts with a redirect.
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
		return array_map( fn( $row ) => $this->post_redirect( $row['post_id'], $row['value'] ), $this->meta_rows( self::KEY, $offset, $limit ) );
	}
}
