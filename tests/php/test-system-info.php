<?php
/**
 * System information for support (src/system-info.php).
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Error_Store;
use Wpfair\Redirect\Redirect_Store;

/**
 * Tests for the system information.
 */
class Test_System_Info extends WP_UnitTestCase {

	public function test_lists_versions_and_settings(): void {
		$info = wpfair_redirect_system_info();
		$this->assertSame( PHP_VERSION, $info['PHP'] );
		$this->assertSame( get_bloginfo( 'version' ), $info['WordPress'] );
		$this->assertMatchesRegularExpression( '/^wpfair Redirect \d+\.\d+\.\d+/', $info['Plugin'] );
		$this->assertStringContainsString( 'PHP: ' . PHP_VERSION . "\n", wpfair_redirect_system_info_text() );
	}

	public function test_shows_switches_numbers_and_choices_but_no_free_text(): void {
		$settings = wpfair_redirect_get_settings();
		$support  = wpfair_redirect_settings_for_support(
			array_merge(
				$settings,
				array(
					'log_ignore'   => "/private\n*.map",
					'short_prefix' => 'go',
				)
			)
		);
		$this->assertSame( $settings['log_404'], $support['log_404'] );
		$this->assertSame( $settings['log_days'], $support['log_days'] );
		$this->assertSame( $settings['status_code'], $support['status_code'] );
		$this->assertSame( $settings['query_mode'], $support['query_mode'] );
		$this->assertSame( 'set', $support['log_ignore'] );
		$this->assertSame( 'set', $support['short_prefix'] );
		// Roles are a list from an enum since #97: shown as they are.
		$this->assertSame( $settings['roles'], $support['roles'] );
		$this->assertSame( array( 'editor' ), wpfair_redirect_settings_for_support( array( 'roles' => array( 'editor' ) ) )['roles'] );
		$this->assertSame( 'empty', wpfair_redirect_settings_for_support( array( 'log_ignore' => '' ) )['log_ignore'] );
	}

	public function test_counts_the_plugins_data_and_background_jobs(): void {
		$before = wpfair_redirect_system_info();
		Redirect_Store::insert(
			array(
				'source' => '/old',
				'target' => '/new',
			)
		);
		Redirect_Store::insert(
			array(
				'source' => '/go/partner',
				'kind'   => 'short',
				'target' => 'https://example.com/',
			)
		);
		Error_Store::record( '/missing' );
		$info = wpfair_redirect_system_info();
		$this->assertSame( (string) ( $before['Redirects'] + 1 ), $info['Redirects'] );
		$this->assertSame( (string) ( $before['Short links'] + 1 ), $info['Short links'] );
		// Rows per table of wpfair_redirect_tables() (boilerplate #158), in the order of the list.
		$rows = static function ( string $line ): array {
			preg_match_all( '/(\w+): (\d+)/', $line, $found );
			return array_combine( $found[1], array_map( 'intval', $found[2] ) );
		};
		$this->assertSame( array_keys( wpfair_redirect_tables() ), array_keys( $rows( $info['Table rows'] ) ) );
		$this->assertSame( $rows( $before['Table rows'] )['redirects'] + 2, $rows( $info['Table rows'] )['redirects'] );
		$this->assertSame( $rows( $before['Table rows'] )['errors'] + 1, $rows( $info['Table rows'] )['errors'] );
		$this->assertStringStartsWith( 'idle', $info['Link scan'] );
		$this->assertSame( 'off', $info['Trace'] );

		wp_clear_scheduled_hook( 'wpfair_redirect_daily' );
		$this->assertSame( 'off', wpfair_redirect_system_info()['Daily cleanup'] );
		wp_schedule_event( 1893456000, 'daily', 'wpfair_redirect_daily' );
		$this->assertSame( 'next 2030-01-01 00:00 UTC', wpfair_redirect_system_info()['Daily cleanup'] );
		wp_clear_scheduled_hook( 'wpfair_redirect_daily' );
	}

	public function test_a_refused_lookup_is_unavailable_never_a_wrong_count(): void {
		global $wpdb;
		$wpdb->suppress_errors( true );
		foreach ( array( 'SELECT COUNT', 'SHOW TABLES' ) as $start ) {
			$break = static fn( $query ) => str_starts_with( $query, $start ) ? 'SELECT * FROM wpfair_redirect_missing_table' : $query;
			add_filter( 'query', $break );
			try {
				$this->assertStringStartsWith( 'redirects: unavailable, errors: unavailable', wpfair_redirect_system_info()['Table rows'], $start );
			} finally {
				remove_filter( 'query', $break );
			}
		}
		$wpdb->suppress_errors( false );
	}

	/**
	 * Runs only in a multisite run (WP_MULTISITE=1); CI runs single site.
	 */
	public function test_lists_network_active_plugins_on_multisite(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Single site run.' );
		}
		update_site_option( 'active_sitewide_plugins', array( 'hello.php' => time() ) );
		$this->assertStringContainsString( 'Hello Dolly', wpfair_redirect_system_info()['Active plugins'] );
	}

	public function test_lines_reach_site_health(): void {
		$fields = apply_filters( 'debug_information', array() )['wpfair-redirect']['fields'];
		$this->assertArrayHasKey( 'schema_version', $fields );
		$this->assertArrayHasKey( 'settings', $fields );
		$this->assertArrayHasKey( 'redirects', $fields );
		$this->assertArrayHasKey( 'table_rows', $fields );
		// Core's own sections already list PHP and the plugins.
		$this->assertArrayNotHasKey( 'php', $fields );
	}

	public function test_plugins_add_lines_through_the_filter(): void {
		$add  = static fn( array $lines ) => $lines + array(
			'Rows'   => 42,
			'Counts' => array( 1, 2 ),
		);
		add_filter( 'wpfair_redirect_system_info', $add );
		$info = wpfair_redirect_system_info();
		$this->assertSame( '42', $info['Rows'] );
		$this->assertSame( '[1,2]', $info['Counts'] );
		remove_filter( 'wpfair_redirect_system_info', $add );
	}

	public function test_only_administrators_read_it_through_rest(): void {
		$get = static fn() => rest_do_request( new WP_REST_Request( 'GET', '/wpfair-redirect/v1/system-info' ) );
		$this->assertSame( 401, $get()->get_status() );
		// An editor who may manage redirects still cannot read it: it lists other plugins and the settings.
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_user_by( 'id', $editor )->add_cap( 'wpfair_redirect_manage' );
		wp_set_current_user( $editor );
		$this->assertSame( 403, $get()->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$response = $get();
		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( 'Redirects: ', $response->get_data()['text'] );
	}

	public function test_admin_pages_do_not_build_it(): void {
		$filter = 'script_module_data_wpfair-redirect-wp-admin';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertArrayNotHasKey( 'systemInfo', apply_filters( $filter, array() ) );
	}
}
