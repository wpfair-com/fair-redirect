<?php
/**
 * Admin menu: entries, capability, the highlighted tab and the local-only Development page.
 *
 * @package Fair\Boilerplate
 */

/**
 * Tests for fair_boilerplate_register_menu() and fair_boilerplate_menu_pages().
 */
class Test_Menu extends WP_UnitTestCase {

	/**
	 * Builds the menu as the given user.
	 *
	 * @param string $role User role.
	 * @return array<int,array<int,string>> Submenu entries of the plugin.
	 */
	private function submenu_as( string $role ): array {
		global $menu, $submenu;
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$menu    = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- reset between tests.
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- reset between tests.
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		do_action( 'admin_menu' );
		return $submenu['fair-boilerplate-wp-admin'] ?? array();
	}

	public function test_overview_comes_first_and_settings_opens_its_tab(): void {
		$entries = $this->submenu_as( 'administrator' );
		$this->assertSame(
			array( 'fair-boilerplate-wp-admin', 'fair-boilerplate-wp-admin&tab=settings' ),
			array_column( $entries, 2 )
		);
		$this->assertSame( array( 'manage_options', 'manage_options' ), array_column( $entries, 1 ) );
	}

	public function test_users_without_manage_options_get_no_menu(): void {
		$this->assertSame( array(), $this->submenu_as( 'editor' ) );
	}

	public function test_the_tab_in_the_url_picks_the_highlighted_entry(): void {
		$this->submenu_as( 'administrator' );
		$_GET['page'] = 'fair-boilerplate-wp-admin';
		$_GET['tab']  = 'settings';
		$this->assertSame( 'fair-boilerplate-wp-admin&tab=settings', apply_filters( 'submenu_file', null ) );
		$_GET['tab'] = 'unknown';
		$this->assertNull( apply_filters( 'submenu_file', null ) );
		unset( $_GET['page'], $_GET['tab'] );
	}

	public function test_development_page_only_in_a_local_environment(): void {
		$this->assertArrayHasKey( 'fair-boilerplate-dev', fair_boilerplate_menu_pages( 'local' ) );
		foreach ( array( 'development', 'staging', 'production' ) as $environment ) {
			$this->assertSame( array( 'fair-boilerplate' ), array_keys( fair_boilerplate_menu_pages( $environment ) ) );
		}
	}
}
