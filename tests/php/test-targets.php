<?php
/**
 * Targets are checked as entered (#104): other schemes, addresses of other sites without https:// and
 * spaces are refused everywhere, a path that leads nowhere is saved with a warning.
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Import\Importer;
use Wpfair\Redirect\Redirect_Store;

/**
 * Tests for Redirect_Store::target_problem(), its use in prepare() and validate(), and target_warning.
 */
class Test_Targets extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Redirect_Store::rebuild();
		$this->set_permalink_structure( '/%postname%/' );
		// No request leaves the test: the site cannot ask itself, so the link check decides from its data.
		add_filter( 'pre_http_request', static fn() => new WP_Error( 'http_request_blocked', 'Blocked in tests.' ) );
	}

	/**
	 * Saves a redirect from /from to a target.
	 *
	 * @param string              $target Target.
	 * @param array<string,mixed> $more   More fields.
	 * @return int|WP_Error
	 */
	private function save( string $target, array $more = array() ) {
		return Redirect_Store::insert(
			$more + array(
				'source' => '/from-' . wp_generate_password( 6, false ),
				'target' => $target,
			)
		);
	}

	public function test_the_cases_of_the_pre_submission_test_are_refused_or_corrected(): void {
		$cases = array(
			'example.com/x'           => 'https://example.com/x',
			'www.example.com'         => 'https://www.example.com',
			'shop.example.de/a?'      => 'https://shop.example.de/a?',
			'not a url'               => '',
			'javascript:alert(1)'     => '',
			'data:text/html,hi'       => '',
			'mailto:a@example.com'    => '',
			'/with space'             => '',
			'https://example.com/a b' => '',
		);
		foreach ( $cases as $target => $suggestion ) {
			$result = $this->save( $target );
			$this->assertWPError( $result, $target );
			$this->assertSame( 'wpfair_redirect_target_invalid', $result->get_error_code(), $target );
			$this->assertSame( 'target', $result->get_error_data()['field'], $target );
			$this->assertSame( $suggestion, $result->get_error_data()['suggestion'], $target );
		}
		$this->assertStringContainsString( 'Did you mean https://example.com/x?', $this->save( 'example.com/x' )->get_error_message() );
	}

	public function test_paths_files_and_full_urls_are_saved(): void {
		foreach ( array( '/new-page', 'new-page', 'Bananenbrot', 'price-list.pdf', 'index.php?p=1', '/new/$1', 'https://example.com/x', 'HTTP://example.com', '//cdn.example.com/a', '/?s=term', '#top' ) as $target ) {
			$result = $this->save( $target );
			$this->assertIsInt( $result, $target . ( is_wp_error( $result ) ? ': ' . $result->get_error_message() : '' ) );
		}
	}

	public function test_the_own_host_without_scheme_becomes_a_path(): void {
		update_option( 'home', 'http://localhost:8495' );
		foreach ( array(
			'localhost:8495/shop/' => '/shop/',
			'LOCALHOST:8495'       => '/',
			'localhost:8495?s=a'   => '/?s=a',
		) as $target => $path ) {
			$result = $this->save( $target );
			$this->assertIsInt( $result, $target );
			$this->assertSame( $path, Redirect_Store::get( $result )['target'], $target );
		}
		// Another port is another site, so it still needs https:// in front.
		$this->assertSame( 'https://localhost:8080/shop/', $this->save( 'localhost:8080/shop/' )->get_error_data()['suggestion'] );
		$this->assertSame( 'https://localhost/shop/', $this->save( 'localhost/shop/' )->get_error_data()['suggestion'] );
	}

	public function test_the_fallback_and_rotation_targets_follow_the_same_rules(): void {
		$result = $this->save(
			'/new',
			array(
				'ends_at'  => '2030-01-01 00:00:00',
				'fallback' => 'example.com/after',
			)
		);
		$this->assertSame( 'fallback', $result->get_error_data()['field'] );
		$this->assertSame( 'https://example.com/after', $result->get_error_data()['suggestion'] );

		$result = Redirect_Store::insert(
			array(
				'kind'     => 'short',
				'source'   => 'spin',
				'target'   => 'https://example.com/a',
				'rotation' => array(
					'mode'    => 'random',
					'targets' => array( array( 'url' => 'javascript:alert(1)' ) ),
				),
			)
		);
		$this->assertSame( 'wpfair_redirect_target_invalid', $result->get_error_code() );
		$this->assertSame( 'rotation', $result->get_error_data()['field'] );
	}

	public function test_an_untouched_stored_target_does_not_block_other_changes(): void {
		global $wpdb;
		$id = $this->save( '/ok' );
		$this->assertIsInt( $id );
		// A row saved before the check, with a target it would refuse now.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test setup, bypasses validate() on purpose.
		$wpdb->update( Redirect_Store::table(), array( 'target' => '/old page' ), array( 'id' => $id ) );
		$this->assertTrue( Redirect_Store::update( $id, array( 'note' => 'Checked' ) ) );
		$this->assertTrue( Redirect_Store::update( $id, array( 'target' => '/old page' ) ), 'The same target sent back as it is.' );
		$this->assertWPError( Redirect_Store::update( $id, array( 'target' => '/other page' ) ) );
	}

	public function test_the_file_import_skips_a_bad_target_with_the_reason(): void {
		$result = Importer::items(
			array(
				array(
					'source' => '/a',
					'target' => 'example.com/a',
				),
				array(
					'source' => '/b',
					'target' => '/b-new',
				),
			),
			'import-file',
			0,
			10,
			false,
			2
		);
		$this->assertSame( 1, $result['created'] );
		$this->assertSame( 1, $result['skipped'] );
		$this->assertStringContainsString( 'https://example.com/a', $result['examples'][0]['reason'] );
	}

	public function test_saving_warns_about_a_path_that_does_not_exist(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the REST test pattern of WordPress core.
		do_action( 'rest_api_init', $wp_rest_server );
		wpfair_redirect_grant_capability();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		self::factory()->post->create(
			array(
				'post_name'   => 'real-page',
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		$send = static function ( string $method, string $path, array $body ): WP_REST_Response {
			$request = new WP_REST_Request( $method, '/wpfair-redirect/v1' . $path );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
			return rest_do_request( $request );
		};

		$created = $send(
			'POST',
			'/redirects',
			array(
				'source' => '/old-cake',
				'target' => 'Bananenbrot',
			)
		);
		$this->assertSame( 201, $created->get_status() );
		$this->assertStringContainsString( '/Bananenbrot does not exist', $created->get_data()['target_warning'] );

		$id = $created->get_data()['id'];
		// An unrelated change asks nothing; a new target that exists clears the warning.
		$this->assertArrayNotHasKey( 'target_warning', $send( 'POST', "/redirects/$id", array( 'note' => 'x' ) )->get_data() );
		$this->assertArrayNotHasKey( 'target_warning', $send( 'POST', "/redirects/$id", array( 'target' => '/real-page/' ) )->get_data() );
		// External targets are not asked here; the target check (#60) does that on request.
		$this->assertArrayNotHasKey(
			'target_warning',
			$send(
				'POST',
				'/redirects',
				array(
					'source' => '/elsewhere',
					'target' => 'https://example.com/gone',
				)
			)->get_data()
		);
	}

	public function test_the_404_drawer_gets_the_fix_and_is_warned_before_saving(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the REST test pattern of WordPress core.
		do_action( 'rest_api_init', $wp_rest_server );
		wpfair_redirect_grant_capability();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Wpfair\Redirect\Error_Log::log( '/lost', array_merge( Wpfair\Redirect\Health::visitor(), array( 'agent' => 'Mozilla/5.0 (Macintosh)' ) ) );
		$id      = (int) Wpfair\Redirect\Error_Store::query()[0]['id'];
		$send    = static function ( string $target, bool $anyway = false ) use ( $id ): WP_REST_Response {
			$request = new WP_REST_Request( 'POST', '/wpfair-redirect/v1/404s/batch' );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body(
				(string) wp_json_encode(
					array(
						'action' => 'redirect',
						'ids'    => array( $id ),
						'target' => $target,
						'anyway' => $anyway,
					)
				)
			);
			return rest_do_request( $request );
		};
		$refused = $send( 'example.com/x' );
		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'https://example.com/x', $refused->get_data()['data']['suggestion'] );
		$this->assertSame( 'target', $refused->get_data()['data']['field'] );

		// A path of this site that does not exist is named before anything is saved (#181).
		$warned = $send( '/nowhere' );
		$this->assertSame( 409, $warned->get_status() );
		$this->assertSame( 'wpfair_redirect_target_not_found', $warned->get_data()['code'] );
		$this->assertStringContainsString( '/nowhere does not exist', $warned->get_data()['message'] );
		$this->assertSame( array(), Wpfair\Redirect\Redirect_Store::query() );
		$this->assertSame( 'open', Wpfair\Redirect\Error_Store::get( $id )['status'] );

		$created = $send( '/nowhere', true );
		$this->assertSame( 1, $created->get_data()['changed'] );
		$this->assertArrayNotHasKey( 'target_warning', $created->get_data() );
		$this->assertSame( 'fixed', Wpfair\Redirect\Error_Store::get( $id )['status'] );
	}

	public function test_review_cases_schemes_ports_and_spaces_anywhere(): void {
		$cases = array(
			'javascript:1+alert(1)'      => '',
			'example.com:8080/x'         => 'https://example.com:8080/x',
			'localhost:8080/x'           => 'https://localhost:8080/x',
			'https://example.com/?q=a b' => '',
			'https://example.com/#a b'   => '',
			'//example.com/a b'          => '',
		);
		foreach ( $cases as $target => $suggestion ) {
			$result = $this->save( $target );
			$this->assertWPError( $result, $target );
			$this->assertSame( $suggestion, $result->get_error_data()['suggestion'], $target );
		}
	}

	public function test_a_rotation_target_is_refused_with_its_position_and_an_untouched_one_is_not(): void {
		global $wpdb;
		$rotation = static fn( array $urls ) => array(
			'mode'    => 'random',
			'targets' => array_map( static fn( $url ) => array( 'url' => $url ), $urls ),
		);
		$result   = Redirect_Store::insert(
			array(
				'kind'     => 'short',
				'source'   => 'spin2',
				'target'   => 'https://example.com/a',
				'rotation' => $rotation( array( 'https://example.com/b', 'example.com/c' ) ),
			)
		);
		$this->assertSame( 'rotation', $result->get_error_data()['field'] );
		$this->assertSame( 1, $result->get_error_data()['index'] );
		$this->assertSame( 'https://example.com/c', $result->get_error_data()['suggestion'] );

		$id = Redirect_Store::insert(
			array(
				'kind'     => 'short',
				'source'   => 'spin3',
				'target'   => 'https://example.com/a',
				'rotation' => $rotation( array( 'https://example.com/b' ) ),
			)
		);
		$this->assertIsInt( $id );
		// A further target stored before the check, with a space; the editor sends it back unchanged.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test setup, bypasses validate() on purpose.
		$wpdb->update(
			Redirect_Store::table(),
			array(
				'rotation' => (string) wp_json_encode(
					array(
						'mode'    => 'random',
						'weight'  => 100,
						'targets' => array(
							array(
								'url'    => '/old page',
								'weight' => 100,
							),
						),
					)
				),
			),
			array( 'id' => $id )
		);
		$this->assertTrue(
			Redirect_Store::update(
				$id,
				array(
					'note'     => 'Checked',
					'rotation' => $rotation( array( '/old page' ) ),
				)
			)
		);
	}

	public function test_the_fallback_and_rotation_targets_are_warned_about_too(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the REST test pattern of WordPress core.
		do_action( 'rest_api_init', $wp_rest_server );
		wpfair_redirect_grant_capability();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$send    = static function ( string $path, array $body ): array {
			$request = new WP_REST_Request( 'POST', '/wpfair-redirect/v1' . $path );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
			return rest_do_request( $request )->get_data();
		};
		$created = $send(
			'/redirects',
			array(
				'source'   => '/sale',
				'target'   => 'https://example.com/sale',
				'ends_at'  => '2030-01-01T00:00:00Z',
				'fallback' => '/after-sale',
			)
		);
		$this->assertStringContainsString( '/after-sale does not exist', $created['target_warning'] );
		// Changing only the fallback asks again.
		$changed = $send( '/redirects/' . $created['id'], array( 'fallback' => '/still-missing' ) );
		$this->assertStringContainsString( '/still-missing does not exist', $changed['target_warning'] );

		$short = $send(
			'/redirects',
			array(
				'kind'     => 'short',
				'source'   => 'spin4',
				'target'   => 'https://example.com/a',
				'rotation' => array(
					'mode'    => 'random',
					'targets' => array( array( 'url' => '/no-such-page' ) ),
				),
			)
		);
		$this->assertStringContainsString( '/no-such-page does not exist', $short['target_warning'] );
	}

	public function test_feeds_search_author_and_date_archives_exist_without_loopback(): void {
		$author = self::factory()->user->create( array( 'user_nicename' => 'jane' ) );
		self::factory()->post->create(
			array(
				'post_author' => $author,
				'post_date'   => '2026-11-20 10:00:00',
				'post_name'   => 'dated',
			)
		);
		foreach ( array( '/feed/', '/comments/feed/', '/search/cake/', '/author/jane/', '/2026/', '/2026/11/', '/2026/11/20/', '/category/uncategorized/feed/' ) as $path ) {
			$this->assertSame( '', Wpfair\Redirect\Health::target_warning( $path ), $path );
		}
		// Like WordPress: no author, or no post on that date, is a 404.
		foreach ( array( '/author/nobody/', '/1999/01/', '/2026/11/21/', '/missing-post/feed/' ) as $path ) {
			$this->assertStringContainsString( 'does not exist', Wpfair\Redirect\Health::target_warning( $path ), $path );
		}
	}

	/**
	 * A later page of a search, author or date archive exists only with posts on it, as WordPress answers 404.
	 */
	public function test_archive_pages_beyond_the_posts_do_not_exist(): void {
		update_option( 'posts_per_page', 1 );
		$author = self::factory()->user->create( array( 'user_nicename' => 'jane' ) );
		foreach ( array( 'cake-one', 'cake-two' ) as $slug ) {
			self::factory()->post->create(
				array(
					'post_author' => $author,
					'post_date'   => '2026-11-20 10:00:00',
					'post_name'   => $slug,
					'post_title'  => 'Cake',
				)
			);
		}
		foreach ( array( '/author/jane/page/2/', '/search/cake/page/2/', '/2026/11/page/2/', '/2026/11/20/page/2/' ) as $path ) {
			$this->assertSame( '', Wpfair\Redirect\Health::target_warning( $path ), $path );
		}
		foreach ( array( '/author/jane/page/3/', '/search/cake/page/3/', '/search/pie/page/2/', '/2026/11/page/3/', '/2026/page/999/' ) as $path ) {
			$this->assertStringContainsString( 'does not exist', Wpfair\Redirect\Health::target_warning( $path ), $path );
		}
	}
}
