<?php
/**
 * The bridge for the bundled packages' strings (#134): only on the plugin's pages, as a script by URL (#176).
 *
 * @package Wpfair\Redirect
 */

/**
 * Tests for wpfair_redirect_share_translations() and where it is added. Its JavaScript has Vitest tests.
 */
class Test_Share_Translations extends WP_UnitTestCase {

	public function test_it_is_added_on_the_plugin_pages_only(): void {
		$this->assertFalse( has_action( 'admin_print_footer_scripts', 'wpfair_redirect_share_translations' ) );
		do_action( 'wpfair-redirect-wp-admin_init' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- named by @wordpress/build.
		// After core prints the module translations at 11.
		$this->assertSame( 12, has_action( 'admin_print_footer_scripts', 'wpfair_redirect_share_translations' ) );
	}

	public function test_it_prints_the_script_by_url(): void {
		// On the page core has printed wp-i18n already; here only the bridge itself is of interest.
		wp_scripts()->done = array_merge( wp_scripts()->done, array( 'wp-hooks', 'wp-i18n' ) );
		ob_start();
		wpfair_redirect_share_translations();
		$html = (string) ob_get_clean();
		// No file read, so no WP_Filesystem() that fails on FTP hosts without credentials (#176).
		$url = plugins_url( 'src/share-translations.js', WPFAIR_REDIRECT_FILE );
		$this->assertStringStartsWith( '<script', $html );
		$this->assertStringContainsString( ' src="' . esc_url( $url ) . '?ver=', $html );
		$this->assertStringNotContainsString( 'getLocaleData', $html );
		$this->assertStringNotContainsString( 'defer', $html ); // Must run before the deferred route modules.
		$this->assertTrue( wp_script_is( 'wpfair-redirect-share-translations', 'done' ) ); // Through the script registry.
	}
}
