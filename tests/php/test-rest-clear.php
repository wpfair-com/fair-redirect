<?php
/**
 * REST routes that delete a whole table: DELETE 404s and DELETE stats need all=true (#115).
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Error_Log;
use Wpfair\Redirect\Error_Store;
use Wpfair\Redirect\Health;
use Wpfair\Redirect\Redirect_Store;

/**
 * Tests for the clear routes in src/rest/class-errors-controller.php and src/rest/class-tools-controller.php.
 */
class Test_Rest_Clear extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the REST test pattern of WordPress core.
		do_action( 'rest_api_init', $wp_rest_server );
		wpfair_redirect_grant_capability();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Redirect_Store::rebuild();
	}

	/**
	 * Sends a DELETE request.
	 *
	 * @param string              $path  Path below /wpfair-redirect/v1.
	 * @param array<string,mixed> $query Query arguments.
	 */
	private function delete( string $path, array $query = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'DELETE', '/wpfair-redirect/v1' . $path );
		$request->set_query_params( $query );
		return rest_do_request( $request );
	}

	/**
	 * Logs two 404s, one of them ignored.
	 */
	private function log_two(): void {
		$context = array_merge( Health::visitor(), array( 'agent' => 'Mozilla/5.0 (Macintosh)' ) );
		Error_Log::log( '/gone-a', $context );
		Error_Log::log( '/gone-b', $context );
		$ignored = Error_Store::query( array( 'search' => 'gone-b' ) )[0];
		Error_Store::set_status( array( (int) $ignored['id'] ), 'ignored' );
	}

	public function test_clearing_the_404_log_without_all_deletes_nothing(): void {
		$this->log_two();
		// `DELETE 404s/` with an empty ID: rest_api_loaded() drops the trailing slash, so it lands on this route.
		$response = $this->delete( untrailingslashit( '/404s/' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'wpfair_redirect_clear_needs_all', $response->get_data()['code'] );
		$this->assertSame( 400, $this->delete( '/404s', array( 'all' => 'false' ) )->get_status() );
		$this->assertSame( 2, Error_Store::count() );
	}

	public function test_all_true_clears_the_log_and_a_status_clears_only_that_status(): void {
		$this->log_two();
		$response = $this->delete( '/404s', array( 'status' => 'ignored' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $response->get_data()['deleted'] );
		$this->assertSame( 1, Error_Store::count() );

		$response = $this->delete( '/404s', array( 'all' => 'true' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $response->get_data()['deleted'] );
		$this->assertSame( 0, Error_Store::count() );
	}

	public function test_deleting_the_statistics_needs_all(): void {
		global $wpdb;
		$id = Redirect_Store::insert(
			array(
				'source' => '/counted',
				'target' => '/new',
			)
		);
		$this->assertIsInt( $id );
		$table = Redirect_Store::table();
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = 5 WHERE id = %d', $table, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$hits = static fn() => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT hits FROM %i WHERE id = %d', $table, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$response = $this->delete( '/stats' );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'wpfair_redirect_clear_needs_all', $response->get_data()['code'] );
		$this->assertSame( 5, $hits() );

		try {
			$this->assertSame( 200, $this->delete( '/stats', array( 'all' => 'true' ) )->get_status() );
			$this->assertSame( 0, $hits() );
		} finally {
			// TRUNCATE committed the test transaction; remove the row for the next tests.
			Redirect_Store::delete( array( $id ) );
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test cleanup.
		}
	}
}
