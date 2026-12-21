<?php
/**
 * Import from SiteSEO (#22): a fork of SEOPress with the same layout under the prefix `siteseo`
 * (`_siteseo_redirections_*` post and term meta, posts of type `siteseo_404`). See docs/IMPORT-SOURCES.md,
 * section siteseo.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-seopress.php';

/**
 * SiteSEO, a fork of SEOPress.
 */
class Siteseo extends Seopress {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'siteseo';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'SiteSEO';
	}

	/**
	 * Prefix of the meta keys and the post type.
	 */
	protected function prefix(): string {
		return 'siteseo';
	}

	/**
	 * The checkbox stores '1'; the sitewide 404 entry compares to 'yes'.
	 *
	 * @return string[]
	 */
	protected function enabled_values(): array {
		return array( 'yes', '1' );
	}

	/**
	 * The free plugin keeps no 404 log.
	 */
	protected function has_log(): bool {
		return false;
	}

	/**
	 * Per-object redirects only in the free plugin.
	 */
	public function notes(): string {
		return __( 'Redirects of single posts and terms use their current URL as the source.', 'wpfair-redirect' );
	}
}
