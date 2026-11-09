<?php
/**
 * Stand-ins for ACF functions the link scan calls when ACF is active (#93). Loaded by the tests only.
 *
 * @package Fair\Redirect
 */

if ( ! function_exists( 'acf_get_options_pages' ) ) {
	/**
	 * Stand-in for ACF's registry of options pages; the tests set the pages in a global.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	function acf_get_options_pages(): array { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- ACF's own function name.
		return $GLOBALS['fair_redirect_test_options_pages'] ?? array();
	}
}
