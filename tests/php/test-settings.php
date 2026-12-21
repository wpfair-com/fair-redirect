<?php
/**
 * Settings through the core REST endpoint /wp/v2/settings: who may read and write, and what is stored.
 *
 * @package Wpfair\Redirect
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
	 * @param array|null $settings Value for wpfair_redirect_settings on POST.
	 * @return WP_REST_Response
	 */
	private function request( string $role, string $method = 'GET', ?array $settings = null ): WP_REST_Response {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		$request = new WP_REST_Request( $method, '/wp/v2/settings' );
		if ( null !== $settings ) {
			$request->set_body_params( array( 'wpfair_redirect_settings' => $settings ) );
		}
		return rest_do_request( $request );
	}

	public function test_admin_reads_the_defaults(): void {
		$response = $this->request( 'administrator' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( wpfair_redirect_settings_defaults(), $response->get_data()['wpfair_redirect_settings'] );
	}

	public function test_an_option_with_a_removed_key_still_reads(): void {
		// Stored as an older version left it: the current sanitizer would drop the key on write.
		remove_all_filters( 'sanitize_option_wpfair_redirect_settings' );
		update_option(
			'wpfair_redirect_settings',
			array(
				'keep_data' => true,
				'log_days'  => 45,
			)
		);
		$settings = $this->request( 'administrator' )->get_data()['wpfair_redirect_settings'];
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
		$this->assertSame( 302, wpfair_redirect_get_settings()['status_code'] );
		$this->assertSame( 90, wpfair_redirect_get_settings()['log_days'] );
		$this->assertTrue( wpfair_redirect_get_settings()['log_404'] );
	}

	public function test_a_partial_save_keeps_the_stored_values_of_the_missing_keys(): void {
		update_option(
			'wpfair_redirect_settings',
			array(
				'status_code' => 302,
				'log_days'    => 45,
				'delete_data' => true,
				'roles'       => array( 'editor' ),
			)
		);
		try {
			// Another client than the page sends only the key it changes (wpfair-com/boilerplate#194).
			$response = $this->request( 'administrator', 'POST', array( 'log_days' => 60 ) );
			$this->assertSame( 200, $response->get_status() );
			$settings = wpfair_redirect_get_settings();
			$this->assertSame( 60, $settings['log_days'] );
			$this->assertSame( 302, $settings['status_code'] );
			$this->assertTrue( $settings['delete_data'] );
			$this->assertSame( array( 'editor' ), $settings['roles'] );
			$this->assertTrue( get_role( 'editor' )->has_cap( 'wpfair_redirect_manage' ) );
			// The same for writes that skip REST.
			update_option( 'wpfair_redirect_settings', array( 'stats' => false ) );
			$this->assertSame( array( 'editor' ), wpfair_redirect_get_settings()['roles'] );
			$this->assertSame( 60, wpfair_redirect_get_settings()['log_days'] );
			$this->assertFalse( wpfair_redirect_get_settings()['stats'] );
		} finally {
			// Roles live in memory past the test's rollback; the defaults take the capability back.
			update_option( 'wpfair_redirect_settings', wpfair_redirect_settings_defaults() );
		}
	}

	public function test_non_admins_get_403_and_nothing_changes(): void {
		foreach ( array( 'editor', 'subscriber' ) as $role ) {
			$response = $this->request( $role, 'POST', array( 'log_days' => 99 ) );
			$this->assertSame( 403, $response->get_status(), $role );
		}
		$this->assertSame( wpfair_redirect_settings_defaults(), get_option( 'wpfair_redirect_settings' ), 'The defaults from the activation stay.' );
	}

	public function test_invalid_values_are_rejected_with_400(): void {
		foreach ( array( array( 'log_days' => 0 ), array( 'status_code' => 200 ), array( 'unknown' => 1 ), array( 'stats' => 'maybe' ), array( 'short_prefix' => 'a b' ) ) as $settings ) {
			$response = $this->request( 'administrator', 'POST', $settings );
			$this->assertSame( 400, $response->get_status(), wp_json_encode( $settings ) );
		}
		$this->assertSame( wpfair_redirect_settings_defaults(), get_option( 'wpfair_redirect_settings' ), 'The defaults from the activation stay.' );
	}

	public function test_direct_writes_are_sanitized(): void {
		update_option(
			'wpfair_redirect_settings',
			array(
				'log_days' => '50000',
				'extra'    => '<script>',
			)
		);
		$stored = get_option( 'wpfair_redirect_settings' );
		$this->assertSame( 3650, $stored['log_days'] );
		$this->assertArrayNotHasKey( 'extra', $stored );
	}

	public function test_roles_get_the_capability_and_administrators_always_keep_it(): void {
		update_option( 'wpfair_redirect_settings', array( 'roles' => array( 'editor' ) ) );
		$this->assertTrue( get_role( 'editor' )->has_cap( 'wpfair_redirect_manage' ) );
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'wpfair_redirect_manage' ) );

		update_option( 'wpfair_redirect_settings', array( 'roles' => array() ) );
		$this->assertFalse( get_role( 'editor' )->has_cap( 'wpfair_redirect_manage' ) );
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'wpfair_redirect_manage' ) );
		$this->assertSame( array(), wpfair_redirect_get_settings()['roles'] );
	}

	/**
	 * The rules wpfair Redirect's own keys carry in the schema (#169), here and below through a write that skips REST.
	 */
	public function test_status_codes_stay_in_their_enum(): void {
		update_option(
			'wpfair_redirect_settings',
			array(
				'status_code' => '410',
				'short_code'  => 410,
			)
		);
		$this->assertSame( 410, wpfair_redirect_get_settings()['status_code'] );
		// Short links only forward: 410 is no code for them.
		$this->assertSame( 307, wpfair_redirect_get_settings()['short_code'] );
	}

	public function test_query_mode_stays_in_its_enum(): void {
		update_option( 'wpfair_redirect_settings', array( 'query_mode' => 'exact' ) );
		$this->assertSame( 'exact', wpfair_redirect_get_settings()['query_mode'] );
		update_option( 'wpfair_redirect_settings', array( 'query_mode' => 'strict' ) );
		$this->assertSame( 'pass', wpfair_redirect_get_settings()['query_mode'] );
	}

	public function test_numbers_stay_in_their_range(): void {
		update_option(
			'wpfair_redirect_settings',
			array(
				'log_max'    => 5,
				'stats_days' => 99999,
				'log_days'   => 'abc',
			)
		);
		$settings = wpfair_redirect_get_settings();
		$this->assertSame( 100, $settings['log_max'] );
		$this->assertSame( 3650, $settings['stats_days'] );
		$this->assertSame( 30, $settings['log_days'] );
	}

	public function test_paths_to_leave_out_keep_their_lines(): void {
		update_option( 'wpfair_redirect_settings', array( 'log_ignore' => "/private\n<b>*.map</b>" ) );
		$this->assertSame( "/private\n*.map", wpfair_redirect_get_settings()['log_ignore'] );
		update_option( 'wpfair_redirect_settings', array( 'log_ignore' => str_repeat( 'a', 10001 ) ) );
		$this->assertSame( 10000, strlen( wpfair_redirect_get_settings()['log_ignore'] ) );
	}

	public function test_the_short_link_prefix_becomes_a_slug(): void {
		update_option( 'wpfair_redirect_settings', array( 'short_prefix' => 'Go Links' ) );
		$this->assertSame( 'go-links', wpfair_redirect_get_settings()['short_prefix'] );
		// Empty keeps the stored prefix.
		update_option( 'wpfair_redirect_settings', array( 'short_prefix' => '' ) );
		$this->assertSame( 'go-links', wpfair_redirect_get_settings()['short_prefix'] );
	}

	public function test_a_protected_prefix_is_refused(): void {
		foreach ( array( 'wp-admin', 'wp-json', 'wp-content', 'wp-includes' ) as $prefix ) {
			update_option( 'wpfair_redirect_settings', array( 'short_prefix' => $prefix ) );
			$this->assertSame( 'go', wpfair_redirect_get_settings()['short_prefix'], $prefix );
		}
		$this->assertStringStartsWith( 'WordPress uses /wp-admin itself', wpfair_redirect_prefix_error( 'wp-admin' ) );
		// Only a part of /wp-content protected: short links under /wp-content/ could still fall into it (#179).
		$only_plugins = static fn() => array( '/wp-content/plugins' );
		add_filter( 'wpfair_redirect_protected_paths', $only_plugins );
		$this->assertStringStartsWith( 'WordPress uses /wp-content itself', wpfair_redirect_prefix_error( 'wp-content' ) );
		$this->assertSame( '', wpfair_redirect_prefix_error( 'wp-admin' ) );
		remove_filter( 'wpfair_redirect_protected_paths', $only_plugins );
	}

	public function test_the_prefix_check_answers_before_saving_and_only_to_administrators(): void {
		self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'shop',
				'post_status' => 'publish',
			)
		);
		$check = function ( string $role, string $prefix ): WP_REST_Response {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$request = new WP_REST_Request( 'GET', '/wpfair-redirect/v1/settings/prefix' );
			$request->set_query_params( array( 'prefix' => $prefix ) );
			return rest_do_request( $request );
		};
		$this->assertStringStartsWith( 'The prefix /shop/ is the URL of a page', $check( 'administrator', 'shop' )->get_data()['message'] );
		$this->assertStringStartsWith( 'WordPress uses /wp-json itself', $check( 'administrator', 'wp-json' )->get_data()['message'] );
		$this->assertSame( '', $check( 'administrator', 'links' )->get_data()['message'] );
		$this->assertSame( 400, $check( 'administrator', 'Not a slug' )->get_status() );
		// The plugin's capability alone is not enough, like for /wp/v2/settings.
		update_option( 'wpfair_redirect_settings', array_merge( wpfair_redirect_get_settings(), array( 'roles' => array( 'editor' ) ) ) );
		$this->assertSame( 403, $check( 'editor', 'shop' )->get_status() );
		$this->assertTrue( current_user_can( 'wpfair_redirect_manage' ) );
		$this->assertSame( 'go', wpfair_redirect_get_settings()['short_prefix'], 'The check stores nothing.' );
	}
}
