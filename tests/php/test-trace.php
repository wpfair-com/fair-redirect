<?php
/**
 * Redirect trace: on for a limited time, origin of a redirect, masked secrets, size limit, cleanup, and
 * access only with the capability.
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Trace;

/**
 * Tests for src/class-trace.php and src/rest/class-trace-controller.php.
 */
class Test_Trace extends WP_UnitTestCase {

	public function test_the_trace_runs_for_the_chosen_time_and_ends_by_itself(): void {
		$this->assertFalse( Trace::active() );
		Trace::start( 15 );
		$this->assertTrue( Trace::active() );
		$this->assertEqualsWithDelta( time() + 15 * MINUTE_IN_SECONDS, Trace::state()['until'], 2 );
		update_option(
			Trace::OPTION,
			array(
				'until'   => time() - 1,
				'started' => time() - 900,
				'by'      => 1,
			)
		);
		$this->assertFalse( Trace::active() );
		Trace::start( 999 );
		$this->assertEqualsWithDelta( time() + 30 * MINUTE_IN_SECONDS, Trace::state()['until'], 2, 'Unknown durations fall back to 30 minutes.' );
		Trace::stop();
		$this->assertFalse( Trace::active() );
	}

	public function test_the_origin_is_the_code_that_called_wp_redirect(): void {
		$frames = array(
			array( 'function' => 'apply_filters' ),
			array(
				'function' => 'wp_redirect',
				'file'     => WP_PLUGIN_DIR . '/other-plugin/src/class-router.php',
				'line'     => 42,
			),
			array(
				'function' => 'maybe_redirect',
				'class'    => 'Other\\Router',
				'type'     => '->',
				'file'     => WP_PLUGIN_DIR . '/other-plugin/other-plugin.php',
				'line'     => 7,
			),
		);
		$result = Trace::origin( $frames );
		$this->assertSame( 'plugin', $result['origin']['type'] );
		$this->assertSame( 'other-plugin', $result['origin']['slug'] );
		$this->assertSame( 42, $result['origin']['line'] );
		$this->assertSame( 'Other\\Router->maybe_redirect', $result['origin']['function'] );
		$this->assertStringNotContainsString( ABSPATH, implode( "\n", $result['frames'] ), 'No server paths.' );
	}

	public function test_core_themes_and_the_plugin_itself_are_told_apart(): void {
		$this->assertSame( 'core', Trace::owner( ABSPATH . WPINC . '/canonical.php' )['type'] );
		$this->assertSame( 'theme', Trace::owner( get_theme_root() . '/twentytwentyfive/functions.php' )['type'] );
		$this->assertSame( 'wpfair-redirect', Trace::owner( dirname( WPFAIR_REDIRECT_FILE ) . '/src/class-redirector.php' )['type'] );
	}

	/**
	 * URL with a credential and what may be stored of it.
	 *
	 * @return array<string,array{0: string, 1: string}>
	 */
	public static function secrets(): array {
		return array(
			'reset link'         => array( 'https://example.org/wp-login.php?action=rp&key=abc123&login=bob', 'https://example.org/wp-login.php?action=rp&key=***&login=***' ),
			'fragment token'     => array( 'https://example.org/cb#access_token=DEMO&x=1', 'https://example.org/cb' ),
			'password in URL'    => array( 'https://user:secret@example.org/a', 'https://example.org/a' ),
			'nested return URL'  => array( '/wp-login.php?redirect_to=' . rawurlencode( 'https://example.org/x?token=DEMO&a=1' ), '/wp-login.php?redirect_to=' . rawurlencode( 'https://example.org/x?token=***&a=1' ) ),
			'names inside'       => array( '/a?new_password=x&auth_code=y&pass1=z&user_email=q&oauth_verifier=v&PHPSESSID=s', '/a?new_password=***&auth_code=***&pass1=***&user_email=***&oauth_verifier=***&PHPSESSID=***' ),
			'array names'        => array( '/a?key%5B%5D=x', '/a?key%5B%5D=***' ),
			'long random value'  => array( '/a?x=eyJhbGciOiJIUzI1NiJ9abcdefghijkl', '/a?x=***' ),
			'harmless stays'     => array( '/a?page=2&reauth=1', '/a?page=2&reauth=***' ),
			'path without query' => array( '/plain', '/plain' ),
		);
	}

	/**
	 * Every way a credential travels in a URL is masked.
	 *
	 * @dataProvider secrets
	 *
	 * @param string $url      URL.
	 * @param string $expected Stored form.
	 */
	public function test_secrets_are_masked( string $url, string $expected ): void {
		$this->assertSame( $expected, Trace::mask( $url ) );
	}

	public function test_long_urls_are_shortened(): void {
		$this->assertLessThanOrEqual( Trace::URL_LENGTH + 3, strlen( Trace::mask( '/' . str_repeat( 'a', 9000 ) ) ) );
	}

	public function test_a_recorded_redirect_is_stored_without_secrets_and_the_log_is_capped(): void {
		Trace::start( 15 );
		$_SERVER['REQUEST_URI'] = '/start?token=secret';
		Trace::record( 'Some Plugin', 302, 'https://example.org/target?code=abc' );
		$entry = Trace::entries()[0];
		$this->assertSame( 302, $entry['code'] );
		$this->assertSame( 'Some Plugin', $entry['by'] );
		$this->assertStringContainsString( 'token=***', $entry['url'] );
		$this->assertStringContainsString( 'code=***', $entry['target'] );
		$this->assertArrayNotHasKey( 'ip', $entry );
		for ( $i = 0; $i < Trace::MAX + 5; $i++ ) {
			Trace::record( false, 301, '/x' );
		}
		$this->assertCount( Trace::MAX, Trace::entries() );
		Trace::stop();
		Trace::clear();
		$_SERVER['REQUEST_URI'] = '/';
	}

	public function test_parallel_entries_are_all_kept(): void {
		Trace::clear();
		// Two requests that both read before either writes lost one entry with an option; rows do not.
		Trace::record( false, 301, '/one' );
		Trace::record( false, 302, '/two' );
		$this->assertSame( array( '/two', '/one' ), array_column( Trace::entries(), 'target' ) );
		Trace::clear();
	}

	public function test_old_entries_and_an_ended_trace_are_cleaned_up(): void {
		global $wpdb;
		Trace::clear();
		Trace::record( false, 301, '/new' );
		Trace::record( false, 301, '/old' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test data.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET created = %s ORDER BY id DESC LIMIT 1', wpfair_redirect_tables()['trace'], gmdate( 'Y-m-d H:i:s', time() - 8 * DAY_IN_SECONDS ) ) );
		update_option( Trace::OPTION, array( 'until' => time() - 10 ) );
		Trace::prune();
		$this->assertCount( 1, Trace::entries() );
		$this->assertSame( '/new', Trace::entries()[0]['target'] );
		$this->assertSame( array( 'until' => 0 ), get_option( Trace::OPTION ), 'The state of the ended trace is "off", the option stays (#195).' );
	}

	public function test_only_users_with_the_capability_reach_the_trace(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the REST test pattern of WordPress core.
		do_action( 'rest_api_init', $wp_rest_server );
		wpfair_redirect_grant_capability();
		get_role( 'editor' )->add_cap( 'wpfair_redirect_manage' );
		foreach ( array( 'GET', 'POST', 'DELETE' ) as $method ) {
			wp_set_current_user( 0 );
			$this->assertSame( 401, rest_do_request( new WP_REST_Request( $method, '/wpfair-redirect/v1/trace' ) )->get_status(), $method );
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
			$this->assertSame( 403, rest_do_request( new WP_REST_Request( $method, '/wpfair-redirect/v1/trace' ) )->get_status(), 'An editor who may manage redirects still cannot trace: ' . $method );
		}
		get_role( 'editor' )->remove_cap( 'wpfair_redirect_manage' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$start = new WP_REST_Request( 'POST', '/wpfair-redirect/v1/trace' );
		$start->set_param( 'minutes', 60 );
		$this->assertTrue( rest_do_request( $start )->get_data()['active'] );
		$this->assertFalse( rest_do_request( new WP_REST_Request( 'DELETE', '/wpfair-redirect/v1/trace' ) )->get_data()['active'] );
	}
}
