<?php
/**
 * The plugin's pages do not opt in to WordPress' cross-document view transitions (#229).
 *
 * @package Fair\Redirect
 */

/**
 * Tests that the boot stage does not zoom when switching between admin pages.
 */
class Test_View_Transitions extends WP_UnitTestCase {

	public function tear_down(): void {
		if ( function_exists( 'wp_enqueue_view_transitions_admin_css' ) && ! has_action( 'admin_enqueue_scripts', 'wp_enqueue_view_transitions_admin_css' ) ) {
			add_action( 'admin_enqueue_scripts', 'wp_enqueue_view_transitions_admin_css' );
		}
		parent::tear_down();
	}

	public function test_other_admin_pages_keep_the_view_transitions(): void {
		if ( ! function_exists( 'wp_enqueue_view_transitions_admin_css' ) ) {
			$this->markTestSkipped( 'This WordPress has no admin view transitions.' );
		}
		$this->assertSame( 10, has_action( 'admin_enqueue_scripts', 'wp_enqueue_view_transitions_admin_css' ) );
	}

	public function test_the_plugin_pages_do_not_opt_in(): void {
		if ( ! function_exists( 'wp_enqueue_view_transitions_admin_css' ) ) {
			$this->markTestSkipped( 'This WordPress has no admin view transitions.' );
		}
		// As on the page: WordPress enqueues the style first, then the page's init hook runs inside the same
		// admin_enqueue_scripts call.
		wp_enqueue_view_transitions_admin_css();
		$this->assertTrue( wp_style_is( 'wp-view-transitions-admin', 'enqueued' ) );
		do_action( 'fair-redirect-wp-admin_init' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- named by @wordpress/build.
		$this->assertFalse( wp_style_is( 'wp-view-transitions-admin', 'enqueued' ) );
		$this->assertFalse( has_action( 'admin_enqueue_scripts', 'wp_enqueue_view_transitions_admin_css' ) );
	}
}
