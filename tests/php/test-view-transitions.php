<?php
/**
 * The plugin's pages do not opt in to WordPress' cross-document view transitions (#229).
 *
 * @package Wpfair\Redirect
 */

/**
 * Tests that the boot stage does not zoom when switching between admin pages.
 *
 * WordPress enqueues the style either from `admin_enqueue_scripts` (7.0) or directly in
 * `admin-header.php` (later versions); both happen before the page's init hook runs, so the tests
 * enqueue it themselves and then run the hooks of each page.
 */
class Test_View_Transitions extends WP_UnitTestCase {

	/**
	 * Priority of core's enqueue callback before the test, or false.
	 *
	 * @var int|false
	 */
	private $core_hook;

	public function set_up(): void {
		parent::set_up();
		if ( ! wp_style_is( 'wp-view-transitions-admin', 'registered' ) ) {
			$this->markTestSkipped( 'This WordPress has no admin view transitions.' );
		}
		$this->core_hook = has_action( 'admin_enqueue_scripts', 'wp_enqueue_view_transitions_admin_css' );
		wp_enqueue_style( 'wp-view-transitions-admin' );
	}

	public function tear_down(): void {
		wp_dequeue_style( 'wp-view-transitions-admin' );
		if ( false !== $this->core_hook && ! has_action( 'admin_enqueue_scripts', 'wp_enqueue_view_transitions_admin_css' ) ) {
			add_action( 'admin_enqueue_scripts', 'wp_enqueue_view_transitions_admin_css', $this->core_hook );
		}
		parent::tear_down();
	}

	/**
	 * Runs the init hook @wordpress/build gives a page.
	 *
	 * @param string $page Page ID.
	 */
	private function open( string $page ): void {
		do_action( $page . '-wp-admin_init' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- named by @wordpress/build.
	}

	public function test_other_admin_pages_keep_the_view_transitions(): void {
		do_action( 'load-edit.php' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- core hook.
		$this->assertTrue( wp_style_is( 'wp-view-transitions-admin', 'enqueued' ) );
	}

	public function test_the_plugin_pages_do_not_opt_in(): void {
		foreach ( require dirname( WPFAIR_REDIRECT_FILE ) . '/build/routes/registry.php' as $route ) {
			wp_enqueue_style( 'wp-view-transitions-admin' );
			$this->open( $route['page'] );
			$this->assertFalse( wp_style_is( 'wp-view-transitions-admin', 'enqueued' ), $route['page'] );
			$this->assertFalse( has_action( 'admin_enqueue_scripts', 'wp_enqueue_view_transitions_admin_css' ), $route['page'] );
		}
	}
}
