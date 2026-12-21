<?php
/**
 * Target check (#60): status per target, batches, opt-in schedule, results in the Check. HTTP is faked
 * with pre_http_request; nothing leaves the test.
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Health;
use Wpfair\Redirect\Redirect_Store;
use Wpfair\Redirect\Target_Check;

/**
 * Tests for src/class-target-check.php.
 */
class Test_Target_Check extends WP_UnitTestCase {

	/**
	 * Requests seen by the fake: method and URL.
	 *
	 * @var array<int,array{0: string, 1: string}>
	 */
	private array $requests = array();

	/**
	 * Answers of the fake per URL: status code, or a WP_Error. Per method with 'HEAD:' or 'GET:' first.
	 *
	 * @var array<string,mixed>
	 */
	private array $answers = array();

	public function set_up(): void {
		parent::set_up();
		add_filter( 'pre_http_request', array( $this, 'fake' ), 10, 3 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'fake' ) );
		parent::tear_down();
	}

	/**
	 * Answers a request from $answers.
	 *
	 * @param mixed               $pre  Short-circuit value.
	 * @param array<string,mixed> $args Request arguments.
	 * @param string              $url  URL.
	 * @return array<string,mixed>|WP_Error
	 */
	public function fake( $pre, array $args, string $url ) {
		$this->requests[] = array( $args['method'], $url );
		$this->assertSame( 0, $args['redirection'], 'No redirects are followed.' );
		$this->assertSame( 1024, $args['limit_response_size'], 'The body is never loaded in full.' );
		$answer = $this->answers[ $args['method'] . ':' . $url ] ?? $this->answers[ $url ] ?? 200;
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array(
				'code'    => $answer,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	public function test_the_status_of_a_target(): void {
		$this->answers = array(
			'https://ok.example/'           => 200,
			'https://gone.example/'         => 404,
			'HEAD:https://no-head.example/' => 405,
			'GET:https://no-head.example/'  => 200,
			'https://down.example/'         => new WP_Error( 'http_request_failed', 'timeout' ),
		);
		$this->assertSame( 200, Target_Check::status( 'https://ok.example/' ) );
		$this->assertSame( 404, Target_Check::status( 'https://gone.example/' ) );
		$this->assertSame( 200, Target_Check::status( 'https://no-head.example/' ), 'GET when HEAD is refused.' );
		$this->answers['https://relative.example/x'] = 410;
		$this->assertSame( 410, Target_Check::status( '//relative.example/x' ), 'Protocol-relative targets are asked over HTTPS.' );
		$this->answers['https://moved.example/'] = 301;
		$this->assertSame( 301, Target_Check::status( 'https://moved.example/' ) );
		$this->assertFalse( Target_Check::broken( 301 ), 'A redirect shows the target is alive.' );
		$this->assertSame( Target_Check::NO_ANSWER, Target_Check::status( 'https://down.example/' ) );
		$this->requests = array();
		foreach ( array( 'https://shop.example/$1', 'https://shop.example/*', home_url( '/local' ), 'http://127.0.0.1/admin', 'http://10.0.0.5/', 'http://intranet.localhost/' ) as $target ) {
			$this->assertSame( Target_Check::SKIPPED, Target_Check::status( $target ), $target );
		}
		$this->assertSame( array(), $this->requests, 'Pattern, local and private targets are never requested.' );
		// A domain that does not resolve is dead, not skipped: wp_safe_remote_*() fails, the check says so.
		remove_filter( 'pre_http_request', array( $this, 'fake' ) );
		$this->assertSame( Target_Check::NO_ANSWER, Target_Check::status( 'https://does-not-exist.invalid/' ) );
		add_filter( 'pre_http_request', array( $this, 'fake' ), 10, 3 );
	}

	public function test_which_answers_count_as_broken(): void {
		foreach ( array( Target_Check::NO_ANSWER, 404, 410, 500, 503 ) as $status ) {
			$this->assertTrue( Target_Check::broken( $status ), (string) $status );
		}
		foreach ( array( 0, Target_Check::SKIPPED, 200, 301, 401, 403, 429 ) as $status ) {
			$this->assertFalse( Target_Check::broken( $status ), (string) $status );
		}
	}

	public function test_a_run_checks_due_targets_in_batches_and_reports_what_is_left(): void {
		for ( $i = 1; $i <= 12; $i++ ) {
			Redirect_Store::insert(
				array(
					'source' => "/t$i",
					'target' => "https://t$i.example/",
				)
			);
		}
		Redirect_Store::insert(
			array(
				'source'  => '/off',
				'target'  => 'https://off.example/',
				'enabled' => false,
			)
		);
		Redirect_Store::insert(
			array(
				'source' => '/local',
				'target' => '/somewhere',
			)
		);
		Redirect_Store::insert(
			array(
				'source' => '/relative',
				'target' => '//t13.example/',
			)
		);
		$this->answers = array( 'https://t3.example/' => 404 );
		$since         = gmdate( 'Y-m-d H:i:s' );
		$first         = Target_Check::run( $since );
		$this->assertSame(
			array(
				'checked'   => 10,
				'remaining' => 3,
			),
			$first
		);
		$second = Target_Check::run( $since );
		$this->assertSame(
			array(
				'checked'   => 3,
				'remaining' => 0,
			),
			$second
		);
		$this->assertContains( 'https://t13.example/', array_column( $this->requests, 1 ), 'Protocol-relative targets are checked.' );
		$this->assertNotContains( 'https://off.example/', array_column( $this->requests, 1 ) );
		$rows = array_column( Redirect_Store::query(), null, 'source' );
		$this->assertSame( 404, $rows['/t3']['target_status'] );
		$this->assertSame( 200, $rows['/t1']['target_status'] );
		$this->assertNotNull( $rows['/t1']['target_checked'] );
		$this->assertSame( 0, Target_Check::run( gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ) )['checked'], 'Checked since: nothing is due.' );

		$problems = array_column( Health::problems(), null, 'source' );
		$this->assertSame( 'target_failing', $problems['/t3']['type'] );
		$this->assertStringContainsString( '404', $problems['/t3']['message'] );
		$this->assertArrayNotHasKey( '/t1', $problems );

		// A new target forgets the old answer.
		Redirect_Store::update( $rows['/t3']['id'], array( 'target' => 'https://new.example/' ) );
		$this->assertSame( 0, Redirect_Store::get( $rows['/t3']['id'] )['target_status'] );
		$this->assertNull( Redirect_Store::get( $rows['/t3']['id'] )['target_checked'] );
	}

	public function test_the_weekly_check_is_scheduled_only_while_the_setting_is_on(): void {
		wp_clear_scheduled_hook( Target_Check::EVENT );
		do_action( 'init' );
		$this->assertFalse( wp_next_scheduled( Target_Check::EVENT ), 'Off by default: nothing is sent.' );
		update_option( 'wpfair_redirect_settings', array( 'check_targets' => true ) );
		do_action( 'init' );
		$this->assertNotFalse( wp_next_scheduled( Target_Check::EVENT ) );
		update_option( 'wpfair_redirect_settings', array( 'check_targets' => false ) );
		do_action( 'init' );
		$this->assertFalse( wp_next_scheduled( Target_Check::EVENT ) );
	}

	public function test_turning_the_setting_off_also_stops_a_queued_continuation(): void {
		update_option( 'wpfair_redirect_settings', array( 'check_targets' => true ) );
		wp_schedule_single_event( time() + 300, Target_Check::EVENT . '_more' );
		update_option( 'wpfair_redirect_settings', array( 'check_targets' => false ) );
		do_action( 'init' );
		$this->assertFalse( wp_next_scheduled( Target_Check::EVENT . '_more' ) );
		Redirect_Store::insert(
			array(
				'source' => '/after-opt-out',
				'target' => 'https://after.example/',
			)
		);
		Target_Check::cron();
		$this->assertSame( array(), $this->requests, 'A run that was queued before the opt-out sends nothing.' );
	}

	public function test_no_target_starts_after_the_deadline(): void {
		for ( $i = 1; $i <= 3; $i++ ) {
			Redirect_Store::insert(
				array(
					'source' => "/slow$i",
					'target' => "https://slow$i.example/",
				)
			);
		}
		$result = Target_Check::run( gmdate( 'Y-m-d H:i:s' ), microtime( true ) - 1 );
		$this->assertSame( 1, $result['checked'], 'One target always runs, so a run makes progress.' );
		$this->assertSame( 2, $result['remaining'] );
	}

	public function test_an_answer_for_a_target_that_changed_meanwhile_is_dropped(): void {
		$id = Redirect_Store::insert(
			array(
				'source' => '/edited',
				'target' => 'https://old.example/',
			)
		);
		// The user saves a new target while the request to the old one runs.
		$this->answers = array( 'https://old.example/' => 404 );
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( $id ) {
				Redirect_Store::update( $id, array( 'target' => 'https://new.example/' ) );
				return $pre;
			},
			5
		);
		Target_Check::run( gmdate( 'Y-m-d H:i:s' ) );
		$row = Redirect_Store::get( $id );
		$this->assertSame( 'https://new.example/', $row['target'] );
		$this->assertSame( 0, $row['target_status'], 'The 404 of the old target does not stick to the new one.' );
	}

	public function test_the_route_needs_the_capability_and_runs_a_batch(): void {
		Redirect_Store::insert(
			array(
				'source' => '/route',
				'target' => 'https://route.example/',
			)
		);
		$request = new WP_REST_Request( 'POST', '/wpfair-redirect/v1/health/targets' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, rest_do_request( $request )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $response->get_data()['checked'] );
		$this->assertSame( 0, $response->get_data()['remaining'] );
		// A browser clock ahead of the server cannot keep checked targets due: the server's start is used.
		$next = new WP_REST_Request( 'POST', '/wpfair-redirect/v1/health/targets' );
		$next->set_body_params( array( 'since' => $response->get_data()['since'] ) );
		$this->assertSame( 0, rest_do_request( $next )->get_data()['checked'] );
	}
}
