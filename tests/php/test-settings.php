<?php
/**
 * Settings through the core REST endpoint /wp/v2/settings: who may read and write, and what is stored.
 *
 * @package Fair\Boilerplate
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
	 * @param array|null $settings Value for fair_boilerplate_settings on POST.
	 * @return WP_REST_Response
	 */
	private function request( string $role, string $method = 'GET', ?array $settings = null ): WP_REST_Response {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		$request = new WP_REST_Request( $method, '/wp/v2/settings' );
		if ( null !== $settings ) {
			$request->set_body_params( array( 'fair_boilerplate_settings' => $settings ) );
		}
		return rest_do_request( $request );
	}

	public function test_admin_reads_the_defaults(): void {
		$response = $this->request( 'administrator' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'show_stats' => true,
				'per_page'   => 20,
			),
			$response->get_data()['fair_boilerplate_settings']
		);
	}

	public function test_admin_saves_and_the_value_survives(): void {
		$response = $this->request(
			'administrator',
			'POST',
			array(
				'show_stats' => false,
				'per_page'   => 50,
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'show_stats' => false,
				'per_page'   => 50,
			),
			fair_boilerplate_get_settings()
		);
	}

	public function test_non_admins_get_403_and_nothing_changes(): void {
		foreach ( array( 'editor', 'subscriber' ) as $role ) {
			$response = $this->request( $role, 'POST', array( 'per_page' => 99 ) );
			$this->assertSame( 403, $response->get_status(), $role );
		}
		$this->assertSame( 'not stored', get_option( 'fair_boilerplate_settings', 'not stored' ) );
	}

	public function test_invalid_values_are_rejected_with_400(): void {
		foreach ( array( array( 'per_page' => 0 ), array( 'per_page' => 101 ), array( 'unknown' => 1 ), array( 'show_stats' => 'maybe' ) ) as $settings ) {
			$response = $this->request( 'administrator', 'POST', $settings );
			$this->assertSame( 400, $response->get_status(), wp_json_encode( $settings ) );
		}
		$this->assertSame( 'not stored', get_option( 'fair_boilerplate_settings', 'not stored' ) );
	}

	public function test_direct_writes_are_sanitized(): void {
		update_option(
			'fair_boilerplate_settings',
			array(
				'per_page' => '500',
				'extra'    => '<script>',
			)
		);
		$this->assertSame(
			array(
				'show_stats' => true,
				'per_page'   => 100,
			),
			get_option( 'fair_boilerplate_settings' )
		);
	}
}
