<?php
/**
 * REST route wpfair-redirect/v1/redirects: permissions, validation, CRUD and batch.
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Redirect_Store;

/**
 * Tests for src/rest/class-redirects-controller.php.
 */
class Test_Rest_Redirects extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the REST test pattern of WordPress core.
		do_action( 'rest_api_init', $wp_rest_server );
		wpfair_redirect_grant_capability();
	}

	/**
	 * Sends a request as a user with the given role.
	 *
	 * @param string              $role   Role or '' for anonymous.
	 * @param string              $method Method.
	 * @param string              $path   Path below /wpfair-redirect/v1.
	 * @param array<string,mixed> $body   Body.
	 */
	private function request( string $role, string $method, string $path, array $body = array() ): WP_REST_Response {
		wp_set_current_user( $role ? self::factory()->user->create( array( 'role' => $role ) ) : 0 );
		$request = new WP_REST_Request( $method, '/wpfair-redirect/v1' . $path );
		if ( $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( $body ) );
		}
		return rest_do_request( $request );
	}

	public function test_anonymous_and_editors_are_refused(): void {
		$this->assertSame( 401, $this->request( '', 'GET', '/redirects' )->get_status() );
		$this->assertSame( 403, $this->request( 'editor', 'GET', '/redirects' )->get_status() );
		$this->assertSame(
			403,
			$this->request(
				'editor',
				'POST',
				'/redirects',
				array(
					'source' => '/a',
					'target' => '/b',
				)
			)->get_status()
		);
	}

	public function test_an_editor_with_the_capability_may_manage_redirects(): void {
		get_role( 'editor' )->add_cap( 'wpfair_redirect_manage' );
		$this->assertSame( 200, $this->request( 'editor', 'GET', '/redirects' )->get_status() );
		get_role( 'editor' )->remove_cap( 'wpfair_redirect_manage' );
	}

	public function test_create_list_update_delete(): void {
		$created = $this->request(
			'administrator',
			'POST',
			'/redirects',
			array(
				'source' => '/old',
				'target' => '/new',
			)
		);
		$this->assertSame( 201, $created->get_status() );
		$id = $created->get_data()['id'];
		$this->assertSame( home_url( '/new' ), $created->get_data()['target_url'] );

		$list = $this->request( 'administrator', 'GET', '/redirects' );
		$this->assertSame( '1', (string) $list->get_headers()['X-WP-Total'] );

		$updated = $this->request( 'administrator', 'PUT', "/redirects/$id", array( 'status_code' => 308 ) );
		$this->assertSame( 308, $updated->get_data()['status_code'] );
		$this->assertSame( '/old', $updated->get_data()['source'] );

		$deleted = $this->request( 'administrator', 'DELETE', "/redirects/$id" );
		$this->assertTrue( $deleted->get_data()['deleted'] );
		$this->assertSame( 404, $this->request( 'administrator', 'GET', "/redirects/$id" )->get_status() );
	}

	public function test_validation_errors_say_what_to_do(): void {
		$response = $this->request(
			'administrator',
			'POST',
			'/redirects',
			array(
				'source' => '/a',
				'target' => '',
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertStringContainsString( 'Enter a URL', $response->get_data()['message'] );

		$bad_code = $this->request(
			'administrator',
			'POST',
			'/redirects',
			array(
				'source'      => '/a',
				'target'      => '/b',
				'status_code' => 304,
			)
		);
		$this->assertSame( 400, $bad_code->get_status() );
	}

	public function test_duplicate_source_is_refused_with_409(): void {
		$body = array(
			'source' => '/dupe',
			'target' => '/x',
		);
		$this->request( 'administrator', 'POST', '/redirects', $body );
		$this->assertSame( 409, $this->request( 'administrator', 'POST', '/redirects', $body )->get_status() );
	}

	public function test_batch_disable_and_delete(): void {
		$a        = Redirect_Store::insert(
			array(
				'source' => '/a',
				'target' => '/x',
			)
		);
		$b        = Redirect_Store::insert(
			array(
				'source' => '/b',
				'target' => '/x',
			)
		);
		$response = $this->request(
			'administrator',
			'POST',
			'/redirects/batch',
			array(
				'action' => 'disable',
				'ids'    => array( $a, $b ),
			)
		);
		$this->assertSame( 2, $response->get_data()['changed'] );
		$this->assertFalse( Redirect_Store::get( $a )['enabled'] );

		$this->request(
			'administrator',
			'POST',
			'/redirects/batch',
			array(
				'action' => 'delete',
				'ids'    => array( $a ),
			)
		);
		$this->assertNull( Redirect_Store::get( $a ) );
		$this->assertNotNull( Redirect_Store::get( $b ) );
	}

	public function test_an_exact_source_comes_with_a_url_to_try_it(): void {
		$sources = array(
			'/kaffee-größe'      => home_url( '/kaffee-gr%C3%B6%C3%9Fe' ),
			'/with space/'       => home_url( '/with%20space/' ),
			'/percent%25literal' => home_url( '/percent%25literal' ),
			'/search?q=coffee'   => home_url( '/search' ) . '?q=coffee',
		);
		foreach ( $sources as $source => $url ) {
			$id = Wpfair\Redirect\Redirect_Store::insert(
				array(
					'source' => $source,
					'target' => '/new',
				)
			);
			$this->assertSame( $url, $this->request( 'administrator', 'GET', "/redirects/$id" )->get_data()['source_url'], $source );
		}
		$pattern = Wpfair\Redirect\Redirect_Store::insert(
			array(
				'source'     => '/blog/*',
				'target'     => '/news/*',
				'match_type' => 'wildcard',
			)
		);
		$this->assertSame( '', $this->request( 'administrator', 'GET', "/redirects/$pattern" )->get_data()['source_url'], 'A pattern has no single URL.' );
	}

	public function test_the_url_tester_can_pretend_a_country(): void {
		Redirect_Store::insert(
			array(
				'source'     => '/by-country',
				'target'     => '/austria',
				'conditions' => array(
					array(
						'type'  => 'country',
						'value' => 'AT',
					),
				),
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$test = static function ( array $params ): WP_REST_Response {
			$request = new WP_REST_Request( 'GET', '/wpfair-redirect/v1/test' );
			$request->set_query_params( $params );
			return rest_do_request( $request );
		};
		$this->assertStringContainsString(
			'/austria',
			wp_json_encode(
				$test(
					array(
						'url'     => '/by-country',
						'country' => 'at',
					)
				)->get_data()
			)
		);
		$this->assertStringNotContainsString( '/austria', wp_json_encode( $test( array( 'url' => '/by-country' ) )->get_data() ) );
		$this->assertSame(
			400,
			$test(
				array(
					'url'     => '/by-country',
					'country' => 'Austria',
				)
			)->get_status()
		);
	}
}
