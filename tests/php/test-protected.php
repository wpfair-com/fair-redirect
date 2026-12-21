<?php
/**
 * Paths the Redirector never redirects (/wp-content, /wp-admin, …): no redirect from them is saved,
 * and the URL tester, the Check and the lists agree with the front end (#105). The uploads folder is
 * free (#180).
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Error_Log;
use Wpfair\Redirect\Health;
use Wpfair\Redirect\Import\Importer;
use Wpfair\Redirect\Link_Scan;
use Wpfair\Redirect\Redirect_Store;
use Wpfair\Redirect\Redirector;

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
			array( '/wp-content/plugins/old.php', 'exact', '/wp-content' ),
			array( '/WP-ADMIN/', 'exact', '/wp-admin' ),
			array( '/wp-login.php?action=register', 'exact', '/wp-login.php' ),
			array( '/wp-content/themes/*', 'wildcard', '/wp-content' ),
			// Starts like the uploads folder, but is not in it.
			array( '/wp-content/uploads-old/file.pdf', 'exact', '/wp-content' ),
			array( '/wp-content/uploads*', 'wildcard', '/wp-content' ),
			array( '/wp-includes', 'wildcard', '/wp-includes' ),
			array( '^/wp-json/(.*)$', 'regex', '/wp-json' ),
		);
		foreach ( $refused as list( $source, $type, $root ) ) {
			$result = $this->save( $source, $type );
			$this->assertWPError( $result, $source );
			$this->assertSame( 'wpfair_redirect_source_protected', $result->get_error_code(), $source );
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
			// The uploads folder is free (#180).
			array( '/wp-content/uploads/2026/11/old.pdf', 'exact' ),
			array( '/WP-CONTENT/UPLOADS/old.jpg', 'exact' ),
			array( '/wp-content/uploads/2025/*', 'wildcard' ),
			array( '^/wp-content/uploads/(.*)\\.pdf$', 'regex' ),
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
					'source' => '/wp-content/plugins/old.pdf',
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
		$this->assertSame( '/wp-content/plugins/old.pdf', $result['examples'][0]['source'] );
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
				'source' => '/wp-content/themes/old.jpg',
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
		$trace = Health::trace( '/wp-content/themes/old.jpg' );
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

		// A redirect from a missing upload applies (#180).
		$this->assertIsInt( $this->save( '/wp-content/uploads/2026/11/old.pdf' ) );
		$trace = Health::trace( '/wp-content/uploads/2026/11/old.pdf' );
		$this->assertSame( 'ok', $trace['result'] );
		$this->assertCount( 1, $trace['steps'] );
	}

	public function test_the_404_list_offers_no_redirect_for_a_protected_url(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the REST test pattern of WordPress core.
		do_action( 'rest_api_init', $wp_rest_server );
		wpfair_redirect_grant_capability();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		// Imported 404 logs of other plugins can hold such URLs; the Redirector itself never logs them.
		$context = array_merge( Health::visitor(), array( 'agent' => 'Mozilla/5.0 (Macintosh)' ) );
		Error_Log::log( '/wp-content/themes/old.jpg', $context );
		Error_Log::log( '/wp-content/uploads/old.jpg', $context );
		Error_Log::log( '/old-page', $context );
		$rows = rest_do_request( new WP_REST_Request( 'GET', '/wpfair-redirect/v1/404s' ) )->get_data();
		$this->assertSame(
			array(
				'/old-page'                   => true,
				'/wp-content/themes/old.jpg'  => false,
				'/wp-content/uploads/old.jpg' => true,
			),
			array_column( wp_list_sort( $rows, 'url' ), 'redirectable', 'url' )
		);
	}

	public function test_a_filter_that_protects_the_root_protects_every_path(): void {
		$filter = static fn( array $paths ) => array_merge( $paths, array( '/' ) );
		add_filter( 'wpfair_redirect_protected_paths', $filter );
		try {
			$this->assertTrue( Redirector::is_protected( '/ordinary-page' ) );
			$this->assertSame( '/', Redirector::protected_root( '/ordinary-page' ) );
			$this->assertSame( 'wpfair_redirect_source_protected', $this->save( '/ordinary-page' )->get_error_code() );
		} finally {
			remove_filter( 'wpfair_redirect_protected_paths', $filter );
		}
	}

	public function test_the_uploads_folder_is_free_and_the_rest_stays_protected(): void {
		$this->assertSame( '/wp-content/uploads', Redirector::uploads_path() );
		foreach ( array( '/wp-content/uploads', '/wp-content/uploads/', '/wp-content/uploads/2026/11/old.pdf', '/Wp-Content/Uploads/a.jpg' ) as $path ) {
			$this->assertFalse( Redirector::is_protected( $path ), $path );
		}
		foreach ( array( '/wp-content', '/wp-content/plugins/x/x.php', '/wp-content/themes/t/style.css', '/wp-content/uploads-old/a.pdf', '/wp-admin/', '/wp-includes/js/x.js', '/wp-json/wp/v2/posts' ) as $path ) {
			$this->assertTrue( Redirector::is_protected( $path ), $path );
		}
		// A pattern start counts only once it reached the slash after the uploads folder.
		$this->assertSame( '', Redirector::protected_root( '/wp-content/uploads/', true ) );
		$this->assertSame( '/wp-content', Redirector::protected_root( '/wp-content/uploads', true ) );
	}

	public function test_a_filter_can_protect_the_uploads_folder_again(): void {
		foreach ( array( '/wp-content/uploads', '/wp-content/uploads/private', '/' ) as $extra ) {
			$filter = static fn( array $paths ) => array_merge( $paths, array( $extra ) );
			add_filter( 'wpfair_redirect_protected_paths', $filter );
			try {
				$this->assertSame( $extra, Redirector::protected_root( '/wp-content/uploads/private/a.pdf' ), $extra );
			} finally {
				remove_filter( 'wpfair_redirect_protected_paths', $filter );
			}
		}
	}

	public function test_an_existing_upload_is_never_reported_as_a_redirect(): void {
		$this->assertIsInt( $this->save( '/wp-content/uploads/*', 'wildcard' ) );
		$file = wp_upload_dir()['basedir'] . '/2026/11/exists.jpg';
		wp_mkdir_p( dirname( $file ) );
		file_put_contents( $file, 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- test fixture.
		try {
			// The web server sends the file itself: no redirect, and the link scan sees a working image.
			$this->assertTrue( Redirector::is_upload_file( '/wp-content/uploads/2026/11/exists.jpg' ) );
			$trace = Health::trace( '/wp-content/uploads/2026/11/exists.jpg' );
			$this->assertSame( 'none', $trace['result'] );
			$this->assertSame( array(), $trace['steps'] );
			$this->assertSame( 200, Link_Scan::internal( home_url( '/wp-content/uploads/2026/11/exists.jpg' ), true )['status'] );

			// A missing file, the folder itself and a path that leaves the folder still match.
			foreach ( array( '/wp-content/uploads/2026/11/missing.jpg', '/wp-content/uploads/2026/11/', '/wp-content/uploads/../index.php' ) as $path ) {
				$this->assertFalse( Redirector::is_upload_file( $path ), $path );
				$this->assertCount( 1, Health::trace( $path )['steps'], $path );
			}
			$this->assertSame( 301, Link_Scan::internal( home_url( '/wp-content/uploads/2026/11/missing.jpg' ), true )['status'] );
		} finally {
			wp_delete_file( $file );
		}
	}

	public function test_a_missing_upload_redirects_and_reaches_the_404_log(): void {
		$sent = array();
		$send = static function ( $location, $status ) use ( &$sent ) {
			$sent[] = array( $location, $status );
			return false;
		};
		add_filter( 'wpfair_redirect_exit', '__return_false' );
		add_filter( 'wp_redirect', $send, 10, 2 );
		$logged = array();
		$log    = static function ( $uri ) use ( &$logged ) {
			$logged[] = $uri;
		};
		add_action( 'wpfair_redirect_404', $log );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		try {
			$this->assertIsInt( $this->save( '/wp-content/uploads/2025/01/moved.pdf' ) );
			foreach ( array( '/wp-content/uploads/2025/01/moved.pdf', '/wp-content/uploads/2026/11/old.pdf' ) as $path ) {
				$this->go_to( $path );
				$this->assertTrue( is_404(), $path );
				$_SERVER['REQUEST_URI'] = $path;
				do_action( 'template_redirect' );
			}
		} finally {
			remove_filter( 'wp_redirect', $send );
			remove_action( 'wpfair_redirect_404', $log );
			remove_all_actions( 'template_redirect', PHP_INT_MAX );
		}
		// WordPress' own redirect_canonical() may try a guess after it; wpfair Redirect's comes first.
		$this->assertSame( array( home_url( '/new' ), 301 ), $sent[0] ?? null );
		$this->assertSame( array( '/wp-content/uploads/2026/11/old.pdf' ), $logged );
	}
}
