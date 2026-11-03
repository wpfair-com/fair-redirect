<?php
/**
 * Redirect trace: on for a limited time, origin of a redirect, masked secrets, size limit, cleanup, and
 * access only with the capability.
 *
 * @package Fair\Redirect
 */

use Fair\Redirect\Trace;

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
		$this->assertSame( 'fair-redirect', Trace::owner( dirname( FAIR_REDIRECT_FILE ) . '/src/class-redirector.php' )['type'] );
	}

	public function test_secrets_in_query_strings_are_masked(): void {
		$this->assertSame(
			'https://example.org/wp-login.php?action=rp&key=***&login=bob&_wpnonce=***#x',
			Trace::mask( 'https://example.org/wp-login.php?action=rp&key=abc123&login=bob&_wpnonce=f00#x' )
		);
		$this->assertSame( '/plain', Trace::mask( '/plain' ) );
		$this->assertSame( '/wp-login.php?reauth=1&access_token=***&email=***', Trace::mask( '/wp-login.php?reauth=1&access_token=x&email=a%40b.c' ) );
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

	public function test_old_entries_and_an_ended_trace_are_cleaned_up(): void {
		update_option(
			Trace::LOG,
			array(
				array( 'time' => gmdate( 'Y-m-d\TH:i:s\Z' ) ),
				array( 'time' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 8 * DAY_IN_SECONDS ) ),
			)
		);
		update_option( Trace::OPTION, array( 'until' => time() - 10 ) );
		Trace::prune();
		$this->assertCount( 1, Trace::entries() );
		$this->assertFalse( get_option( Trace::OPTION ) );
	}

	public function test_only_users_with_the_capability_reach_the_trace(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the REST test pattern of WordPress core.
		do_action( 'rest_api_init', $wp_rest_server );
		fair_redirect_grant_capability();
		foreach ( array( 'GET', 'POST', 'DELETE' ) as $method ) {
			wp_set_current_user( 0 );
			$this->assertSame( 401, rest_do_request( new WP_REST_Request( $method, '/fair-redirect/v1/trace' ) )->get_status(), $method );
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
			$this->assertSame( 403, rest_do_request( new WP_REST_Request( $method, '/fair-redirect/v1/trace' ) )->get_status(), $method );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$start = new WP_REST_Request( 'POST', '/fair-redirect/v1/trace' );
		$start->set_param( 'minutes', 60 );
		$this->assertTrue( rest_do_request( $start )->get_data()['active'] );
		$this->assertFalse( rest_do_request( new WP_REST_Request( 'DELETE', '/fair-redirect/v1/trace' ) )->get_data()['active'] );
	}
}
