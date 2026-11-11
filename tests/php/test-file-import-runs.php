<?php
/**
 * Each file import has its own run (#112): Undo removes the rows of that file and nothing else.
 *
 * @package Fair\Redirect
 */

use Fair\Redirect\Import\Importer;
use Fair\Redirect\Redirect_Store;

/**
 * Tests for the run of POST and DELETE fair-redirect/v1/import/file.
 */
class Test_File_Import_Runs extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the REST test pattern of WordPress core.
		do_action( 'rest_api_init', $wp_rest_server );
		fair_redirect_grant_capability();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Redirect_Store::rebuild();
	}

	/**
	 * Sends a request.
	 *
	 * @param string              $method Method.
	 * @param string              $path   Path below /fair-redirect/v1.
	 * @param array<string,mixed> $body   Body.
	 * @param array<string,mixed> $query  Query arguments.
	 */
	private function send( string $method, string $path, array $body = array(), array $query = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/fair-redirect/v1' . $path );
		$request->set_query_params( $query );
		if ( $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_do_request( $request );
	}

	/**
	 * Imports rows in one batch, with a run or without.
	 *
	 * @param string[] $sources Sources.
	 * @param string   $run     Run of an earlier batch.
	 * @return array<string,mixed>
	 */
	private function import( array $sources, string $run = '' ): array {
		$rows = array_map(
			static fn( $source ) => array(
				'source' => $source,
				'target' => '/new',
			),
			$sources
		);
		return $this->send( 'POST', '/import/file', array( 'rows' => $rows ) + ( $run ? array( 'run' => $run ) : array() ) )->get_data();
	}

	public function test_undo_removes_exactly_the_rows_of_one_file(): void {
		$first = $this->import( array( '/a', '/b' ) );
		$this->assertMatchesRegularExpression( '/' . Importer::RUN_PATTERN . '/', $first['run'] );
		// A second batch of the same file sends the run back and shares it.
		$this->import( array( '/c' ), $first['run'] );
		$second = $this->import( array( '/d' ) );
		$this->assertNotSame( $first['run'], $second['run'] );

		$origins = array_column( Redirect_Store::query( array( 'per_page' => 0 ) ), 'origin', 'source' );
		$this->assertSame( 'import-file:' . $first['run'], $origins['/a'] );
		$this->assertSame( 'import-file:' . $first['run'], $origins['/c'] );

		$deleted = $this->send( 'DELETE', '/import/file', array(), array( 'run' => $first['run'] ) )->get_data()['deleted'];
		$this->assertSame( 3, $deleted );
		$this->assertSame( array( '/d' ), array_column( Redirect_Store::query( array( 'per_page' => 0 ) ), 'source' ), 'The earlier file import stays.' );
	}

	public function test_a_dry_run_has_no_run_and_a_made_up_run_is_refused(): void {
		$request = new WP_REST_Request( 'POST', '/fair-redirect/v1/import/file' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'rows'    => array(
						array(
							'source' => '/x',
							'target' => '/y',
						),
					),
					'dry_run' => true,
				)
			)
		);
		$this->assertArrayNotHasKey( 'run', rest_do_request( $request )->get_data() );
		$this->assertSame( 400, $this->send( 'DELETE', '/import/file', array(), array( 'run' => '%' ) )->get_status() );
	}

	public function test_without_a_run_undo_keeps_to_imports_from_before_runs(): void {
		Importer::items(
			array(
				array(
					'source' => '/old-import',
					'target' => '/new',
				),
			),
			'import-file',
			0,
			1,
			false,
			1
		);
		$this->import( array( '/new-import' ) );
		$this->assertSame( 1, $this->send( 'DELETE', '/import/file' )->get_data()['deleted'] );
		$this->assertSame( array( '/new-import' ), array_column( Redirect_Store::query( array( 'per_page' => 0 ) ), 'source' ) );
	}
}
