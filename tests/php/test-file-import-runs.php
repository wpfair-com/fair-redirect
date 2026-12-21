<?php
/**
 * Each file import has its own run (#112): Undo removes the rows of that file and nothing else.
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Import\Importer;
use Wpfair\Redirect\Redirect_Store;

/**
 * Tests for the run of POST and DELETE wpfair-redirect/v1/import/file.
 */
class Test_File_Import_Runs extends WP_UnitTestCase {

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
	 * Sends a request.
	 *
	 * @param string              $method Method.
	 * @param string              $path   Path below /wpfair-redirect/v1.
	 * @param array<string,mixed> $body   Body.
	 * @param array<string,mixed> $query  Query arguments.
	 */
	private function send( string $method, string $path, array $body = array(), array $query = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/wpfair-redirect/v1' . $path );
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
		$request = new WP_REST_Request( 'POST', '/wpfair-redirect/v1/import/file' );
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

	public function test_the_latest_runs_are_listed_for_undo_after_a_reload(): void {
		$first  = $this->import( array( '/r1', '/r2' ) );
		$second = $this->send(
			'POST',
			'/import/file',
			array(
				'rows' => array(
					array(
						'source' => 'promo',
						'target' => 'https://shop.example/',
						'kind'   => 'short',
					),
				),
			)
		)->get_data();
		Redirect_Store::insert(
			array(
				'source' => '/by-hand',
				'target' => '/new',
			)
		);
		// Runs of the same second would sort by their random part; make the order certain.
		global $wpdb;
		$wpdb->update( Redirect_Store::table(), array( 'origin' => 'import-file:20261201090000-zzzz' ), array( 'origin' => 'import-file:' . $second['run'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( Redirect_Store::table(), array( 'origin' => 'import-file:20261130090000-aaaa' ), array( 'origin' => 'import-file:' . $first['run'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$runs = $this->send( 'GET', '/import/file' )->get_data()['runs'];
		$this->assertSame(
			array(
				array(
					'run'      => '20261201090000-zzzz',
					'redirect' => 0,
					'short'    => 1,
				),
				array(
					'run'      => '20261130090000-aaaa',
					'redirect' => 2,
					'short'    => 0,
				),
			),
			$runs,
			'Newest first, manual rows left out.'
		);
		$this->assertCount( 1, Redirect_Store::file_runs( 1 ) );
		// Only for users who manage redirects.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->send( 'GET', '/import/file' )->get_status() );
	}

	public function test_skipped_rows_name_their_row_of_the_file(): void {
		$result = $this->send(
			'POST',
			'/import/file',
			array(
				'dry_run' => true,
				'rows'    => array(
					array(
						'source' => '/fine',
						'target' => '/new',
						'_row'   => '2',
					),
					array(
						'source' => '',
						'target' => '/new',
						'_row'   => '3',
					),
					array(
						'source' => '/bad-target',
						'target' => 'ftp://example.com/',
						'_row'   => '4',
					),
				),
			)
		)->get_data();
		$this->assertSame( 2, $result['skipped'] );
		$this->assertSame( array( 3, 4 ), array_column( $result['examples'], 'row' ) );
		$this->assertSame( array( '', '/bad-target' ), array_column( $result['examples'], 'source' ) );
	}
}
