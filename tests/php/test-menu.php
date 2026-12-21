<?php
/**
 * Admin menu: entries, capability, the highlighted tab and the local-only Development page.
 *
 * @package Wpfair\Redirect
 */

/**
 * Tests for wpfair_redirect_register_menu() and wpfair_redirect_menu_pages().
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
		wpfair_redirect_grant_capability();
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		do_action( 'admin_menu' );
		return $submenu['wpfair-redirect-wp-admin'] ?? array();
	}

	public function test_overview_comes_first_and_settings_opens_its_tab(): void {
		$entries = $this->submenu_as( 'administrator' );
		$this->assertSame(
			array( 'wpfair-redirect-wp-admin', 'wpfair-redirect-wp-admin&tab=redirects', 'wpfair-redirect-wp-admin&tab=errors', 'wpfair-redirect-wp-admin&tab=broken-links', 'wpfair-redirect-wp-admin&tab=links', 'wpfair-redirect-wp-admin&tab=statistics', 'wpfair-redirect-wp-admin&tab=tools', 'wpfair-redirect-wp-admin&tab=settings' ),
			array_column( $entries, 2 ),
			'Statistics comes right after Short links (#141), as a tab of the page.'
		);
		$this->assertSame( array( 'wpfair_redirect_manage', 'wpfair_redirect_manage', 'wpfair_redirect_manage', 'wpfair_redirect_manage', 'wpfair_redirect_manage', 'wpfair_redirect_manage', 'wpfair_redirect_manage', 'manage_options' ), array_column( $entries, 1 ) );
	}

	public function test_users_without_the_capability_get_no_menu(): void {
		$this->assertSame( array(), $this->submenu_as( 'editor' ) );
	}

	/**
	 * Plugin row action links as the given user, after the menu is built.
	 *
	 * @param string $role User role.
	 * @return array<int|string,string> Action links, the core "Deactivate" kept as the last one.
	 */
	private function action_links_as( string $role ): array {
		$this->submenu_as( $role );
		return apply_filters( 'plugin_action_links_' . plugin_basename( WPFAIR_REDIRECT_FILE ), array( 'deactivate' => '<a href="#">Deactivate</a>' ) );
	}

	public function test_plugin_row_links_to_the_main_page_and_the_settings_before_deactivate(): void {
		$links = array_values( $this->action_links_as( 'administrator' ) );
		$this->assertCount( 3, $links );
		$this->assertStringContainsString( 'admin.php?page=wpfair-redirect-wp-admin"', $links[0] );
		$this->assertStringContainsString( '>Overview</a>', $links[0] );
		$this->assertStringContainsString( 'admin.php?page=wpfair-redirect-wp-admin&#038;tab=settings"', $links[1] );
		$this->assertStringContainsString( '>Settings</a>', $links[1] );
		$this->assertSame( '<a href="#">Deactivate</a>', $links[2] );
	}

	public function test_plugin_row_has_no_links_without_the_plugin_capability(): void {
		$this->assertSame( array( 'deactivate' ), array_keys( $this->action_links_as( 'editor' ) ) );
	}

	public function test_plugin_row_settings_link_needs_manage_options(): void {
		get_role( 'editor' )->add_cap( 'wpfair_redirect_manage' );
		try {
			$links = array_values( $this->action_links_as( 'editor' ) );
			$this->assertCount( 2, $links );
			$this->assertStringContainsString( '>Overview</a>', $links[0] );
			$this->assertStringNotContainsString( 'tab=settings', implode( '', $links ) );
		} finally {
			get_role( 'editor' )->remove_cap( 'wpfair_redirect_manage' );
		}
	}

	public function test_the_tab_in_the_url_picks_the_highlighted_entry(): void {
		$this->submenu_as( 'administrator' );
		$_GET['page'] = 'wpfair-redirect-wp-admin';
		$_GET['tab']  = 'settings';
		$this->assertSame( 'wpfair-redirect-wp-admin&tab=settings', apply_filters( 'submenu_file', null ) );
		$_GET['tab'] = 'unknown';
		$this->assertNull( apply_filters( 'submenu_file', null ) );
		unset( $_GET['page'], $_GET['tab'] );
	}

	public function test_development_page_only_in_a_local_environment(): void {
		$this->assertArrayHasKey( 'wpfair-redirect-dev', wpfair_redirect_menu_pages( 'local' ) );
		foreach ( array( 'development', 'staging', 'production' ) as $environment ) {
			$this->assertSame( array( 'wpfair-redirect' ), array_keys( wpfair_redirect_menu_pages( $environment ) ) );
		}
	}
}
