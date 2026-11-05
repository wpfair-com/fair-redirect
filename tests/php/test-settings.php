<?php
/**
 * Settings through the core REST endpoint /wp/v2/settings: who may read and write, and what is stored.
 *
 * @package Fair\Redirect
 */

/**
 * Tests for src/settings.php.
 */
class Test_Settings extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		// Fresh REST server with the routes and the setting registered on init.
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the REST test pattern of WordPress core.
		do_action( 'rest_api_init', $wp_rest_server );
	}

	/**
	 * Sends a request to /wp/v2/settings as a user with the given role.
	 *
	 * @param string     $role     User role.
	 * @param string     $method   GET or POST.
	 * @param array|null $settings Value for fair_redirect_settings on POST.
	 * @return WP_REST_Response
	 */
	private function request( string $role, string $method = 'GET', ?array $settings = null ): WP_REST_Response {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		$request = new WP_REST_Request( $method, '/wp/v2/settings' );
		if ( null !== $settings ) {
			$request->set_body_params( array( 'fair_redirect_settings' => $settings ) );
		}
		return rest_do_request( $request );
	}

	public function test_admin_reads_the_defaults(): void {
		$response = $this->request( 'administrator' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( fair_redirect_settings_defaults(), $response->get_data()['fair_redirect_settings'] );
	}

	public function test_an_option_with_a_removed_key_still_reads(): void {
		// Stored as an older version left it: the current sanitizer would drop the key on write.
		remove_all_filters( 'sanitize_option_fair_redirect_settings' );
		update_option(
			'fair_redirect_settings',
			array(
				'keep_data' => true,
				'log_days'  => 45,
			)
		);
		$settings = $this->request( 'administrator' )->get_data()['fair_redirect_settings'];
		$this->assertIsArray( $settings );
		$this->assertArrayNotHasKey( 'keep_data', $settings );
		$this->assertSame( 45, $settings['log_days'] );
		$this->assertFalse( $settings['delete_data'] );
	}

	public function test_admin_saves_and_the_value_survives(): void {
		$response = $this->request(
			'administrator',
			'POST',
			array(
				'status_code' => 302,
				'log_days'    => 90,
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 302, fair_redirect_get_settings()['status_code'] );
		$this->assertSame( 90, fair_redirect_get_settings()['log_days'] );
		$this->assertTrue( fair_redirect_get_settings()['log_404'] );
	}

	public function test_non_admins_get_403_and_nothing_changes(): void {
		foreach ( array( 'editor', 'subscriber' ) as $role ) {
			$response = $this->request( $role, 'POST', array( 'log_days' => 99 ) );
			$this->assertSame( 403, $response->get_status(), $role );
		}
		$this->assertSame( 'not stored', get_option( 'fair_redirect_settings', 'not stored' ) );
	}

	public function test_invalid_values_are_rejected_with_400(): void {
		foreach ( array( array( 'log_days' => 0 ), array( 'status_code' => 200 ), array( 'unknown' => 1 ), array( 'stats' => 'maybe' ), array( 'short_prefix' => 'a b' ) ) as $settings ) {
			$response = $this->request( 'administrator', 'POST', $settings );
			$this->assertSame( 400, $response->get_status(), wp_json_encode( $settings ) );
		}
		$this->assertSame( 'not stored', get_option( 'fair_redirect_settings', 'not stored' ) );
	}

	public function test_direct_writes_are_sanitized(): void {
		update_option(
			'fair_redirect_settings',
			array(
				'log_days' => '50000',
				'extra'    => '<script>',
			)
		);
		$stored = get_option( 'fair_redirect_settings' );
		$this->assertSame( 3650, $stored['log_days'] );
		$this->assertArrayNotHasKey( 'extra', $stored );
	}

	public function test_roles_get_the_capability_and_administrators_always_keep_it(): void {
		update_option( 'fair_redirect_settings', array( 'roles' => array( 'editor' ) ) );
		$this->assertTrue( get_role( 'editor' )->has_cap( 'fair_redirect_manage' ) );
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'fair_redirect_manage' ) );

		update_option( 'fair_redirect_settings', array( 'roles' => array() ) );
		$this->assertFalse( get_role( 'editor' )->has_cap( 'fair_redirect_manage' ) );
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'fair_redirect_manage' ) );
		$this->assertSame( array( 'administrator' ), fair_redirect_get_settings()['roles'] );
	}
}
