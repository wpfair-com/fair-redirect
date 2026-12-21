<?php
/**
 * Import offer after activation: only with data, only for the capability, only on the Plugins screen,
 * gone after dismiss and after import.
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Onboarding;
use Wpfair\Redirect\Redirect_Store;

/**
 * Tests for src/class-onboarding.php.
 */
class Test_Onboarding extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Redirect_Store::rebuild();
		wpfair_redirect_grant_capability();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'plugins' );
	}

	public function tear_down(): void {
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Output of the notice hook.
	 */
	private function notice(): string {
		ob_start();
		Onboarding::notice();
		return (string) ob_get_clean();
	}

	public function test_no_notice_when_nothing_is_found(): void {
		Onboarding::activated();
		Onboarding::detect();
		$this->assertSame( '', $this->notice() );
		$this->assertTrue( Onboarding::state()['done'] );
	}

	public function test_notice_lists_the_plugin_and_its_redirects(): void {
		update_option(
			'301_redirects',
			array(
				'/a' => '/b',
				'/c' => '/d',
			)
		);
		Onboarding::activated();
		Onboarding::detect();
		$html = $this->notice();
		$this->assertStringContainsString( 'Simple 301 Redirects: 2 redirects', $html );
		// Any attribute order: the WordPress beta prints them differently (#170).
		$this->assertMatchesRegularExpression( '/<input(?=[^>]*\\bname="action")(?=[^>]*\\bvalue="wpfair_redirect_onboarding")[^>]*>/', $html );
		$this->assertStringContainsString( 'Import redirects', $html );
		// One action (#223): one button; checking first is a link, the X closes it for good and says so.
		$this->assertSame( 1, substr_count( $html, 'class="button' ) );
		$this->assertStringNotContainsString( 'Not now', $html );
		$this->assertStringNotContainsString( 'Check first', $html );
		$this->assertMatchesRegularExpression( '/<a(?=[^>]*\bhref="[^"]*tab=tools#import-from-plugins")[^>]*>Import from plugins<\/a>/', $html );
		$this->assertStringContainsString( 'Once closed, this notice does not come back.', $html );
		$this->assertMatchesRegularExpression( '/<button(?=[^>]*\bclass="notice-dismiss")(?=[^>]*\bname="do")(?=[^>]*\bvalue="dismiss")[^>]*>/', $html );
		$this->assertStringContainsString( 'Close this notice for good', $html );
		$this->assertStringContainsString( 'is-dismissible', $html );
	}

	public function test_the_result_has_plural_forms(): void {
		$one = Onboarding::result_markup(
			array(
				'created' => 1,
				'exists'  => 1,
				'skipped' => 0,
				'reasons' => array(),
			)
		);
		$this->assertStringContainsString( 'wpfair Redirect imported 1 redirect. 1 redirect already existed and was skipped.', $one );
		$many = Onboarding::result_markup(
			array(
				'created' => 6,
				'exists'  => 0,
				'skipped' => 0,
				'reasons' => array(),
			)
		);
		$this->assertStringContainsString( 'wpfair Redirect imported 6 redirects. The other plugin', $many );
		$this->assertStringNotContainsString( 'already existed', $many );
	}

	public function test_only_for_the_capability_and_only_on_the_plugins_screen(): void {
		update_option( '301_redirects', array( '/a' => '/b' ) );
		Onboarding::activated();
		Onboarding::detect();
		set_current_screen( 'dashboard' );
		$this->assertSame( '', $this->notice() );
		set_current_screen( 'plugins' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', $this->notice() );
	}

	public function test_import_from_the_notice_and_it_is_gone(): void {
		update_option(
			'301_redirects',
			array(
				'/a' => '/b',
				'/c' => '/d',
			)
		);
		Onboarding::activated();
		Onboarding::detect();
		update_option(
			'301_redirects',
			array(
				'/a'    => '/b',
				'/c'    => '/d',
				'/same' => '/same',
			)
		);
		$result = Onboarding::import();
		$this->assertSame( 2, $result['created'] );
		$this->assertSame( 1, $result['skipped'] );
		$html = Onboarding::result_markup( $result );
		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'would loop', $html );
		$this->assertSame( 2, Redirect_Store::count( array( 'origin' => 'import:simple-301-redirects' ) ) );
		update_option( Onboarding::OPTION, array( 'done' => true ) );
		$this->assertSame( '', $this->notice() );
	}

	public function test_a_dismissed_notice_does_not_come_back_on_reactivation(): void {
		update_option( '301_redirects', array( '/a' => '/b' ) );
		update_option( Onboarding::OPTION, array( 'done' => true ) );
		Onboarding::activated();
		Onboarding::detect();
		$this->assertSame( '', $this->notice() );
	}
}
