<?php
/**
 * Paths the Redirector never redirects (/wp-content, /wp-admin, …): no redirect from them is saved,
 * and the URL tester, the Check and the lists agree with the front end (#105).
 *
 * @package Fair\Redirect
 */

use Fair\Redirect\Error_Log;
use Fair\Redirect\Health;
use Fair\Redirect\Import\Importer;
use Fair\Redirect\Redirect_Store;
use Fair\Redirect\Redirector;

/**
 * Tests for Redirect_Store::protected_root(), Health::trace() and the redirectable flag of the lists.
 */
class Test_Protected extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Redirect_Store::rebuild();
	}

	/**
	 * Saves a redirect.
	 *
	 * @param string $source     Source.
	 * @param string $match_type Match type.
	 * @return int|WP_Error
	 */
	private function save( string $source, string $match_type = 'exact' ) {
		return Redirect_Store::insert(
			array(
				'source'     => $source,
				'match_type' => $match_type,
				'target'     => '/new',
			)
		);
	}

	public function test_a_source_under_a_protected_path_is_refused_with_its_path(): void {
		$refused = array(
			array( '/wp-content/uploads/old.jpg', 'exact', '/wp-content' ),
			array( '/WP-ADMIN/', 'exact', '/wp-admin' ),
			array( '/wp-login.php?action=register', 'exact', '/wp-login.php' ),
			array( '/wp-content/uploads/*', 'wildcard', '/wp-content' ),
			array( '/wp-includes', 'wildcard', '/wp-includes' ),
			array( '^/wp-json/(.*)$', 'regex', '/wp-json' ),
		);
		foreach ( $refused as list( $source, $type, $root ) ) {
			$result = $this->save( $source, $type );
			$this->assertWPError( $result, $source );
			$this->assertSame( 'fair_redirect_source_protected', $result->get_error_code(), $source );
			$this->assertStringContainsString( $root, $result->get_error_message(), $source );
		}
	}

	public function test_sources_that_only_start_like_a_protected_path_are_saved(): void {
		$saved = array(
			array( '/wp-contents', 'exact' ),
			array( '/wp-content-old/file.pdf', 'exact' ),
			// Matches /wp-content-old too, so it is not only a protected path.
			array( '/wp-content*', 'wildcard' ),
			array( '/wp-*', 'wildcard' ),
			// A catch-all must stay possible; the Redirector still skips the protected paths it matches.
			array( '^/(.*)$', 'regex' ),
			array( '^/wp-con(tent)?/(.*)$', 'regex' ),
		);
		foreach ( $saved as list( $source, $type ) ) {
			$result = $this->save( $source, $type );
			$this->assertIsInt( $result, $source . ( is_wp_error( $result ) ? ': ' . $result->get_error_message() : '' ) );
		}
	}

	public function test_the_file_import_skips_a_protected_source_with_the_reason(): void {
		$result = Importer::items(
			array(
				array(
					'source' => '/wp-content/uploads/old.pdf',
					'target' => '/new',
				),
				array(
					'source' => '/old.pdf',
					'target' => '/new',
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
		$this->assertSame( '/wp-content/uploads/old.pdf', $result['examples'][0]['source'] );
		$this->assertStringContainsString( '/wp-content', $result['examples'][0]['reason'] );
	}

	public function test_the_url_tester_agrees_with_the_front_end(): void {
		global $wpdb;
		// A row saved before the check existed: the trace must not report it as working.
		$id = Redirect_Store::insert(
			array(
				'source' => '/legacy',
				'target' => '/new',
			)
		);
		$this->assertIsInt( $id );
		$row = Redirect_Store::prepare(
			array(
				'source' => '/wp-content/uploads/old.jpg',
				'target' => '/new',
			),
			Redirect_Store::defaults()
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test setup, bypasses validate() on purpose.
		$wpdb->update(
			Redirect_Store::table(),
			array(
				'source'      => $row['source'],
				'source_hash' => Redirect_Store::source_hash( $row ),
			),
			array( 'id' => $id )
		);
		Redirect_Store::rebuild();
		$trace = Health::trace( '/wp-content/uploads/old.jpg' );
		$this->assertSame( 'protected', $trace['result'] );
		$this->assertSame( array(), $trace['steps'] );
		// The Check names it, so it can be deleted.
		$problems = wp_list_filter( Health::problems(), array( 'id' => $id ) );
		$this->assertSame( array( 'protected' ), array_column( $problems, 'type' ) );
		$this->assertStringContainsString( '/wp-content', array_values( $problems )[0]['message'] );

		// A redirect to a file under /wp-content is fine: the chain ends there.
		$this->assertIsInt(
			Redirect_Store::insert(
				array(
					'source' => '/price-list',
					'target' => '/wp-content/uploads/prices.pdf',
				)
			)
		);
		$trace = Health::trace( '/price-list' );
		$this->assertSame( 'ok', $trace['result'] );
		$this->assertCount( 1, $trace['steps'] );
	}

	public function test_the_404_list_offers_no_redirect_for_a_protected_url(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the REST test pattern of WordPress core.
		do_action( 'rest_api_init', $wp_rest_server );
		fair_redirect_grant_capability();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		// Imported 404 logs of other plugins can hold such URLs; the Redirector itself never logs them.
		$context = array_merge( Health::visitor(), array( 'agent' => 'Mozilla/5.0 (Macintosh)' ) );
		Error_Log::log( '/wp-content/uploads/old.jpg', $context );
		Error_Log::log( '/old-page', $context );
		$rows = rest_do_request( new WP_REST_Request( 'GET', '/fair-redirect/v1/404s' ) )->get_data();
		$this->assertSame(
			array(
				'/old-page'                   => true,
				'/wp-content/uploads/old.jpg' => false,
			),
			array_column( wp_list_sort( $rows, 'url' ), 'redirectable', 'url' )
		);
	}

	public function test_a_filter_that_protects_the_root_protects_every_path(): void {
		$filter = static fn( array $paths ) => array_merge( $paths, array( '/' ) );
		add_filter( 'fair_redirect_protected_paths', $filter );
		try {
			$this->assertTrue( Redirector::is_protected( '/ordinary-page' ) );
			$this->assertSame( '/', Redirector::protected_root( '/ordinary-page' ) );
			$this->assertSame( 'fair_redirect_source_protected', $this->save( '/ordinary-page' )->get_error_code() );
		} finally {
			remove_filter( 'fair_redirect_protected_paths', $filter );
		}
	}
}
