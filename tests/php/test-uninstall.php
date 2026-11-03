<?php
/**
 * Uninstall removes what the plugin stored.
 *
 * @package Fair\Redirect
 */

/**
 * Tests for uninstall.php.
 */
class Test_Uninstall extends WP_UnitTestCase {

	public function test_uninstall_deletes_every_option(): void {
		add_option( 'fair_redirect_db_version', 1 );
		add_option( 'fair_redirect_settings', array( 'per_page' => 50 ) );
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'fair-redirect/fair-redirect.php' );
		}
		require dirname( __DIR__, 2 ) . '/uninstall.php';
		$this->assertFalse( get_option( 'fair_redirect_db_version' ) );
		$this->assertSame( 'not stored', get_option( 'fair_redirect_settings', 'not stored' ) );
	}
}
