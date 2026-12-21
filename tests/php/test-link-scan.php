<?php
/**
 * Broken links (#89): what the scan reads, how internal and external links are checked, keeping the list
 * current, the fixes, and that the site's own check request is not counted. HTTP is faked with
 * pre_http_request; nothing leaves the test.
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Error_Log;
use Wpfair\Redirect\Error_Store;
use Wpfair\Redirect\Link_Scan;
use Wpfair\Redirect\Redirect_Store;
use Wpfair\Redirect\Redirector;

require_once __DIR__ . '/acf-stub.php';

/**
 * Tests for src/class-link-scan.php and src/rest/class-links-controller.php.
 */
class Test_Link_Scan extends WP_UnitTestCase {

	/**
	 * Requests seen by the fake: method, URL, arguments.
	 *
	 * @var array<int,array{0: string, 1: string, 2: array<string,mixed>}>
	 */
	private array $requests = array();

	/**
	 * Answers of the fake per URL: status code, [code, location], or a WP_Error.
	 *
	 * @var array<string,mixed>
	 */
	private array $answers = array();

	public function set_up(): void {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		add_filter( 'pre_http_request', array( $this, 'fake' ), 10, 3 );
		delete_option( Link_Scan::STATE );
		delete_transient( Link_Scan::HOSTS );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'fake' ) );
		unset( $_SERVER['HTTP_X_WPFAIR_REDIRECT_CHECK'] );
		parent::tear_down();
	}

	/**
	 * Answers a request from $answers; 200 for anything else.
	 *
	 * @param mixed               $pre  Short-circuit value.
	 * @param array<string,mixed> $args Request arguments.
	 * @param string              $url  URL.
	 * @return array<string,mixed>|WP_Error
	 */
	public function fake( $pre, array $args, string $url ) {
		$this->requests[] = array( $args['method'], $url, $args );
		$this->assertSame( 0, $args['redirection'], 'No redirects are followed.' );
		$answer = $this->answers[ $url ] ?? 200;
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		list( $code, $location ) = is_array( $answer ) ? $answer : array( $answer, '' );
		return array(
			'headers'  => new WpOrg\Requests\Utility\CaseInsensitiveDictionary( $location ? array( 'location' => $location ) : array() ),
			'body'     => '',
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * Runs a scan to the end.
	 *
	 * @param bool $external Check external links too.
	 * @return array<string,mixed> State.
	 */
	private function scan( bool $external = false ): array {
		Link_Scan::start( $external );
		$steps = 0;
		while ( $steps++ < 20 && Link_Scan::running() ) {
			Link_Scan::step( microtime( true ) + 30 );
		}
		$this->assertFalse( Link_Scan::running(), 'The scan ends.' );
		return Link_Scan::state();
	}

	/**
	 * Rows of the table by URL.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function rows(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads the plugin's table.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', Link_Scan::table() ), ARRAY_A );
		return array_column( $rows, null, 'url' );
	}

	/**
	 * Sends a REST request.
	 *
	 * @param string              $method Method.
	 * @param string              $route  Route below wpfair-redirect/v1.
	 * @param array<string,mixed> $params Parameters.
	 */
	private function rest( string $method, string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/wpfair-redirect/v1' . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_do_request( $request );
	}

	public function test_links_and_images_are_read_as_absolute_urls(): void {
		$links = Link_Scan::extract(
			'<p><a href="/about">About</a> <a href="https://shop.example/x#buy">Shop</a> <a href="#top">Top</a>'
			. ' <a href="mailto:a@example.org">Mail</a> <a href="tel:+49">Call</a> <a href="javascript:void(0)">JS</a>'
			. ' <a href="//cdn.example/file.pdf">PDF</a> <a href="sibling">Sibling</a> <a href="/about#team">About again</a>'
			. ' <a href="' . home_url( '/wp-admin/edit.php' ) . '">Admin</a> <a href="[shortcode_url]">Placeholder</a>'
			. ' <img src="/wp-content/uploads/a.jpg" alt=""> <a>No href</a></p>',
			home_url( '/post/' )
		);
		$this->assertSame(
			array(
				array(
					'url'  => home_url( '/about' ),
					'kind' => 'link',
					'text' => 'About',
				),
				array(
					'url'  => 'https://shop.example/x',
					'kind' => 'link',
					'text' => 'Shop',
				),
				array(
					'url'  => 'https://cdn.example/file.pdf',
					'kind' => 'link',
					'text' => 'PDF',
				),
				array(
					'url'  => home_url( '/post/sibling' ),
					'kind' => 'link',
					'text' => 'Sibling',
				),
				array(
					'url'  => home_url( '/wp-content/uploads/a.jpg' ),
					'kind' => 'image',
					'text' => '',
				),
			),
			$links
		);
		$this->assertSame( array(), Link_Scan::extract( 'No HTML at all', home_url( '/' ) ) );
	}

	public function test_the_text_of_a_link_is_what_the_visitor_sees(): void {
		$long  = str_repeat( 'ä', 120 );
		$links = Link_Scan::extract(
			'<p><a href="/icon"><span class="icon"></span></a> <a href="/price">our <strong>price</strong>'
			. "\n  list &amp; more</a> <a href=\"/icon\">Icon again</a> <a href=\"/logo\"><img src=\"/logo.png\" alt=\"Our logo\"></a>"
			. ' <a href="/long">' . $long . '</a> <img src="/photo.jpg" alt=" Team  photo "> <a href="mailto:a@example.org">Mail</a> Outside</p>'
			. '<a href="/team">Our<br>team</a><a href="/card"><h3>Card</h3><p>Read <em>more</em></p></a>',
			home_url( '/' )
		);
		$text  = array_column( array_map( static fn( $link ) => array( $link['kind'] . ' ' . $link['url'], $link['text'] ), $links ), 1, 0 );
		$this->assertSame(
			array(
				'link ' . home_url( '/icon' )       => 'Icon again',
				'link ' . home_url( '/price' )      => 'our price list & more',
				'link ' . home_url( '/logo' )       => 'Our logo',
				'image ' . home_url( '/logo.png' )  => 'Our logo',
				'link ' . home_url( '/long' )       => str_repeat( 'ä', 100 ),
				'image ' . home_url( '/photo.jpg' ) => 'Team photo',
				'link ' . home_url( '/team' )       => 'Our team',
				'link ' . home_url( '/card' )       => 'Card Read more',
			),
			$text,
			'Inner markup and entities read as text, an empty first link takes a later text, images give their alt, 100 characters at most, line breaks and blocks separate words.'
		);

		// Stored with the link, the title of an ACF Link field included, and refilled by the next scan.
		$post = self::factory()->post->create( array( 'post_content' => '<p><a href="/price/">our price list</a></p>' ) );
		update_post_meta(
			$post,
			'cta',
			array(
				'title' => 'Buy now',
				'url'   => '/buy/',
			)
		);
		update_post_meta( $post, '_cta', 'field_cta' );
		$this->scan();
		$rows = $this->rows();
		$this->assertSame( 'our price list', $rows[ home_url( '/price/' ) ]['text'] );
		$this->assertSame( 'Buy now', $rows[ home_url( '/buy/' ) ]['text'] );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET text = ''", Link_Scan::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a row from before the column.
		$this->scan();
		$this->assertSame( 'our price list', $this->rows()[ home_url( '/price/' ) ]['text'] );
	}

	public function test_internal_links_are_checked_on_the_site_and_only_unclear_ones_are_requested(): void {
		$target = self::factory()->post->create( array( 'post_name' => 'target' ) );
		Redirect_Store::insert(
			array(
				'source' => '/old-page',
				'target' => '/target/',
			)
		);
		Redirect_Store::insert(
			array(
				'source'      => '/removed',
				'status_code' => 410,
				'target_type' => 'none',
			)
		);
		$this->answers[ home_url( '/archive-of-something/' ) ] = 404;
		$this->answers[ home_url( '/moved-by-a-plugin/' ) ]    = array( 301, '/elsewhere/' );
		$post = self::factory()->post->create(
			array(
				'post_content' => '<a href="' . get_permalink( $target ) . '">ok</a> <a href="/old-page">redirected</a>'
					. ' <a href="/removed">gone</a> <img src="/wp-content/uploads/missing.jpg">'
					. ' <a href="/archive-of-something/">unclear</a> <a href="/moved-by-a-plugin/">moved</a>'
					. ' <a href="https://external.example/">external</a>',
			)
		);
		$this->assertSame( 'idle', Link_Scan::state()['phase'] );
		$state = $this->scan();
		$this->assertGreaterThanOrEqual( 2, $state['scanned'] );
		$this->assertFalse( $state['local'] );

		$rows = $this->rows();
		$this->assertSame( '200', $rows[ get_permalink( $target ) ]['status'], 'A post at its permalink works without a request.' );
		$this->assertSame( '301', $rows[ home_url( '/old-page' ) ]['status'] );
		$this->assertSame( home_url( '/target/' ), $rows[ home_url( '/old-page' ) ]['location'] );
		$this->assertSame( '410', $rows[ home_url( '/removed' ) ]['status'] );
		$this->assertSame( '404', $rows[ home_url( '/wp-content/uploads/missing.jpg' ) ]['status'] );
		$this->assertSame( 'image', $rows[ home_url( '/wp-content/uploads/missing.jpg' ) ]['kind'] );
		$this->assertSame( '404', $rows[ home_url( '/archive-of-something/' ) ]['status'] );
		$this->assertSame( '301', $rows[ home_url( '/moved-by-a-plugin/' ) ]['status'] );
		$this->assertSame( home_url( '/elsewhere/' ), $rows[ home_url( '/moved-by-a-plugin/' ) ]['location'] );
		$this->assertSame( '0', $rows['https://external.example/']['status'], 'External links wait for the user.' );
		$this->assertSame( (string) $post, $rows['https://external.example/']['object_id'] );

		// Only the two links the site cannot answer locally were requested, from the site itself, marked.
		$requested = array_column( $this->requests, 1 );
		sort( $requested );
		$this->assertSame( array( home_url( '/archive-of-something/' ), home_url( '/moved-by-a-plugin/' ) ), $requested );
		$this->assertSame( 'HEAD', $this->requests[0][0] );
		$this->assertArrayHasKey( Link_Scan::HEADER, $this->requests[0][2]['headers'] );

		$problems = array_column( Link_Scan::problems(), 'url' );
		sort( $problems );
		$this->assertSame(
			array( home_url( '/archive-of-something/' ), home_url( '/moved-by-a-plugin/' ), home_url( '/old-page' ), home_url( '/removed' ), home_url( '/wp-content/uploads/missing.jpg' ) ),
			$problems
		);
		$this->assertSame( 'broken', Link_Scan::problem( 404, true ) );
		$this->assertSame( 'redirect', Link_Scan::problem( 301, true ) );
		$this->assertSame( '', Link_Scan::problem( 301, false ), 'An external redirect works.' );
		$this->assertSame( '', Link_Scan::problem( 0, true ), 'Not checked is no problem yet.' );
	}

	public function test_without_loopback_the_site_answers_locally_and_says_so(): void {
		self::factory()->post->create( array( 'post_content' => '<a href="/no-such-page/">x</a> <a href="/also-missing/">y</a>' ) );
		$this->answers[ home_url( '/no-such-page/' ) ] = new WP_Error( 'http_request_failed', 'cURL error 7' );
		$this->answers[ home_url( '/also-missing/' ) ] = new WP_Error( 'http_request_failed', 'cURL error 7' );
		$state = $this->scan();
		$this->assertTrue( $state['local'] );
		$this->assertSame( '404', $this->rows()[ home_url( '/no-such-page/' ) ]['status'] );
		$this->assertCount( 1, $this->requests, 'After the first failure the scan does not wait for the site again.' );
	}

	public function test_external_links_are_checked_only_when_asked_and_each_url_once(): void {
		self::factory()->post->create( array( 'post_content' => '<a href="https://dead.example/">a</a> <a href="https://alive.example/">b</a>' ) );
		self::factory()->post->create( array( 'post_content' => '<a href="https://dead.example/">same</a>' ) );
		$this->answers['https://dead.example/'] = 404;

		$this->scan();
		$this->assertSame( array(), $this->requests );
		$this->assertSame( 2, Link_Scan::summary()['external_unchecked'] );

		$this->scan( true );
		$asked = array_column( $this->requests, 1 );
		sort( $asked );
		$this->assertSame( array( 'https://alive.example/', 'https://dead.example/' ), $asked, 'Each URL is asked once, with one GET, however many posts link it.' );
		$this->assertSame( array( 'GET' ), array_values( array_unique( array_column( $this->requests, 0 ) ) ) );
		// A 404 of another site is listed after its second failed check on another day (#143).
		$this->assertSame( array(), Link_Scan::problems() );
		$this->a_day_passes();
		$this->scan( true );
		$problems = Link_Scan::problems();
		$this->assertCount( 2, $problems, 'Both links to the dead URL are listed.' );
		$this->assertSame( array( 'https://dead.example/' ), array_values( array_unique( array_column( $problems, 'url' ) ) ) );
		$this->assertSame( 0, Link_Scan::summary()['unchecked'] );
	}

	public function test_the_list_follows_the_content(): void {
		$post                                       = self::factory()->post->create( array( 'post_content' => '<a href="/missing-a/">a</a> <a href="/missing-b/">b</a>' ) );
		$this->answers[ home_url( '/missing-a/' ) ] = 404;
		$this->answers[ home_url( '/missing-b/' ) ] = 404;
		$this->scan();
		$this->assertCount( 2, Link_Scan::problems() );

		// The editor fixes one link: it leaves the list, the other keeps its answer.
		wp_update_post(
			array(
				'ID'           => $post,
				'post_content' => '<a href="/missing-b/">b</a>',
			)
		);
		$this->assertSame( array( home_url( '/missing-b/' ) ), array_column( Link_Scan::problems(), 'url' ) );

		// A second post with the same link takes over the known answer without a new request.
		$requests = count( $this->requests );
		self::factory()->post->create( array( 'post_content' => '<a href="/missing-b/">b</a>' ) );
		$this->assertCount( 2, Link_Scan::problems() );
		$this->assertCount( $requests, $this->requests );

		// Unpublished or deleted: the links go with it.
		wp_update_post(
			array(
				'ID'          => $post,
				'post_status' => 'draft',
			)
		);
		$this->assertCount( 1, Link_Scan::problems() );
		$this->assertSame( 0, (int) array_sum( array_map( static fn( $row ) => (int) ( $post === (int) $row['object_id'] ), $this->rows() ) ) );
	}

	public function test_custom_menu_links_are_scanned(): void {
		$menu                                      = wp_create_nav_menu( 'Main' );
		$item                                      = wp_update_nav_menu_item(
			$menu,
			0,
			array(
				'menu-item-title'  => 'Old shop',
				'menu-item-url'    => home_url( '/old-shop/' ),
				'menu-item-status' => 'publish',
				'menu-item-type'   => 'custom',
			)
		);
		$this->answers[ home_url( '/old-shop/' ) ] = 404;
		$this->scan();
		$row = $this->rows()[ home_url( '/old-shop/' ) ];
		$this->assertSame( 'menu', $row['object_type'] );
		$found = Link_Scan::found_in( 'menu', $item );
		$this->assertStringContainsString( 'Old shop', $found['title'] );
		$this->assertStringContainsString( 'nav-menus.php?action=edit&menu=' . $menu, $found['edit_url'] );
	}

	public function test_ignoring_a_url_hides_every_link_to_it_from_the_check(): void {
		self::factory()->post->create( array( 'post_content' => '<a href="https://blocks-bots.example/">a</a>' ) );
		self::factory()->post->create( array( 'post_content' => '<a href="https://blocks-bots.example/">b</a>' ) );
		$this->answers['https://blocks-bots.example/'] = 503;
		// Listed after its third failed check, each on another day (#143).
		$this->scan( true );
		$this->a_day_passes();
		$this->scan( true );
		$this->a_day_passes();
		$this->scan( true );
		$ids = array_map( 'intval', array_column( Link_Scan::problems(), 'id' ) );
		$this->assertSame( 2, Link_Scan::open_count() );
		$this->assertSame( 2, Link_Scan::set_ignored( array( $ids[0] ), true ) );
		$this->assertSame( 0, Link_Scan::open_count(), 'The Overview counts open links only.' );
		$this->requests = array();
		$this->a_day_passes();
		$this->scan( true );
		$this->assertSame( array(), $this->requests, 'Ignored URLs are not asked again.' );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads the plugin's table.
		$this->assertSame( array( '1', '1' ), $wpdb->get_col( $wpdb->prepare( 'SELECT ignored FROM %i', Link_Scan::table() ) ) );
	}

	public function test_rest_needs_the_capability_and_runs_the_scan(): void {
		self::factory()->post->create( array( 'post_content' => '<a href="/lost/">x</a>' ) );
		$this->answers[ home_url( '/lost/' ) ] = 404;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->rest( 'GET', '/links' )->get_status() );
		$this->assertSame( 403, $this->rest( 'POST', '/links/scan', array( 'start' => true ) )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$state = $this->rest( 'POST', '/links/scan', array( 'start' => true ) )->get_data();
		$this->assertFalse( $state['running'] );
		$this->assertSame( 'done', $state['phase'] );
		$data = $this->rest( 'GET', '/links' )->get_data();
		$this->assertCount( 1, $data['items'] );
		$this->assertSame( 'broken', $data['items'][0]['problem'] );
		$this->assertSame( 'post', $data['items'][0]['found_in']['type'] );
		$this->assertStringContainsString( 'post.php', $data['items'][0]['found_in']['edit_url'] );
		$this->assertSame( 1, $data['summary']['links'] );
	}

	public function test_a_scan_by_hand_checks_links_to_other_sites_only_with_the_setting(): void {
		self::factory()->post->create( array( 'post_content' => '<a href="https://ext.example/">x</a>' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		// The request cannot ask for them: the setting alone decides.
		$asked = array(
			'start'    => true,
			'external' => true,
		);
		$this->assertFalse( $this->rest( 'POST', '/links/scan', $asked )->get_data()['external'] );
		$this->assertSame( array(), $this->requests );

		update_option( 'wpfair_redirect_settings', array( 'check_external' => true ) );
		$this->assertTrue( $this->rest( 'POST', '/links/scan', array( 'start' => true ) )->get_data()['external'] );
		$this->assertSame( array( 'https://ext.example/' ), array_column( $this->requests, 1 ) );
	}

	public function test_suggestions_leave_out_the_post_the_link_is_in(): void {
		$holder = self::factory()->post->create(
			array(
				'post_name'    => 'coffee-brewing-guide',
				'post_content' => '<a href="/coffee-brewing-guide-2019/">old guide</a>',
			)
		);
		$other  = self::factory()->post->create( array( 'post_name' => 'coffee-brewing-guide-new' ) );
		$this->answers[ home_url( '/coffee-brewing-guide-2019/' ) ] = 404;
		$this->scan();
		$id = (int) array_column( Link_Scan::problems(), 'id', 'url' )[ home_url( '/coffee-brewing-guide-2019/' ) ];
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$ids = array_column( $this->rest( 'GET', "/links/$id/suggestions" )->get_data(), 'id' );
		$this->assertContains( $other, $ids );
		$this->assertNotContains( $holder, $ids, 'The post with the broken link is no target for it.' );
		$this->assertContains( $holder, array_column( Error_Log::suggest( '/coffee-brewing-guide-2019/' ), 'id' ), 'The 404 log still suggests it.' );
	}

	public function test_a_redirect_from_the_list_fixes_the_link_and_closes_the_404_entry(): void {
		$target = self::factory()->post->create( array( 'post_name' => 'new-home' ) );
		self::factory()->post->create( array( 'post_content' => '<a href="/lost-page/?ref=a">x</a> <a href="/other-lost/">y</a>' ) );
		Error_Store::record( '/lost-page/?ref=a', '', '' );
		$this->answers[ home_url( '/lost-page/?ref=a' ) ] = 404;
		$this->answers[ home_url( '/other-lost/' ) ]      = 404;
		$this->scan();
		$id = (int) array_column( Link_Scan::problems(), 'id', 'url' )[ home_url( '/lost-page/?ref=a' ) ];

		$suggestions = $this->rest( 'GET', "/links/$id/suggestions" )->get_data();
		$this->assertIsArray( $suggestions );

		$result = $this->rest(
			'POST',
			'/links/batch',
			array(
				'action'    => 'redirect',
				'ids'       => array( $id ),
				'target_id' => $target,
			)
		)->get_data();
		$this->assertSame( 1, $result['changed'] );
		$redirect = Redirect_Store::get( $result['created'][0] );
		$this->assertSame( '/lost-page/?ref=a', $redirect['source'] );
		$this->assertSame( 'fixed', Error_Store::query( array() )[0]['status'], 'The 404 entry of the same URL is fixed too.' );
		$row = $this->rows()[ home_url( '/lost-page/?ref=a' ) ];
		$this->assertSame( 'redirect', Link_Scan::problem( (int) $row['status'], true ), 'Checked again right away.' );
		// Other broken links wait for the next check, but stay in the list with their last answer.
		$this->assertContains( home_url( '/other-lost/' ), array_column( Link_Scan::problems(), 'url' ) );
		$this->assertSame( 1, Link_Scan::open_count(), 'The redirected link no longer counts as open (#110), the other one does.' );
	}

	public function test_own_short_links_are_no_problem(): void {
		Redirect_Store::insert(
			array(
				'source' => 'partner',
				'kind'   => 'short',
				'target' => 'https://example.com/',
			)
		);
		self::factory()->post->create( array( 'post_content' => '<a href="/go/partner">a</a> <a href="/go/missing">b</a> <a href="/moved/">c</a>' ) );
		$this->answers[ home_url( '/go/missing' ) ] = 404;
		$this->answers[ home_url( '/moved/' ) ]     = array( 301, home_url( '/new/' ) );
		$this->scan();

		$items = $this->rest( 'GET', '/links' )->get_data()['items'];
		// Same pairs in any order: the list sorts by the time of the check.
		$this->assertEquals(
			array(
				home_url( '/go/missing' ) => 'broken',
				home_url( '/moved/' )     => 'redirect',
			),
			array_column( $items, 'problem', 'url' ),
			'A short link redirects by design; a missing one below the prefix is still broken.'
		);
		$this->assertSame( '', Link_Scan::problem( 307, true, home_url( '/go/partner' ) ) );
		$this->assertSame( 1, Link_Scan::open_count(), 'Only the broken link counts on the Overview.' );
	}

	public function test_the_check_request_counts_no_hit_and_logs_no_404(): void {
		add_filter( 'wpfair_redirect_exit', '__return_false' );
		add_filter( 'wp_redirect', '__return_false' );
		$id = Redirect_Store::insert(
			array(
				'source' => '/counted',
				'target' => '/elsewhere',
			)
		);
		$this->go_to( '/counted' );
		$_SERVER['REQUEST_URI']                  = '/counted';
		$_SERVER['REQUEST_METHOD']               = 'HEAD';
		$_SERVER['HTTP_X_WPFAIR_REDIRECT_CHECK'] = 'guessed';
		$hits                                    = did_action( 'wpfair_redirect_hit' );
		Redirector::handle();
		$this->assertSame( $hits + 1, did_action( 'wpfair_redirect_hit' ), 'A wrong token is a normal visit.' );

		// The real token: header sent through the fake request of the scan.
		self::factory()->post->create( array( 'post_content' => '<a href="/unclear/">x</a>' ) );
		$this->scan();
		$token = $this->requests[0][2]['headers'][ Link_Scan::HEADER ];
		$this->assertFalse( Link_Scan::is_check() );
		$_SERVER['HTTP_X_WPFAIR_REDIRECT_CHECK'] = $token;
		$this->assertTrue( Link_Scan::is_check() );
		// The secret expires: a value from an old log does not work any more.
		update_option(
			Link_Scan::TOKEN,
			array(
				'token' => $token,
				'until' => time() - 1,
			)
		);
		$this->assertFalse( Link_Scan::is_check() );
		update_option(
			Link_Scan::TOKEN,
			array(
				'token' => $token,
				'until' => time() + 60,
			)
		);
		$before = (int) Redirect_Store::get( $id )['hits'];
		Redirector::handle();
		$this->assertSame( $hits + 1, did_action( 'wpfair_redirect_hit' ) );
		$this->assertSame( $before, (int) Redirect_Store::get( $id )['hits'] );

		$this->go_to( '/nothing-here' );
		$_SERVER['REQUEST_URI'] = '/nothing-here';
		$logged                 = did_action( 'wpfair_redirect_404' );
		Redirector::handle();
		do_action( 'template_redirect' );
		$this->assertSame( $logged, did_action( 'wpfair_redirect_404' ) );
		remove_filter( 'wpfair_redirect_exit', '__return_false' );
		remove_filter( 'wp_redirect', '__return_false' );
	}

	public function test_only_the_sites_own_origin_is_asked(): void {
		$home = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		self::factory()->post->create(
			array(
				'post_content' => '<a href="http://' . $home . ':6379/x">redis</a> <a href="http://' . $home . ':8080/x">other port</a>'
					. ' <a href="http://user@' . $home . '/x">with user</a> <a href="https://' . $home . '/https-link/">https</a>'
					. ' <a href="' . home_url( '/own-origin/' ) . '">own</a>',
			)
		);
		$this->answers[ 'https://' . $home . '/https-link/' ] = array( 301, home_url( '/https-link/' ) );
		$this->scan();
		$requested = array_column( $this->requests, 1 );
		sort( $requested );
		$this->assertSame( array( home_url( '/own-origin/' ), 'https://' . $home . '/https-link/' ), $requested, 'Other ports and users are never asked; another scheme is asked as it is.' );
		foreach ( $this->requests as $request ) {
			$this->assertSame( home_url( '/own-origin/' ) === $request[1], isset( $request[2]['headers'][ Link_Scan::HEADER ] ), 'Only the own origin gets the secret: ' . $request[1] );
		}
		$rows = $this->rows();
		$this->assertSame( (string) Wpfair\Redirect\Target_Check::SKIPPED, $rows[ 'http://' . $home . ':6379/x' ]['status'] );
		$this->assertSame( '301', $rows[ 'https://' . $home . '/https-link/' ]['status'] );
	}

	public function test_a_post_url_that_visitors_cannot_see_is_asked_not_assumed(): void {
		$public  = self::factory()->post->create( array( 'post_name' => 'public-post' ) );
		$private = self::factory()->post->create(
			array(
				'post_name'   => 'private-post',
				'post_status' => 'private',
			)
		);
		$paged   = trailingslashit( get_permalink( $public ) ) . '999/';
		self::factory()->post->create(
			array(
				'post_content' => '<a href="' . get_permalink( $public ) . '">ok</a> <a href="' . $paged . '">page 999</a> <a href="' . home_url( '/private-post/' ) . '">private</a>',
			)
		);
		$this->answers[ $paged ]                       = 404;
		$this->answers[ home_url( '/private-post/' ) ] = 404;
		$this->scan();
		$requested = array_column( $this->requests, 1 );
		sort( $requested );
		$this->assertSame( array( home_url( '/private-post/' ), $paged ), $requested );
		$this->assertSame( '404', $this->rows()[ $paged ]['status'] );
		$this->assertSame( '404', $this->rows()[ home_url( '/private-post/' ) ]['status'] );
		unset( $private );
	}

	public function test_a_recheck_returns_what_it_could_not_do_in_time(): void {
		self::factory()->post->create( array( 'post_content' => '<a href="/slow-a/">a</a> <a href="/slow-b/">b</a>' ) );
		$this->scan();
		$ids = array_map( 'intval', array_column( $this->rows(), 'id' ) );
		$this->assertSame( array(), Link_Scan::recheck( $ids )['remaining'] );
		// Past the deadline the first URL is still checked, the rest comes back and is done by the next call.
		$this->requests = array();
		$first          = Link_Scan::recheck( $ids, microtime( true ) - 1 );
		$this->assertSame( 1, $first['checked'] );
		$this->assertSame( array( $ids[1] ), $first['remaining'] );
		$second = Link_Scan::recheck( $first['remaining'] );
		$this->assertSame( 1, $second['checked'] );
		$this->assertSame( array(), $second['remaining'] );
		$this->assertSame( array( home_url( '/slow-a/' ), home_url( '/slow-b/' ) ), array_column( $this->requests, 1 ) );
	}

	public function test_links_in_acf_fields_blocks_and_options_are_found(): void {
		$post = self::factory()->post->create(
			array(
				'post_content' => '<p>Intro</p><!-- wp:acf/hero {"name":"acf/hero","data":{"title":"Hi","button":{"title":"Go","url":"/hero-target/","target":""},"_button":"field_hero_button"},"mode":"preview"} /-->',
			)
		);
		// Flexible Content as ACF stores it: the layout list, then one value and one field key per sub field.
		$meta = array(
			'sections'            => array( 'text', 'cta' ),
			'_sections'           => 'field_sections',
			'sections_0_body'     => '<p>See <a href="/flex-body/">this</a>.</p>',
			'_sections_0_body'    => 'field_body',
			'sections_1_link'     => array(
				'title'  => 'Buy',
				'url'    => 'https://shop.example/flex-link',
				'target' => '_blank',
			),
			'_sections_1_link'    => 'field_link',
			'sections_1_website'  => 'https://acf-url.example/',
			'_sections_1_website' => 'field_website',
			'sections_1_label'    => 'Just text',
			'_sections_1_label'   => 'field_label',
			// Not ACF: no field key next to it, so it is never read.
			'other_plugin_url'    => 'https://not-acf.example/',
		);
		foreach ( $meta as $key => $value ) {
			update_post_meta( $post, $key, $value );
		}
		update_option( 'options_footer_link', '/footer-target/' );
		update_option( '_options_footer_link', 'field_footer' );

		$this->scan();
		$rows = $this->rows();
		$this->assertSame( 'acf/hero button field_hero_button', $rows[ home_url( '/hero-target/' ) ]['place'] );
		$this->assertSame( 'sections_0_body', $rows[ home_url( '/flex-body/' ) ]['place'] );
		$this->assertSame( 'sections_1_link', $rows['https://shop.example/flex-link']['place'] );
		$this->assertSame( 'sections_1_website', $rows['https://acf-url.example/']['place'] );
		$this->assertArrayNotHasKey( 'https://not-acf.example/', $rows );
		$this->assertSame( 'option', $rows[ home_url( '/footer-target/' ) ]['object_type'] );
		$this->assertSame( 'options_footer_link', $rows[ home_url( '/footer-target/' ) ]['place'] );

		$this->assertSame( 'Field "sections_0_body"', Link_Scan::place_label( 'post', $post, 'sections_0_body' ) );
		$this->assertSame( 'Block acf/hero, field button', Link_Scan::place_label( 'post', $post, 'acf/hero button field_hero_button' ) );
		// With ACF active the labels show: the block field's own, and the post field's with its stored name.
		$GLOBALS['wpfair_redirect_test_acf_fields'] = array(
			'field_hero_button' => array( 'label' => 'Call to action' ),
			'field_body'        => array( 'label' => 'Body text' ),
		);
		$this->assertSame( 'Block acf/hero, field Call to action', Link_Scan::place_label( 'post', $post, 'acf/hero button field_hero_button' ) );
		$this->assertSame( 'Field "Body text" (sections_0_body)', Link_Scan::place_label( 'post', $post, 'sections_0_body' ) );
		unset( $GLOBALS['wpfair_redirect_test_acf_fields'] );
		$this->assertSame( 'Field "options_footer_link"', Link_Scan::place_label( 'option', 0, 'options_footer_link' ) );

		// A form that saves only fields (acf_form()) fires acf/save_post without save_post.
		update_post_meta( $post, 'sections_0_body', '<p>See <a href="/flex-body-new/">this</a>.</p>' );
		do_action( 'acf/save_post', $post ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- ACF's hook.
		$rows = $this->rows();
		$this->assertArrayHasKey( home_url( '/flex-body-new/' ), $rows );
		$this->assertArrayNotHasKey( home_url( '/flex-body/' ), $rows );
		update_post_meta( $post, 'sections_0_body', '<p>See <a href="/flex-body/">this</a>.</p>' );
		$this->assertSame( '', Link_Scan::place_label( 'post', $post, '' ) );
		$this->assertSame( '', Link_Scan::found_in( 'option', 0 )['edit_url'] );

		// Saving the post keeps the fields: ACF has stored them by the time post_saved() runs.
		wp_update_post(
			array(
				'ID'           => $post,
				'post_content' => '<p>No links here</p>',
			)
		);
		$rows = $this->rows();
		$this->assertArrayNotHasKey( home_url( '/hero-target/' ), $rows, 'The block left with the content.' );
		$this->assertArrayHasKey( home_url( '/flex-body/' ), $rows );
	}

	public function test_options_pages_with_their_own_storage_are_scanned_and_kept_current(): void {
		$GLOBALS['wpfair_redirect_test_options_pages'] = array(
			'theme-footer' => array( 'post_id' => 'options2' ),
			'settings'     => array( 'post_id' => 'user_settings' ),
			'user-page'    => array( 'post_id' => 'user_1' ),
		);
		update_option( 'options2_cta', '/custom-prefix/' );
		update_option( '_options2_cta', 'field_cta' );
		update_option( 'user_settings_help', '/settings-help/' );
		update_option( '_user_settings_help', 'field_help' );
		$this->scan();
		$rows = $this->rows();
		$this->assertSame( 'options2_cta', $rows[ home_url( '/custom-prefix/' ) ]['place'] );
		$this->assertSame( 'user_settings_help', $rows[ home_url( '/settings-help/' ) ]['place'], 'A storage ID that only starts like a user is options storage.' );

		// Saving that options page replaces its links.
		update_option( 'options2_cta', '/custom-prefix-new/' );
		do_action( 'acf/save_post', 'options2' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- ACF's hook.
		$rows = $this->rows();
		$this->assertArrayHasKey( home_url( '/custom-prefix-new/' ), $rows );
		$this->assertArrayNotHasKey( home_url( '/custom-prefix/' ), $rows );
		unset( $GLOBALS['wpfair_redirect_test_options_pages'] );
	}

	public function test_the_weekly_scan_runs_only_while_the_setting_is_on(): void {
		self::factory()->post->create( array( 'post_content' => '<a href="https://ext.example/">x</a>' ) );
		do_action( 'init' );
		$this->assertFalse( wp_next_scheduled( Link_Scan::EVENT ) );
		Link_Scan::cron();
		$this->assertSame( 'idle', Link_Scan::state()['phase'] );
		$this->assertSame( array(), $this->requests );

		update_option( 'wpfair_redirect_settings', array( 'check_links' => true ) );
		do_action( 'init' );
		$this->assertNotFalse( wp_next_scheduled( Link_Scan::EVENT ) );
		Link_Scan::cron();
		$this->assertSame( 'done', Link_Scan::state()['phase'] );
		$this->assertFalse( Link_Scan::state()['external'], 'Links to other sites follow their own setting.' );
		$this->assertSame( array(), $this->requests );

		update_option(
			'wpfair_redirect_settings',
			array(
				'check_links'    => true,
				'check_external' => true,
			)
		);
		Link_Scan::cron();
		$this->assertTrue( Link_Scan::state()['external'] );
		$this->assertSame( array( 'https://ext.example/' ), array_column( $this->requests, 1 ) );

		update_option( 'wpfair_redirect_settings', array( 'check_links' => false ) );
		do_action( 'init' );
		$this->assertFalse( wp_next_scheduled( Link_Scan::EVENT ) );
	}

	/**
	 * Moves the checks and failed checks of every link a day and a minute back.
	 */
	private function a_day_passes(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's table.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET checked = checked - INTERVAL 1441 MINUTE, failed = failed - INTERVAL 1441 MINUTE', Link_Scan::table() ) );
		delete_transient( Link_Scan::HOSTS );
	}

	public function test_an_external_link_is_listed_only_after_failed_checks_on_different_days(): void {
		self::factory()->post->create( array( 'post_content' => '<a href="https://slow.example/">a</a> <a href="https://gone.example/">b</a>' ) );
		$this->answers['https://slow.example/'] = 503;
		$this->answers['https://gone.example/'] = 410;

		// First failure: checked, not listed; the list says how many wait.
		$this->scan( true );
		$this->assertSame( array(), Link_Scan::problems() );
		$this->assertSame( 2, Link_Scan::summary()['external_pending'] );
		$this->assertSame( '1', $this->rows()['https://slow.example/']['failures'] );

		// The same day again: the scan does not ask, "Check again" asks but a failure on the same day does not count.
		$asked = count( $this->requests );
		$this->scan( true );
		$this->assertSame( $asked, count( $this->requests ), 'A scan asks an external URL at most once a day.' );
		Link_Scan::recheck( array_map( 'intval', array_column( $this->rows(), 'id' ) ) );
		$this->assertGreaterThan( $asked, count( $this->requests ) );
		$this->assertSame( '1', $this->rows()['https://slow.example/']['failures'] );

		// A day later: gone (410) is listed after 2, the server error waits for its third.
		$this->a_day_passes();
		$this->scan( true );
		$this->assertSame( array( 'https://gone.example/' ), array_column( Link_Scan::problems(), 'url' ) );
		$this->assertSame( 1, Link_Scan::open_count() );
		$this->a_day_passes();
		$this->scan( true );
		$this->assertEqualsCanonicalizing( array( 'https://gone.example/', 'https://slow.example/' ), array_column( Link_Scan::problems(), 'url' ) );
		$this->assertSame( '503', $this->rows()['https://slow.example/']['status'] );
		$this->assertSame( 0, Link_Scan::summary()['external_pending'] );

		// It works again: off the list, the count starts over.
		$this->answers['https://slow.example/'] = 200;
		$this->a_day_passes();
		$this->scan( true );
		$this->assertSame( array( 'https://gone.example/' ), array_column( Link_Scan::problems(), 'url' ) );
		$this->assertSame( '0', $this->rows()['https://slow.example/']['failures'] );
	}

	public function test_too_many_requests_counts_as_failed_and_is_listed_after_three(): void {
		self::factory()->post->create( array( 'post_content' => '<a href="https://busy.example/">a</a>' ) );
		$this->answers['https://busy.example/'] = 429;
		$this->scan( true );
		$this->a_day_passes();
		$this->scan( true );
		$this->assertSame( array(), Link_Scan::problems() );
		$this->a_day_passes();
		$this->scan( true );
		$this->assertSame( 'broken', Link_Scan::problem( 429, false ) );
		$this->assertSame( array( 'https://busy.example/' ), array_column( Link_Scan::problems(), 'url' ) );
		$this->assertSame( '', Link_Scan::problem( 429, true ), 'Only an external 429 counts.' );
	}

	public function test_one_host_is_asked_at_most_every_ten_seconds(): void {
		self::factory()->post->create( array( 'post_content' => '<a href="https://one.example/a">a</a> <a href="https://one.example/b">b</a> <a href="https://two.example/">c</a>' ) );
		Link_Scan::start( true );
		// Read the content one part per step (a deadline in the past), then one step that may not wait 10 seconds.
		while ( 'check' !== Link_Scan::state()['phase'] && Link_Scan::running() ) {
			Link_Scan::step( microtime( true ) - 1 );
		}
		$this->assertSame( array(), $this->requests );
		Link_Scan::step( microtime( true ) + 2 );
		$hosts = array_map( static fn( $request ) => wp_parse_url( $request[1], PHP_URL_HOST ), $this->requests );
		$this->assertEqualsCanonicalizing( array( 'one.example', 'two.example' ), array_values( $hosts ), 'The second URL of one.example waits; two.example does not.' );
		$this->assertTrue( Link_Scan::running(), 'The waiting URL is left for the next step.' );
	}

	public function test_a_new_link_takes_the_failed_checks_of_its_url(): void {
		self::factory()->post->create( array( 'post_content' => '<a href="https://flaky.example/">a</a>' ) );
		$this->answers['https://flaky.example/'] = 500;
		$this->scan( true );
		self::factory()->post->create( array( 'post_content' => '<a href="https://flaky.example/">again</a>' ) );
		$failures = array_column( array_filter( $this->rowsAll(), static fn( $row ) => 'https://flaky.example/' === $row['url'] ), 'failures' );
		$this->assertSame( array( '1', '1' ), $failures );
	}

	/**
	 * Every row of the table, also several per URL.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function rowsAll(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads the plugin's table.
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', Link_Scan::table() ), ARRAY_A );
	}

	public function test_a_step_that_can_only_wait_ends_and_leaves_the_scan_running(): void {
		self::factory()->post->create( array( 'post_content' => '<a href="https://held.example/">a</a>' ) );
		Link_Scan::start( true );
		while ( 'check' !== Link_Scan::state()['phase'] && Link_Scan::running() ) {
			Link_Scan::step( microtime( true ) - 1 );
		}
		// Another request holds the check (REST and cron at once): this step asks nothing and ends at once.
		$token = wpfair_redirect_migration_lock( Link_Scan::LOCK );
		$this->assertNotSame( '', $token );
		$start = microtime( true );
		Link_Scan::step( microtime( true ) + 5 );
		$this->assertLessThan( 1, microtime( true ) - $start, 'No busy loop until the deadline.' );
		$this->assertSame( array(), $this->requests );
		$this->assertTrue( Link_Scan::running() );
		$ids = array_map( 'intval', array_column( $this->rows(), 'id' ) );
		$this->assertSame( $ids, Link_Scan::recheck( $ids )['remaining'], '"Check again" leaves them for the next call.' );
		wpfair_redirect_migration_unlock( Link_Scan::LOCK, $token );
		Link_Scan::step( microtime( true ) + 5 );
		$this->assertCount( 1, $this->requests );
		$this->assertFalse( Link_Scan::running() );
	}

	public function test_migration_9_lets_earlier_external_failures_wait_for_their_next_check(): void {
		global $wpdb;
		self::factory()->post->create( array( 'post_content' => '<a href="https://was-down.example/">a</a> <a href="https://fine.example/">b</a> <a href="/lost/">c</a>' ) );
		$this->answers['https://was-down.example/'] = 503;
		$this->answers[ home_url( '/lost/' ) ]      = 404;
		$this->scan( true );
		// As version 8 stored them: listed after one failed check, no counter.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's table.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 503, failures = 0, failed = NULL WHERE url = 'https://was-down.example/'", Link_Scan::table() ) );
		$this->assertCount( 2, Link_Scan::problems() );
		wpfair_redirect_migrations()[9]();
		wpfair_redirect_migrations()[9]();
		$rows = $this->rows();
		$this->assertSame( array( '0', '1' ), array( $rows['https://was-down.example/']['status'], $rows['https://was-down.example/']['failures'] ) );
		$this->assertSame( $rows['https://was-down.example/']['checked'], $rows['https://was-down.example/']['failed'] );
		$this->assertSame( '200', $rows['https://fine.example/']['status'] );
		$this->assertSame( array( home_url( '/lost/' ) ), array_column( Link_Scan::problems(), 'url' ), 'Internal links keep their answer.' );
	}

	public function test_a_host_asked_by_another_request_waits_although_this_request_read_it_before(): void {
		global $wpdb;
		self::factory()->post->create( array( 'post_content' => '<a href="https://shared.example/x">a</a>' ) );
		Link_Scan::start( true );
		while ( 'check' !== Link_Scan::state()['phase'] && Link_Scan::running() ) {
			Link_Scan::step( microtime( true ) - 1 );
		}
		// This request read the hosts before (empty); another one then asked shared.example, straight in the database.
		set_transient( Link_Scan::HOSTS, array(), MINUTE_IN_SECONDS );
		get_transient( Link_Scan::HOSTS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- writes past the cache, as another request does.
		$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( array( 'shared.example' => microtime( true ) ) ) ), array( 'option_name' => '_transient_' . Link_Scan::HOSTS ) );
		Link_Scan::step( microtime( true ) + 2 );
		$this->assertSame( array(), $this->requests, 'The host waits its 10 seconds.' );
		$this->assertTrue( Link_Scan::running() );
	}

	public function test_a_file_in_a_moved_uploads_folder_is_found_where_it_lies(): void {
		$dir = trailingslashit( get_temp_dir() ) . 'wpfair-redirect-uploads-' . wp_generate_password( 8, false );
		wp_mkdir_p( $dir );
		file_put_contents( $dir . '/here.jpg', 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		// The uploads URL stays below the content URL, the folder lies elsewhere (#236).
		$moved = static function ( array $uploads ) use ( $dir ): array {
			$uploads['basedir'] = $dir;
			$uploads['baseurl'] = content_url( '/uploads' );
			return $uploads;
		};
		add_filter( 'upload_dir', $moved );
		self::factory()->post->create( array( 'post_content' => '<img src="/wp-content/uploads/here.jpg"> <img src="/wp-content/uploads/gone.jpg">' ) );
		$this->scan();
		remove_filter( 'upload_dir', $moved );
		wp_delete_file( $dir . '/here.jpg' );
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- test fixture.

		$rows = $this->rows();
		$this->assertSame( '200', $rows[ home_url( '/wp-content/uploads/here.jpg' ) ]['status'], 'Not a false 404.' );
		$this->assertSame( '404', $rows[ home_url( '/wp-content/uploads/gone.jpg' ) ]['status'] );
		$this->assertSame( array(), $this->requests, 'Both decided without a request.' );
	}

	public function test_an_uploads_folder_on_its_own_domain_does_not_claim_the_site_s_files(): void {
		$media = static function ( array $uploads ): array {
			$uploads['baseurl'] = 'https://media.example.com';
			return $uploads;
		};
		add_filter( 'upload_dir', $media );
		self::factory()->post->create( array( 'post_content' => '<a href="/wp-includes/js/jquery/jquery.js">a</a>' ) );
		$this->scan();
		remove_filter( 'upload_dir', $media );

		$this->assertSame( '200', $this->rows()[ home_url( '/wp-includes/js/jquery/jquery.js' ) ]['status'] );
	}
}
