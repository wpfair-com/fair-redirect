<?php
/**
 * Redirect engine: store validation, matching (types, flags, query modes, schedule, conditions), the
 * front-end hook and the number of queries per page view.
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Conditions;
use Wpfair\Redirect\Matcher;
use Wpfair\Redirect\Path;
use Wpfair\Redirect\Redirect_Store;
use Wpfair\Redirect\Redirector;

/**
 * Tests for src/class-redirect-store.php, src/class-matcher.php and src/class-redirector.php.
 */
class Test_Redirects extends WP_UnitTestCase {

	/**
	 * Redirects sent by Redirector::handle(): [location, status].
	 *
	 * @var array<int,array{0: string, 1: int}>
	 */
	private array $sent = array();

	public function set_up(): void {
		parent::set_up();
		$this->sent = array();
		add_filter( 'wpfair_redirect_exit', '__return_false' );
		add_filter(
			'wp_redirect',
			function ( $location, $status ) {
				$this->sent[] = array( $location, $status );
				// Stops wp_redirect() before it sends headers, which PHPUnit has already sent.
				return false;
			},
			10,
			2
		);
		// Import tests with a click log COMMIT inside the test transaction, which keeps their runs' stale mark.
		update_option( Redirect_Store::STALE, 0, true );
		delete_option( Redirect_Store::CACHE );
		Redirect_Store::rebuild();
	}

	public function tear_down(): void {
		// A test that failed inside a deferred run must not leave the next one deferred.
		Redirect_Store::resume();
		parent::tear_down();
	}

	/**
	 * Adds a redirect or fails the test.
	 *
	 * @param array<string,mixed> $data Redirect.
	 */
	private function add( array $data ): int {
		$id = Redirect_Store::insert( $data + array( 'target' => '/new' ) );
		$this->assertIsInt( $id, is_wp_error( $id ) ? $id->get_error_message() : '' );
		return $id;
	}

	/**
	 * Target URL for a request, or null.
	 *
	 * @param string              $uri     Request URI.
	 * @param array<string,mixed> $context Context overrides.
	 */
	private function target( string $uri, array $context = array() ): ?string {
		$match = Matcher::find( $uri, $context + $this->context() );
		return $match ? $match['url'] : null;
	}

	/**
	 * A neutral request context.
	 *
	 * @return array<string,mixed>
	 */
	private function context(): array {
		return array(
			'logged_in' => false,
			'roles'     => array(),
			'mobile'    => false,
			'language'  => '',
			'referrer'  => '',
			'agent'     => 'Mozilla/5.0',
			'cookies'   => array(),
			'not_found' => true,
		);
	}

	public function test_paths_are_compared_decoded_and_relative_to_the_home_url(): void {
		$this->assertSame( '/café', Path::split( '/caf%C3%A9' )['path'] );
		$this->assertSame( '/a/b', Path::split( home_url( '/a//b' ) )['path'] );
		$this->assertSame( 'x=1', Path::split( '/a?x=1' )['query'] );
	}

	public function test_source_hashes_stay_as_stored(): void {
		// Stored rows were hashed with mb_strtolower(); the fallback without mbstring must not change them (#195).
		$this->assertSame( md5( '/über/seite' ), Path::hash( '/Über/SEITE/', true, true ) );
		$this->assertSame( md5( '/old-page' ), Path::hash( '/Old-Page', true, false ) );
		$this->assertSame( md5( '/Old-Page/' ), Path::hash( '/Old-Page/', false, false ) );
	}

	public function test_exact_redirect_with_case_and_slash_flags(): void {
		$this->add( array( 'source' => '/Old-Page/' ) );
		$this->assertSame( home_url( '/new' ), $this->target( '/old-page' ) );
		$this->assertSame( home_url( '/new' ), $this->target( '/OLD-PAGE/' ) );

		$this->add(
			array(
				'source'       => '/Strict',
				'ignore_case'  => false,
				'ignore_slash' => false,
			)
		);
		$this->assertNotNull( $this->target( '/Strict' ) );
		$this->assertNull( $this->target( '/strict' ) );
		$this->assertNull( $this->target( '/Strict/' ) );
	}

	public function test_wildcard_carries_the_rest_over(): void {
		$this->add(
			array(
				'source'     => '/blog/*',
				'target'     => '/news/*',
				'match_type' => 'wildcard',
			)
		);
		$this->assertSame( home_url( '/news/2024/hello' ), $this->target( '/blog/2024/hello' ) );
		$this->assertNull( $this->target( '/blogger' ) );
	}

	public function test_regex_with_captures(): void {
		$this->add(
			array(
				'source'     => '^/product/(\d+)$',
				'target'     => '/shop/item-$1',
				'match_type' => 'regex',
			)
		);
		$this->assertSame( home_url( '/shop/item-42' ), $this->target( '/product/42' ) );
		$this->assertNull( $this->target( '/product/abc' ) );
	}

	public function test_invalid_regex_is_refused_on_save_and_never_breaks_a_page_view(): void {
		$result = Redirect_Store::insert(
			array(
				'source'     => '/(unclosed',
				'target'     => '/x',
				'match_type' => 'regex',
			)
		);
		$this->assertWPError( $result );
		$this->assertSame( 'wpfair_redirect_regex_invalid', $result->get_error_code() );

		// A broken pattern that reached the cache anyway is skipped.
		$broken = Matcher::compile(
			Redirect_Store::prepare(
				array(
					'source'     => '/(broken',
					'match_type' => 'regex',
					'target'     => '/x',
				),
				Redirect_Store::defaults()
			)
		);
		update_option(
			Redirect_Store::CACHE,
			array(
				'v'        => Redirect_Store::CACHE_VERSION,
				'exact'    => 0,
				'filter'   => '',
				'patterns' => array( array( 99, $broken['regex'], $broken['prefix'], false, true ) ),
				'index'    => array(),
				'any'      => array( 0 ),
			)
		);
		$this->assertNull( $this->target( '/anything' ) );
	}

	public function test_a_pattern_that_backtracks_on_a_long_path_is_refused_on_save(): void {
		// A host value other than the probe's own, which must survive the probe (#195).
		$host = ini_get( 'pcre.backtrack_limit' );
		ini_set( 'pcre.backtrack_limit', '5000000' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- test.
		$sources = array(
			array( '^/(a+)+$', 'regex' ),
			array( '^/(\d+)+$', 'regex' ),
			array( '^/([^/]+)*$', 'regex' ),
			array( '/*a*!a', 'wildcard' ),
		);
		foreach ( $sources as list( $source, $type ) ) {
			$result = Redirect_Store::insert(
				array(
					'source'     => $source,
					'target'     => '/x',
					'match_type' => $type,
				)
			);
			$this->assertWPError( $result, $source );
			$this->assertSame( 'wpfair_redirect_pattern_slow', $result->get_error_code(), $source );
		}
		$this->assertSame( '5000000', ini_get( 'pcre.backtrack_limit' ), 'The probe puts the limit back.' );
		ini_set( 'pcre.backtrack_limit', (string) $host ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- test.
	}

	public function test_normal_patterns_and_long_alternations_pass_the_probe(): void {
		$slugs   = implode( '|', array_map( static fn( $i ) => "old-page-$i", range( 1, 140 ) ) );
		$sources = array(
			array( '/blog/*', 'wildcard' ),
			array( '/shop/*/item-*', 'wildcard' ),
			array( '^/category/([^/]+)/page/(\d+)/?$', 'regex' ),
			array( '^/(.*)/(.*)/(.*)$', 'regex' ),
			array( "^/($slugs)/?$", 'regex' ),
			array( "($slugs)", 'regex' ),
		);
		foreach ( $sources as list( $source, $type ) ) {
			$this->assertIsInt(
				Redirect_Store::insert(
					array(
						'source'     => $source,
						'target'     => '/x',
						'match_type' => $type,
					)
				),
				$source
			);
		}
	}

	public function test_catastrophic_regex_stored_before_keeps_working_and_never_breaks_a_page_view(): void {
		global $wpdb;
		$row = Redirect_Store::prepare(
			array(
				'source'     => '^/(a+)+$',
				'match_type' => 'regex',
				'target'     => '/x',
			),
			Redirect_Store::defaults()
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- a row saved before the probe existed.
		$wpdb->insert(
			wpfair_redirect_tables()['redirects'],
			array(
				'source'      => $row['source'],
				'source_hash' => md5( $row['source'] ),
				'match_type'  => 'regex',
				'target'      => '/x',
				'created_at'  => current_time( 'mysql', true ),
				'updated_at'  => current_time( 'mysql', true ),
			)
		);
		$id = (int) $wpdb->insert_id;
		Redirect_Store::rebuild();
		$this->assertSame( home_url( '/x' ), $this->target( '/aaa' ) );
		$this->assertNull( $this->target( '/' . str_repeat( 'a', 5000 ) . 'b' ), 'PCRE gives up; no redirect, no error.' );
		$this->assertTrue( Redirect_Store::update( $id, array( 'target' => '/y' ) ), 'A save that leaves the source alone is not probed.' );
		$result = Redirect_Store::update( $id, array( 'source' => '^/(a|aa)+$' ) );
		$this->assertSame( 'wpfair_redirect_pattern_slow', $result->get_error_code(), 'A changed source is.' );
	}

	public function test_query_modes(): void {
		$this->add(
			array(
				'source'     => '/pass',
				'query_mode' => 'pass',
			)
		);
		$this->add(
			array(
				'source'     => '/ignore',
				'query_mode' => 'ignore',
			)
		);
		$this->add(
			array(
				'source'     => '/exact?id=5',
				'query_mode' => 'exact',
			)
		);
		$this->assertSame( home_url( '/new?utm=x' ), $this->target( '/pass?utm=x' ) );
		$this->assertSame( home_url( '/new' ), $this->target( '/ignore?utm=x' ) );
		$this->assertNotNull( $this->target( '/exact?id=5' ) );
		$this->assertNull( $this->target( '/exact?id=5&b=1' ) );
		$this->assertNull( $this->target( '/exact' ) );
	}

	public function test_a_source_with_a_query_needs_those_arguments(): void {
		$this->add( array( 'source' => '/page?id=5' ) );
		$this->assertNotNull( $this->target( '/page?id=5&utm=x' ) );
		$this->assertNull( $this->target( '/page?id=6' ) );
	}

	public function test_status_codes_and_gone_without_target(): void {
		foreach ( array( 301, 302, 303, 307, 308 ) as $code ) {
			$this->add(
				array(
					'source'      => "/code-$code",
					'status_code' => $code,
				)
			);
			$this->assertSame( $code, Matcher::find( "/code-$code", $this->context() )['code'] );
		}
		$id    = $this->add(
			array(
				'source'      => '/gone',
				'status_code' => 410,
				'target'      => '/ignored',
			)
		);
		$match = Matcher::find( '/gone', $this->context() );
		$this->assertSame( 410, $match['code'] );
		$this->assertSame( '', $match['url'] );
		$this->assertSame( 'none', Redirect_Store::get( $id )['target_type'] );
	}

	public function test_post_target_follows_permalink_changes(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$post = self::factory()->post->create( array( 'post_name' => 'first-name' ) );
		$this->add(
			array(
				'source'      => '/old',
				'target_type' => 'post',
				'target_id'   => $post,
			)
		);
		wp_update_post(
			array(
				'ID'        => $post,
				'post_name' => 'second-name',
			)
		);
		$this->assertSame( home_url( '/second-name/' ), $this->target( '/old' ) );
	}

	public function test_schedule(): void {
		$this->add(
			array(
				'source'    => '/later',
				'starts_at' => gmdate( 'c', time() + HOUR_IN_SECONDS ),
			)
		);
		$this->add(
			array(
				'source'  => '/over',
				'ends_at' => gmdate( 'c', time() - HOUR_IN_SECONDS ),
			)
		);
		$this->add(
			array(
				'source'    => '/now',
				'starts_at' => gmdate( 'c', time() - HOUR_IN_SECONDS ),
				'ends_at'   => gmdate( 'c', time() + HOUR_IN_SECONDS ),
			)
		);
		$this->assertNull( $this->target( '/later' ) );
		$this->assertNull( $this->target( '/over' ) );
		$this->assertNotNull( $this->target( '/now' ) );
	}

	public function test_a_hit_limit_ends_a_redirect_and_a_fallback_url_takes_over(): void {
		global $wpdb;
		$limited  = $this->add(
			array(
				'source'   => '/limited',
				'max_hits' => 3,
			)
		);
		$fallback = $this->add(
			array(
				'source'      => '/promo',
				'max_hits'    => 1,
				'fallback'    => '/promo-ended',
				'status_code' => 307,
			)
		);
		$dated    = $this->add(
			array(
				'source'   => '/dated',
				'ends_at'  => gmdate( 'c', time() - HOUR_IN_SECONDS ),
				'fallback' => 'https://example.com/later',
			)
		);
		$gone     = $this->add(
			array(
				'source'      => '/gone',
				'status_code' => 410,
				'ends_at'     => gmdate( 'c', time() - HOUR_IN_SECONDS ),
				'fallback'    => '/back',
			)
		);
		$this->add(
			array(
				'source'    => '/not-yet',
				'starts_at' => gmdate( 'c', time() + HOUR_IN_SECONDS ),
				'ends_at'   => gmdate( 'c', time() + 2 * HOUR_IN_SECONDS ),
				'fallback'  => '/never',
			)
		);
		$this->add(
			array(
				'source'   => '/self',
				'max_hits' => 1,
				'fallback' => '/self',
			)
		);
		$this->assertSame( home_url( '/new' ), $this->target( '/limited' ) );
		$this->assertSame( home_url( '/new' ), $this->target( '/promo' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test setup: the counter as Stats leaves it.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = 3 WHERE id IN (%d, %d)', Redirect_Store::table(), $limited, $fallback ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test setup.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = 1 WHERE source = %s', Redirect_Store::table(), '/self' ) );
		$this->assertNull( $this->target( '/limited' ), 'Ended without a fallback: no redirect.' );
		$match = Matcher::find( '/promo', $this->context() );
		$this->assertSame( array( 307, home_url( '/promo-ended' ) ), array( $match['code'], $match['url'] ) );
		$this->assertSame( 'https://example.com/later', $this->target( '/dated' ) );
		$this->assertSame( array( 302, home_url( '/back' ) ), array( Matcher::find( '/gone', $this->context() )['code'], Matcher::find( '/gone', $this->context() )['url'] ), 'A 410 has no target; the fallback is temporary.' );
		$this->assertNull( $this->target( '/not-yet' ), 'Before the start there is no fallback.' );
		$this->assertNull( $this->target( '/self' ), 'A fallback to the same URL would loop.' );
		$this->assertNotEmpty( $dated . $gone );
	}

	public function test_a_fallback_url_needs_an_end(): void {
		$result = Redirect_Store::insert(
			array(
				'source'   => '/no-end',
				'target'   => '/x',
				'fallback' => '/after',
			)
		);
		$this->assertSame( 'wpfair_redirect_fallback', $result->get_error_code() );
		$id = $this->add(
			array(
				'source'   => '/capped',
				'max_hits' => -5,
			)
		);
		$this->assertSame( 5, Redirect_Store::get( $id )['max_hits'], 'absint, as the REST schema refuses negatives anyway.' );
	}

	public function test_disabled_redirects_do_not_match(): void {
		$this->add(
			array(
				'source'  => '/off',
				'enabled' => false,
			)
		);
		$this->assertNull( $this->target( '/off' ) );
	}

	/**
	 * Condition, a context that passes and one that fails.
	 *
	 * @return array<string,array{0: array<string,string>, 1: array<string,mixed>, 2: array<string,mixed>}>
	 */
	public static function conditions(): array {
		return array(
			'logged in'     => array(
				array(
					'type'  => 'login',
					'value' => 'in',
				),
				array( 'logged_in' => true ),
				array( 'logged_in' => false ),
			),
			'role'          => array(
				array(
					'type'  => 'role',
					'value' => 'editor',
				),
				array( 'roles' => array( 'editor' ) ),
				array( 'roles' => array( 'author' ) ),
			),
			'mobile'        => array(
				array(
					'type'  => 'device',
					'value' => 'mobile',
				),
				array( 'mobile' => true ),
				array( 'mobile' => false ),
			),
			'language'      => array(
				array(
					'type'  => 'language',
					'value' => 'de',
				),
				array( 'language' => 'en-us,de;q=0.7' ),
				array( 'language' => 'en-us,fr;q=0.7' ),
			),
			'referrer'      => array(
				array(
					'type'     => 'referrer',
					'operator' => 'contains',
					'value'    => 'google.',
				),
				array( 'referrer' => 'https://www.google.com/' ),
				array( 'referrer' => '' ),
			),
			'cookie absent' => array(
				array(
					'type'     => 'cookie',
					'operator' => 'not_exists',
					'value'    => 'seen',
				),
				array( 'cookies' => array() ),
				array( 'cookies' => array( 'seen' ) ),
			),
			'agent'         => array(
				array(
					'type'  => 'agent',
					'value' => 'iPhone',
				),
				array( 'agent' => 'Mozilla (iPhone)' ),
				array( 'agent' => 'Mozilla (Windows)' ),
			),
			'404 only'      => array(
				array(
					'type'  => 'not_found',
					'value' => 'yes',
				),
				array( 'not_found' => true ),
				array( 'not_found' => false ),
			),
			'country'       => array(
				array(
					'type'  => 'country',
					'value' => 'de, at',
				),
				array( 'country' => 'AT' ),
				array( 'country' => 'CH' ),
			),
			'not country'   => array(
				array(
					'type'     => 'country',
					'operator' => 'not',
					'value'    => 'DE',
				),
				array( 'country' => 'FR' ),
				array( 'country' => '' ),
			),
			'office hours'  => array(
				array(
					'type'  => 'time',
					'value' => '09:00-17:00',
				),
				array( 'minute' => 9 * 60 ),
				array( 'minute' => 17 * 60 ),
			),
			'overnight'     => array(
				array(
					'type'  => 'time',
					'value' => '22:00 - 06:00',
				),
				array( 'minute' => 5 * 60 + 59 ),
				array( 'minute' => 6 * 60 ),
			),
			'workdays'      => array(
				array(
					'type'  => 'weekday',
					'value' => '1-5',
				),
				array( 'weekday' => 5 ),
				array( 'weekday' => 6 ),
			),
			'not sunday'    => array(
				array(
					'type'     => 'weekday',
					'operator' => 'not',
					'value'    => '7',
				),
				array( 'weekday' => 1 ),
				array( 'weekday' => 7 ),
			),
		);
	}

	/**
	 * Every condition type passes and fails.
	 *
	 * @dataProvider conditions
	 *
	 * @param array<string,string> $condition Condition.
	 * @param array<string,mixed>  $pass      Context that passes.
	 * @param array<string,mixed>  $fail      Context that fails.
	 */
	public function test_condition( array $condition, array $pass, array $fail ): void {
		$this->add(
			array(
				'source'     => '/conditional',
				'conditions' => array( $condition ),
			)
		);
		$this->assertNotNull( $this->target( '/conditional', $pass ) );
		$this->assertNull( $this->target( '/conditional', $fail ) );
	}

	public function test_same_source_with_different_conditions_is_allowed_but_a_duplicate_is_not(): void {
		$first = $this->add( array( 'source' => '/twice' ) );
		$this->add(
			array(
				'source'     => '/twice',
				'target'     => '/mobile',
				'conditions' => array(
					array(
						'type'  => 'device',
						'value' => 'mobile',
					),
				),
			)
		);
		$duplicate = Redirect_Store::insert(
			array(
				'source' => '/TWICE/',
				'target' => '/x',
			)
		);
		$this->assertWPError( $duplicate );
		$this->assertSame( 'wpfair_redirect_duplicate', $duplicate->get_error_code() );
		// The quick-add row offers to edit the existing one (#181).
		$this->assertSame( $first, $duplicate->get_error_data()['id'] );
	}

	public function test_validation_messages(): void {
		$this->assertSame( 'wpfair_redirect_source_missing', Redirect_Store::insert( array( 'source' => '' ) )->get_error_code() );
		$this->assertSame(
			'wpfair_redirect_target_missing',
			Redirect_Store::insert(
				array(
					'source' => '/a',
					'target' => '',
				)
			)->get_error_code()
		);
		$this->assertSame(
			'wpfair_redirect_loop',
			Redirect_Store::insert(
				array(
					'source' => '/same',
					'target' => home_url( '/same/' ),
				)
			)->get_error_code()
		);
		// "Post or page" with nothing picked says so, not that the post does not exist (#181).
		$this->assertStringStartsWith(
			'No post or page is chosen.',
			Redirect_Store::insert(
				array(
					'source'      => '/b',
					'target_type' => 'post',
					'target_id'   => 0,
				)
			)->get_error_message()
		);
	}

	public function test_local_targets_are_stored_as_paths(): void {
		$id = $this->add(
			array(
				'source' => '/a',
				'target' => home_url( '/b?x=1' ),
			)
		);
		$this->assertSame( '/b?x=1', Redirect_Store::get( $id )['target'] );
	}

	public function test_a_page_view_without_a_redirect_costs_no_query(): void {
		global $wpdb;
		Redirect_Store::rebuild();
		$before = $wpdb->num_queries;
		Matcher::find( '/nothing', $this->context() );
		$this->assertSame( 0, $wpdb->num_queries - $before );

		$this->add( array( 'source' => '/exists' ) );
		$this->add(
			array(
				'source'     => '/pattern/*',
				'match_type' => 'wildcard',
			)
		);
		// A page view without a redirect: the filter and the index of the cache answer, no query.
		$before = $wpdb->num_queries;
		$this->assertNull( Matcher::find( '/some/page', $this->context() ) );
		$this->assertSame( 0, $wpdb->num_queries - $before );
		// A pattern that matches: its row by primary key, one query; the exact table is not asked.
		$before = $wpdb->num_queries;
		$this->assertNotNull( Matcher::find( '/pattern/x', $this->context() ) );
		$this->assertSame( 1, $wpdb->num_queries - $before );
		// An exact redirect costs one.
		$before = $wpdb->num_queries;
		$this->assertNotNull( Matcher::find( '/exists', $this->context() ) );
		$this->assertSame( 1, $wpdb->num_queries - $before );
		// Above Redirect_Store::FILTER_MAX the cache has no filter, and every lookup asks the table first.
		$cache           = Redirect_Store::cache();
		$cache['filter'] = null;
		update_option( Redirect_Store::CACHE, $cache );
		$before = $wpdb->num_queries;
		Matcher::find( '/some/page', $this->context() );
		$this->assertSame( 1, $wpdb->num_queries - $before );
		$before = $wpdb->num_queries;
		Matcher::find( '/pattern/x', $this->context() );
		$this->assertSame( 2, $wpdb->num_queries - $before );
	}

	/**
	 * Moves the stale mark back by more than Redirect_Store::STALE_AFTER, as if that time had passed.
	 */
	private function expire_mark(): void {
		$this->assertGreaterThan( 0, Redirect_Store::mark(), 'A deferred write set the mark.' );
		update_option( Redirect_Store::STALE, time() - Redirect_Store::STALE_AFTER - 1 );
	}

	/**
	 * Queries of one lookup.
	 *
	 * @param string $uri Request URI.
	 */
	private function queries( string $uri ): int {
		global $wpdb;
		$before = $wpdb->num_queries;
		Matcher::find( $uri, $this->context() );
		return $wpdb->num_queries - $before;
	}

	public function test_a_deferred_run_that_ends_before_resume_leaves_no_redirect_outside_the_cache(): void {
		$this->add( array( 'source' => '/before' ) );
		// An import batch that writes and then dies before resume() (#220).
		Redirect_Store::defer();
		$id = $this->add( array( 'source' => '/imported' ) );
		$this->add(
			array(
				'source'     => '/imp/*',
				'match_type' => 'wildcard',
			)
		);
		$this->assertTrue( Redirect_Store::stale(), 'The first deferred write sets the mark.' );
		$cache = get_option( Redirect_Store::CACHE );
		$this->assertStringNotContainsString( substr( Redirect_Store::source_hash( Redirect_Store::get( $id ) ), 0, 8 ), (string) $cache['filter'] );
		// The next request: the exact redirect is found in the table, although the filter lacks it.
		$this->assertSame( home_url( '/new' ), Matcher::find( '/imported', $this->context() )['url'] ?? null );
		$this->assertSame( 1, $this->queries( '/nothing' ), 'While the mark is active, a page view asks the table once.' );

		// A retry (the next request) finds only existing items and writes nothing; its resume() still rebuilds.
		Redirect_Store::defer();
		$this->assertInstanceOf(
			WP_Error::class,
			Redirect_Store::insert(
				array(
					'source' => '/imported',
					'target' => '/new',
				)
			)
		);
		Redirect_Store::resume();
		$cache = get_option( Redirect_Store::CACHE );
		$this->assertStringContainsString( substr( Redirect_Store::source_hash( Redirect_Store::get( $id ) ), 0, 8 ), (string) $cache['filter'] );
		$this->assertNotNull( Matcher::find( '/imp/x', $this->context() ) );
		// The mark stays active until it expires: another run may still write.
		$this->assertTrue( Redirect_Store::stale() );
		$this->expire_mark();
		$this->assertGreaterThan( 0, $this->queries( '/nothing' ), 'One more rebuild after the expiry.' );
		$this->assertSame( Redirect_Store::mark(), get_option( Redirect_Store::CACHE )['stale_seen'] );
		$this->assertSame( 0, $this->queries( '/nothing' ), 'An expired mark that a rebuild covered costs no query.' );
	}

	public function test_the_stale_mark_is_set_before_the_first_deferred_write(): void {
		$table = Redirect_Store::table();
		$seen  = array();
		$spy   = static function ( string $sql ) use ( $table, &$seen ): string {
			foreach ( array( 'INSERT INTO `' . $table . '`', 'UPDATE `' . $table . '`', 'DELETE FROM `' . $table . '`' ) as $start ) {
				if ( str_starts_with( $sql, $start ) ) {
					$seen[] = Redirect_Store::mark();
				}
			}
			return $sql;
		};
		$id    = $this->add( array( 'source' => '/a' ) );
		// A dry run or a run that writes nothing sets no mark.
		Redirect_Store::defer();
		Redirect_Store::resume();
		$this->assertSame( 0, Redirect_Store::mark() );
		// A process killed right after the INSERT finds the mark already set (#220).
		add_filter( 'query', $spy );
		Redirect_Store::defer();
		$this->add( array( 'source' => '/b' ) );
		$this->assertGreaterThan( 0, $seen[0] ?? 0, 'Set before the INSERT.' );
		Redirect_Store::resume();
		// The same for an update and a delete as the first write of a run.
		foreach ( array( fn() => Redirect_Store::update( $id, array( 'target' => '/c' ) ), fn() => Redirect_Store::delete( array( $id ) ) ) as $write ) {
			update_option( Redirect_Store::STALE, 0 );
			$seen = array();
			Redirect_Store::defer();
			$write();
			$this->assertGreaterThan( 0, $seen[0] ?? 0 );
			Redirect_Store::resume();
		}
		remove_filter( 'query', $spy );
	}

	public function test_an_expired_mark_rebuilds_on_the_next_read(): void {
		Redirect_Store::defer();
		$this->add(
			array(
				'source'     => '/imp/*',
				'match_type' => 'wildcard',
			)
		);
		// An active mark: the run may still be writing, so the front end does not rebuild yet.
		$this->assertNull( Matcher::find( '/imp/x', $this->context() ) );
		// The run was killed, without a shutdown handler, more than STALE_AFTER ago.
		$this->expire_mark();
		$this->assertNotNull( Matcher::find( '/imp/x', $this->context() ) );
		$this->assertFalse( Redirect_Store::stale() );
		Redirect_Store::resume();
	}

	public function test_a_rebuild_elsewhere_during_a_deferred_run_loses_no_redirect(): void {
		// Run A writes and sets the mark.
		Redirect_Store::defer();
		$this->add( array( 'source' => '/first' ) );
		$mark = Redirect_Store::mark();
		// Another request rebuilds right after: a single edit, another run's resume(), a page view. It reads
		// the mark and the table; it never writes the mark, so A's mark stays as it is.
		Redirect_Store::rebuild();
		$this->assertSame( $mark, Redirect_Store::mark() );
		$this->assertSame( 0, get_option( Redirect_Store::CACHE )['stale_seen'], 'An active mark is not taken as covered.' );
		// A writes on within 30 seconds, so it does not mark again, and is then killed.
		$id = $this->add( array( 'source' => '/later' ) );
		$this->assertSame( $mark, Redirect_Store::mark() );
		$this->assertStringNotContainsString( substr( Redirect_Store::source_hash( Redirect_Store::get( $id ) ), 0, 8 ), (string) get_option( Redirect_Store::CACHE )['filter'] );
		$this->assertNotNull( Matcher::find( '/later', $this->context() ), 'The table answers while the mark is active.' );
		// More than STALE_AFTER later: the next lookup rebuilds once and holds both redirects.
		$this->expire_mark();
		$this->assertNotNull( Matcher::find( '/later', $this->context() ) );
		$cache = get_option( Redirect_Store::CACHE );
		$this->assertSame( 2, $cache['exact'] );
		$this->assertStringContainsString( substr( Redirect_Store::source_hash( Redirect_Store::get( $id ) ), 0, 8 ), (string) $cache['filter'] );
		$this->assertSame( 0, $this->queries( '/nothing' ) );
	}

	public function test_a_deferred_run_without_a_stored_cache_loses_no_redirect(): void {
		delete_option( Redirect_Store::CACHE );
		Redirect_Store::defer();
		$this->add( array( 'source' => '/first' ) );
		$this->assertTrue( Redirect_Store::stale() );
		// A page view builds the missing cache meanwhile; the run writes on and is killed.
		Redirect_Store::cache();
		$this->add( array( 'source' => '/second' ) );
		$this->assertNotNull( Matcher::find( '/second', $this->context() ), 'The table answers while the mark is active.' );
		$this->expire_mark();
		$this->assertNotNull( Matcher::find( '/second', $this->context() ) );
		$this->assertSame( 2, get_option( Redirect_Store::CACHE )['exact'] );
		$this->assertSame( 0, $this->queries( '/nothing' ) );
	}

	public function test_the_shutdown_handler_finishes_a_deferred_run(): void {
		Redirect_Store::defer();
		$this->add(
			array(
				'source'     => '/imp/*',
				'match_type' => 'wildcard',
			)
		);
		// A fatal error or the time limit ends the request before resume().
		Redirect_Store::shutdown();
		$this->assertNotNull( Matcher::find( '/imp/x', $this->context() ) );
		// The run is over: the next write rebuilds right away.
		$this->add( array( 'source' => '/after' ) );
		$this->assertSame( 1, get_option( Redirect_Store::CACHE )['exact'] );
	}

	public function test_the_options_a_page_view_reads_cost_no_query(): void {
		global $wpdb;
		// A site from before schema version 12: neither option was stored.
		delete_option( 'wpfair_redirect_settings' );
		delete_option( Wpfair\Redirect\Trace::OPTION );
		wpfair_redirect_migrations()[12]();
		$this->go_to( '/no-redirect-here' );
		$_SERVER['REQUEST_URI']    = '/no-redirect-here';
		$_SERVER['REQUEST_METHOD'] = 'GET';
		// A new request loads the autoloaded options once; reading the plugin's options costs nothing more (#195).
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_load_alloptions();
		$before = $wpdb->num_queries;
		Wpfair\Redirect\Trace::active();
		wpfair_redirect_get_settings();
		Redirector::handle();
		$this->assertSame( 0, $wpdb->num_queries - $before );

		// A stopped trace keeps its option, autoloaded.
		Wpfair\Redirect\Trace::start( 15 );
		Wpfair\Redirect\Trace::stop();
		$this->assertFalse( Wpfair\Redirect\Trace::active() );
		$this->assertArrayHasKey( Wpfair\Redirect\Trace::OPTION, wp_load_alloptions() );
	}

	public function test_the_request_context_is_built_only_when_a_redirect_needs_it(): void {
		$dates = 0;
		add_filter(
			'wp_date',
			static function ( $date ) use ( &$dates ) {
				++$dates;
				return $date;
			}
		);
		$this->go_to( '/no-redirect-here' );
		$_SERVER['REQUEST_URI']    = '/no-redirect-here';
		$_SERVER['REQUEST_METHOD'] = 'GET';
		Redirector::handle();
		$this->assertSame( 0, $dates, 'A page view without a redirect builds no context (#195).' );

		$this->add( array( 'source' => '/plain' ) );
		$this->add(
			array(
				'source'     => '/mobile-only',
				'conditions' => array(
					array(
						'type'  => 'device',
						'value' => 'mobile',
					),
				),
			)
		);
		$calls   = 0;
		$context = function () use ( &$calls ): array {
			++$calls;
			return $this->context();
		};
		$this->assertNotNull( Matcher::find( '/plain', $context ) );
		$this->assertSame( 0, $calls, 'A redirect without conditions needs no context.' );
		$this->assertNull( Matcher::find( '/mobile-only', $context ) );
		$this->assertSame( 1, $calls );
	}

	public function test_the_filter_never_hides_an_exact_redirect(): void {
		for ( $i = 0; $i < 50; $i++ ) {
			$this->add(
				array(
					'source'       => "/Page-$i/",
					'ignore_case'  => 0 === $i % 2,
					'ignore_slash' => 0 === $i % 3,
				)
			);
		}
		$this->assertSame( 50 * 8, strlen( (string) Redirect_Store::cache()['filter'] ) );
		foreach ( array( '/Page-0/', '/page-0', '/Page-3', '/Page-1/', '/Page-49/' ) as $path ) {
			$this->assertNotNull( $this->target( $path ), $path );
		}
		$this->assertNull( $this->target( '/page-1/' ), 'Case counts for an odd number.' );
		$this->assertNull( $this->target( '/Page-1' ), 'The slash counts for 1.' );
	}

	public function test_patterns_are_found_through_the_index_in_their_order(): void {
		$this->add(
			array(
				'source'     => '/shop/*',
				'match_type' => 'wildcard',
				'target'     => '/first/*',
			)
		);
		$this->add(
			array(
				'source'     => '^/(shop|store)/(.*)$',
				'match_type' => 'regex',
				'target'     => '/second/$2',
			)
		);
		$this->add(
			array(
				'source'      => '^/Docs/a?b/(.*)',
				'match_type'  => 'regex',
				'ignore_case' => false,
				'target'      => '/docs/$1',
			)
		);
		$this->add(
			array(
				'source'     => 'ends-with-this$',
				'match_type' => 'regex',
				'target'     => '/end',
			)
		);
		$cache = Redirect_Store::cache();
		$this->assertSame( array( 'shop', 'docs' ), array_keys( $cache['index'] ) );
		$this->assertSame( array( '/shop/', '', '/Docs/', '' ), array_column( $cache['patterns'], 2 ) );
		$this->assertSame( home_url( '/first/x' ), $this->target( '/SHOP/x' ), 'First in order, case ignored.' );
		$this->assertSame( home_url( '/second/x' ), $this->target( '/store/x' ), 'An alternative has no prefix.' );
		$this->assertSame( home_url( '/docs/z' ), $this->target( '/Docs/ab/z' ) );
		$this->assertSame( home_url( '/docs/z' ), $this->target( '/Docs/b/z' ), 'a? is optional; the literal stops before it.' );
		$this->assertNull( $this->target( '/docs/ab/z' ), 'Case counts.' );
		$this->assertSame( home_url( '/end' ), $this->target( '/any/where/ends-with-this' ) );
	}

	public function test_protected_paths_never_redirect(): void {
		$this->add(
			array(
				'source'     => '/*',
				'match_type' => 'wildcard',
				'target'     => '/elsewhere',
			)
		);
		foreach ( array( '/wp-admin/', '/wp-login.php', '/wp-json/wp/v2/posts', '/xmlrpc.php', '/wp-cron.php' ) as $path ) {
			$this->assertTrue( Redirector::is_protected( $path ), $path );
		}
		$this->assertFalse( Redirector::is_protected( '/wp-admin-guide' ) );
	}

	public function test_front_end_sends_the_redirect_and_counts_it(): void {
		$id = $this->add(
			array(
				'source'      => '/from-here',
				'status_code' => 302,
			)
		);
		$this->go_to( '/from-here' );
		$_SERVER['REQUEST_URI']    = '/from-here';
		$_SERVER['REQUEST_METHOD'] = 'GET';
		Redirector::handle();
		$this->assertSame( array( array( home_url( '/new' ), 302 ) ), $this->sent );
		$this->assertSame( 1, Redirect_Store::get( $id )['hits'] );
	}

	public function test_a_hit_limit_counts_even_with_statistics_off(): void {
		update_option( 'wpfair_redirect_settings', array( 'stats' => false ) );
		$limited = $this->add(
			array(
				'source'   => '/counted',
				'max_hits' => 5,
			)
		);
		$open    = $this->add( array( 'source' => '/not-counted' ) );
		foreach ( array( '/counted', '/not-counted' ) as $path ) {
			$this->go_to( $path );
			$_SERVER['REQUEST_URI']    = $path;
			$_SERVER['REQUEST_METHOD'] = 'GET';
			Redirector::handle();
		}
		$this->assertSame( 1, Redirect_Store::get( $limited )['hits'] );
		$this->assertSame( 0, Redirect_Store::get( $open )['hits'], 'Without a limit nothing is written when statistics are off.' );
	}

	public function test_deleting_the_statistics_keeps_hit_limits_where_they_are(): void {
		global $wpdb;
		$used    = $this->add(
			array(
				'source'   => '/used-up',
				'max_hits' => 2,
				'fallback' => '/after',
			)
		);
		$running = $this->add(
			array(
				'source'   => '/running',
				'max_hits' => 10,
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test setup.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = CASE id WHEN %d THEN 2 ELSE 4 END WHERE id IN (%d, %d)', Redirect_Store::table(), $used, $used, $running ) );
		try {
			Wpfair\Redirect\Stats::clear();
			$this->assertSame( home_url( '/after' ), $this->target( '/used-up' ), 'Still ended: the limit became an end date.' );
			$this->assertSame( 6, Redirect_Store::get( $running )['max_hits'] );
			$this->assertSame( 0, Redirect_Store::get( $running )['hits'] );
		} finally {
			// TRUNCATE committed the test transaction; remove the rows for the next tests.
			Redirect_Store::delete( array( $used, $running ) );
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test cleanup.
		}
	}

	public function test_a_fallback_passes_the_query_on_and_may_share_the_path(): void {
		global $wpdb;
		$this->add(
			array(
				'source'   => '/sale',
				'max_hits' => 1,
				'fallback' => '/sale?ended=1',
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test setup.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = 1 WHERE source = %s', Redirect_Store::table(), '/sale' ) );
		$this->assertSame( home_url( '/sale?ended=1&ref=news' ), $this->target( '/sale?ref=news' ), 'Pass on keeps ref, the fallback adds its own argument.' );
		$this->assertNull( $this->target( '/sale?ended=1' ), 'The fallback itself is not redirected again.' );
	}

	public function test_an_import_keeps_what_was_left_of_a_hit_limit(): void {
		$items = Wpfair\Redirect\Import\Importer::file_items(
			array(
				array(
					'source'   => '/half',
					'target'   => '/x',
					'max_hits' => '10',
					'hits'     => '4',
				),
				array(
					'source'   => '/used',
					'target'   => '/x',
					'max_hits' => '3',
					'hits'     => '3',
					'fallback' => '/after',
				),
				array(
					'source'   => '/fresh',
					'target'   => '/x',
					'max_hits' => '7',
				),
			)
		);
		$this->assertSame( 6, $items[0]['max_hits'] );
		$this->assertSame( 0, $items[1]['max_hits'] );
		$this->assertNotEmpty( $items[1]['ends_at'], 'A used-up limit ends at once and keeps its fallback.' );
		$this->assertSame( '/after', $items[1]['fallback'] );
		$this->assertSame( 7, $items[2]['max_hits'] );
	}

	public function test_front_end_ignores_post_requests(): void {
		$this->add( array( 'source' => '/form' ) );
		$this->go_to( '/form' );
		$_SERVER['REQUEST_URI']    = '/form';
		$_SERVER['REQUEST_METHOD'] = 'POST';
		Redirector::handle();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->assertSame( array(), $this->sent );
	}

	public function test_short_links_live_below_the_prefix(): void {
		$id  = $this->add(
			array(
				'source' => 'partner',
				'kind'   => 'short',
				'target' => 'https://example.com/?ref=1',
			)
		);
		$row = Redirect_Store::get( $id );
		$this->assertSame( '/go/partner', $row['source'] );
		$this->assertSame( 307, $row['status_code'] );
		$this->assertTrue( $row['nofollow'] );
		$this->assertSame( 'https://example.com/?ref=1', $this->target( '/go/partner' ) );

		update_option( 'wpfair_redirect_settings', array_merge( wpfair_redirect_get_settings(), array( 'short_prefix' => 'out' ) ) );
		$this->assertSame( '/out/partner', Redirect_Store::get( $id )['source'] );
		$this->assertNotNull( $this->target( '/out/partner' ) );
	}

	public function test_short_link_prefix_that_hides_a_page_is_refused(): void {
		self::factory()->post->create(
			array(
				'post_type'  => 'page',
				'post_name'  => 'links',
				'post_title' => 'Links',
			)
		);
		update_option( 'wpfair_redirect_settings', array( 'short_prefix' => 'links' ) );
		$this->assertSame( 'go', wpfair_redirect_get_settings()['short_prefix'] );
	}

	public function test_conditions_are_sanitized(): void {
		$clean = Conditions::sanitize(
			array(
				array(
					'type'  => 'unknown',
					'value' => 'x',
				),
				array(
					'type'     => 'device',
					'operator' => 'bogus',
					'value'    => 'tablet',
				),
			)
		);
		$this->assertSame( array(), $clean, 'Unknown types and values outside the list are left out, never replaced.' );
		$this->assertSame(
			array(
				array(
					'type'     => 'device',
					'operator' => 'is',
					'value'    => 'desktop',
				),
			),
			Conditions::sanitize(
				array(
					array(
						'type'     => 'device',
						'operator' => 'bogus',
						'value'    => 'desktop',
					),
				)
			)
		);
		// A role that does not exist would have become "administrator"; the redirect is refused instead.
		$result = Redirect_Store::insert(
			array(
				'source'     => '/members',
				'target'     => '/join',
				'conditions' => array(
					array(
						'type'  => 'role',
						'value' => 'customer',
					),
				),
			)
		);
		$this->assertWPError( $result );
		$this->assertSame( 'wpfair_redirect_conditions', $result->get_error_code() );
	}

	public function test_delete_by_origin_removes_exactly_those_rows(): void {
		$this->add(
			array(
				'source' => '/manual',
				'origin' => 'manual',
			)
		);
		$this->add(
			array(
				'source' => '/imported-1',
				'origin' => 'import:redirection',
			)
		);
		$this->add(
			array(
				'source' => '/imported-2',
				'origin' => 'import:redirection',
			)
		);
		$this->assertSame( 2, Redirect_Store::delete_origin( 'import:redirection' ) );
		$this->assertSame( 1, Redirect_Store::count() );
	}

	public function test_a_site_in_a_subfolder_compares_paths_below_it(): void {
		update_option( 'home', 'http://example.org/blog' );
		$this->add( array( 'source' => 'http://example.org/blog/old' ) );
		$this->add(
			array(
				'source' => 'http://example.org/blog/blog/older',
				'target' => 'http://example.org/blog/newer',
			)
		);
		$sources = array_column( Redirect_Store::query(), 'target', 'source' );
		$this->assertSame( '/new', $sources['/old'] );
		$this->assertSame( '/newer', $sources['/blog/older'], 'A path below /blog that starts with blog keeps it.' );
		$this->assertSame( 'http://example.org/blog/new', $this->target( Path::from_request( '/blog/old' ) ) );
		$this->assertSame( 'http://example.org/blog/newer', $this->target( Path::from_request( '/blog/blog/older' ) ) );
		update_option( 'home', 'http://example.org' );
	}

	public function test_wildcard_sources_with_regex_characters_are_literal(): void {
		$this->add(
			array(
				'source'     => '/a+b.(c)/*',
				'target'     => '/x/*',
				'match_type' => 'wildcard',
			)
		);
		$this->assertSame( home_url( '/x/rest' ), $this->target( '/a+b.(c)/rest' ) );
		$this->assertNull( $this->target( '/aab.(c)/rest' ) );
	}

	public function test_the_front_page_can_redirect(): void {
		$this->add(
			array(
				'source' => '/',
				'target' => 'https://example.com/',
			)
		);
		$this->assertSame( 'https://example.com/', $this->target( '/' ) );
		$this->assertNull( $this->target( '/other' ) );
	}

	public function test_a_target_with_a_fragment_keeps_it_after_the_query(): void {
		$this->add(
			array(
				'source' => '/anchor',
				'target' => '/page#part',
			)
		);
		$this->assertSame( home_url( '/page?x=1#part' ), $this->target( '/anchor?x=1' ) );
	}

	public function test_a_410_that_becomes_a_redirect_needs_a_target(): void {
		$id     = $this->add(
			array(
				'source'      => '/was-gone',
				'status_code' => 410,
			)
		);
		$result = Redirect_Store::update( $id, array( 'status_code' => 301 ) );
		$this->assertWPError( $result );
		$this->assertSame( 'wpfair_redirect_target_missing', $result->get_error_code() );
		$this->assertTrue(
			Redirect_Store::update(
				$id,
				array(
					'status_code' => 301,
					'target'      => '/back',
				)
			)
		);
		$this->assertSame( home_url( '/back' ), $this->target( '/was-gone' ) );
	}

	public function test_short_link_names_turn_spaces_into_hyphens_and_refuse_query_characters(): void {
		$id = $this->add(
			array(
				'source' => 'my link',
				'kind'   => 'short',
				'target' => 'https://example.com/',
			)
		);
		$this->assertSame( '/go/my-link', Redirect_Store::get( $id )['source'] );
		$bad = Redirect_Store::insert(
			array(
				'source' => '/go/a?b',
				'kind'   => 'short',
				'target' => 'https://example.com/',
			)
		);
		$this->assertSame( 'wpfair_redirect_short_name', $bad->get_error_code() );
	}

	public function test_captures_never_turn_a_local_target_into_another_host(): void {
		$this->add(
			array(
				'source'     => '/old*',
				'target'     => '/*',
				'match_type' => 'wildcard',
			)
		);
		$this->assertSame( home_url( '/evil.example' ), $this->target( '/old/evil.example' ) );
		$this->assertSame( home_url( '/evil.example' ), $this->target( '/old/\\evil.example' ) );
		$this->add(
			array(
				'source'     => '^/go/(.*)$',
				'target'     => 'https://example.com$1',
				'match_type' => 'regex',
			)
		);
		$this->assertNull( $this->target( '/go/@evil.example' ), 'The host would change.' );
		$this->add(
			array(
				'source'     => '^/shop/(.*)$',
				'target'     => 'https://example.com/$1',
				'match_type' => 'regex',
			)
		);
		$this->assertSame( 'https://example.com/page', $this->target( '/shop/page' ) );
	}

	public function test_conditions_are_never_dropped_silently(): void {
		$six = array_fill(
			0,
			6,
			array(
				'type'  => 'device',
				'value' => 'mobile',
			)
		);
		$this->assertSame(
			'wpfair_redirect_conditions',
			Redirect_Store::insert(
				array(
					'source'     => '/six',
					'target'     => '/x',
					'conditions' => $six,
				)
			)->get_error_code()
		);
		$this->assertSame(
			'wpfair_redirect_conditions',
			Redirect_Store::insert(
				array(
					'source'     => '/unknown',
					'target'     => '/x',
					'conditions' => array(
						array(
							'type'  => 'ip',
							'value' => '1.2.3.4',
						),
					),
				)
			)->get_error_code()
		);
	}

	public function test_a_410_stays_final_although_wordpress_knows_an_old_slug(): void {
		$this->set_permalink_structure( '/%postname%/' );
		// Without automatic redirects WordPress's own old-slug redirect is what competes with the 410.
		update_option( 'wpfair_redirect_settings', array( 'auto_posts' => false ) );
		$post = self::factory()->post->create( array( 'post_name' => 'first' ) );
		wp_update_post(
			array(
				'ID'        => $post,
				'post_name' => 'second',
			)
		);
		$this->add(
			array(
				'source'      => '/first/',
				'status_code' => 410,
			)
		);
		$this->go_to( '/first/' );
		$_SERVER['REQUEST_URI']    = '/first/';
		$_SERVER['REQUEST_METHOD'] = 'GET';
		Redirector::handle();
		$this->assertFalse( has_action( 'template_redirect', 'wp_old_slug_redirect' ) );
		$this->assertFalse( wp_redirect( home_url( '/second/' ) ), 'Later redirects are blocked.' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- checks that wp_redirect() is blocked.
		remove_filter( 'wp_redirect', '__return_false', PHP_INT_MAX );
		add_action( 'template_redirect', 'wp_old_slug_redirect' );
		add_action( 'template_redirect', 'redirect_canonical' );
	}

	public function test_conditions_in_a_wrong_format_are_refused(): void {
		$this->assertSame(
			'wpfair_redirect_conditions',
			Redirect_Store::insert(
				array(
					'source'     => '/broken',
					'target'     => '/x',
					'conditions' => 'not a list',
				)
			)->get_error_code()
		);
		$items = Wpfair\Redirect\Import\Importer::file_items(
			array(
				array(
					'source'     => '/broken-json',
					'target'     => '/x',
					'conditions' => '[{"type":"device",',
				),
			)
		);
		$this->assertSame( 'wpfair_redirect_conditions', Redirect_Store::insert( $items[0] )->get_error_code() );
	}

	public function test_country_and_time_values_are_stored_clean_and_invalid_ones_refused(): void {
		$clean = Conditions::sanitize(
			array(
				array(
					'type'  => 'country',
					'value' => ' de ,at,DE',
				),
				array(
					'type'  => 'time',
					'value' => '08:30 - 12:00',
				),
			)
		);
		$this->assertSame( array( 'DE,AT', '08:30-12:00' ), array_column( $clean, 'value' ) );
		foreach ( array( array( 'country', 'Germany' ), array( 'time', '9-17' ), array( 'time', '10:00-10:00' ), array( 'time', '24:00-01:00' ) ) as $case ) {
			$result = Redirect_Store::insert(
				array(
					'source'     => '/invalid-' . $case[0],
					'target'     => '/x',
					'conditions' => array(
						array(
							'type'  => $case[0],
							'value' => $case[1],
						),
					),
				)
			);
			$this->assertSame( 'wpfair_redirect_conditions', $result->get_error_code(), implode( ' ', $case ) );
		}
	}

	public function test_the_country_comes_only_from_the_source_chosen_in_the_settings(): void {
		$_SERVER['HTTP_CF_IPCOUNTRY']  = 'DE';
		$_SERVER['GEOIP_COUNTRY_CODE'] = 'AT';
		// No source chosen: a header a visitor can send is not trusted.
		$this->assertSame( '', Conditions::country() );
		$this->assertNotEmpty( Conditions::types()['country']['warning'] );
		$this->assertSame( array( 'cloudflare', 'geoip' ), Conditions::types()['country']['detected'] );

		update_option( 'wpfair_redirect_settings', array( 'country_source' => 'geoip' ) );
		// A spoofed CF-IPCountry does not override the server's GeoIP value.
		$this->assertSame( 'AT', Conditions::country() );
		$this->assertArrayNotHasKey( 'warning', Conditions::types()['country'] );

		update_option( 'wpfair_redirect_settings', array( 'country_source' => 'cloudflare' ) );
		$this->assertSame( 'DE', Conditions::country() );
		$_SERVER['HTTP_CF_IPCOUNTRY'] = 'XX';
		$this->assertSame( '', Conditions::country() );

		$_SERVER['HTTP_X_SITE_COUNTRY'] = 'ch';
		$header                         = static fn() => 'HTTP_X_SITE_COUNTRY';
		add_filter( 'wpfair_redirect_country_header', $header );
		$this->assertSame( 'CH', Conditions::country() );
		remove_filter( 'wpfair_redirect_country_header', $header );

		update_option( 'wpfair_redirect_settings', array( 'country_source' => 'somewhere' ) );
		$this->assertSame( 'none', wpfair_redirect_get_settings()['country_source'] );
		unset( $_SERVER['HTTP_CF_IPCOUNTRY'], $_SERVER['GEOIP_COUNTRY_CODE'], $_SERVER['HTTP_X_SITE_COUNTRY'] );
	}

	public function test_a_410_on_an_admin_shortcut_keeps_its_page(): void {
		$this->add(
			array(
				'source'      => '/dashboard',
				'status_code' => 410,
			)
		);
		$this->go_to( '/dashboard' );
		$_SERVER['REQUEST_URI']    = '/dashboard';
		$_SERVER['REQUEST_METHOD'] = 'GET';
		Redirector::handle();
		$this->assertFalse( has_action( 'template_redirect', 'wp_redirect_admin_locations' ) );
		remove_filter( 'wp_redirect', '__return_false', PHP_INT_MAX );
		add_action( 'template_redirect', 'wp_old_slug_redirect' );
		add_action( 'template_redirect', 'redirect_canonical' );
		add_action( 'template_redirect', 'wp_redirect_admin_locations', 1000 );
	}

	public function test_passed_query_keys_cannot_add_arguments_to_the_target(): void {
		$this->add(
			array(
				'source'     => '/partner',
				'target'     => 'https://partner.example/?ref=site',
				'query_mode' => 'pass',
			)
		);
		$url = $this->target( '/partner?x%26ref=evil' );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
		$this->assertSame( 'site', $args['ref'] );
		$this->assertSame( 'evil', $args['x&ref'] );
	}

	public function test_control_characters_are_refused(): void {
		$this->assertSame(
			'wpfair_redirect_control',
			Redirect_Store::insert(
				array(
					'source' => '/a%0Aphp_value auto_prepend_file x',
					'target' => '/x',
				)
			)->get_error_code()
		);
	}

	public function test_a_batch_status_code_leaves_410_rows_alone(): void {
		$gone = $this->add(
			array(
				'source'      => '/gone-batch',
				'status_code' => 410,
			)
		);
		$live = $this->add( array( 'source' => '/live-batch' ) );
		Redirect_Store::set( array( $gone, $live ), 'status_code', 302 );
		$this->assertSame( 410, Redirect_Store::get( $gone )['status_code'] );
		$this->assertSame( 302, Redirect_Store::get( $live )['status_code'] );
	}

	public function test_stored_sources_are_never_decoded_twice(): void {
		$id = $this->add( array( 'source' => '/literal%2520space' ) );
		$this->assertSame( '/literal%20space', Redirect_Store::get( $id )['source'] );
		$this->assertNotNull( $this->target( '/literal%2520space' ) );
		$this->assertNull( $this->target( '/literal%20space' ), 'That is a different path: /literal space.' );
		// Saving again (the drawer sends the whole row) does not decode the source a second time.
		Redirect_Store::update( $id, Redirect_Store::get( $id ) );
		$this->assertSame( '/literal%20space', Redirect_Store::get( $id )['source'] );
	}

	public function test_an_encoded_line_break_never_reaches_a_server_export(): void {
		$this->add(
			array(
				'source'      => '/a%250Ab',
				'status_code' => 410,
			)
		);
		$export = Wpfair\Redirect\Import\Exporter::export( 'htaccess' )['content'];
		$this->assertStringContainsString( 'a%0Ab', $export );
		$this->assertDoesNotMatchRegularExpression( "/a\nb/", $export );
	}

	public function test_a_404_that_wordpress_redirects_later_is_not_logged(): void {
		$this->go_to( '/admin-shortcut-404' );
		$this->assertTrue( is_404() );
		$_SERVER['REQUEST_URI']    = '/admin-shortcut-404';
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$logged                    = array();
		$log                       = static function ( $uri ) use ( &$logged ) {
			$logged[] = $uri;
		};
		add_action( 'wpfair_redirect_404', $log );
		// wpfair Redirect runs at priority 1 and only notes the 404; WordPress (priority 10 and later) redirects
		// and exits, so the late check never runs. Here the exit is an exception.
		$redirect = static function () {
			throw new \RuntimeException( 'exit after wp_redirect()' );
		};
		add_action( 'template_redirect', $redirect, 10 );
		try {
			do_action( 'template_redirect' );
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}
		$this->assertSame( array(), $logged );
		remove_action( 'template_redirect', $redirect, 10 );
		// A real request ends with the exit; the test removes the late check that never ran.
		remove_all_actions( 'template_redirect', PHP_INT_MAX );

		// Without a redirect the 404 is logged once, at the end of template_redirect.
		$this->go_to( '/really-missing' );
		$_SERVER['REQUEST_URI'] = '/really-missing';
		do_action( 'template_redirect' );
		remove_action( 'wpfair_redirect_404', $log );
		$this->assertSame( array( '/really-missing' ), $logged );
	}

	public function test_a_regex_that_becomes_exact_gets_a_clean_path(): void {
		$id                = $this->add(
			array(
				'source'     => 'old',
				'match_type' => 'regex',
			)
		);
		$row               = Redirect_Store::get( $id );
		$row['match_type'] = 'exact';
		Redirect_Store::update( $id, $row );
		$this->assertSame( '/old', Redirect_Store::get( $id )['source'] );
		$this->assertNotNull( $this->target( '/old' ) );
	}

	public function test_the_prefix_never_cuts_a_character_and_unicode_case_still_matches(): void {
		$this->add(
			array(
				'source'      => '^/aä?b$',
				'match_type'  => 'regex',
				'ignore_case' => false,
				'target'      => '/umlaut',
			)
		);
		$this->add(
			array(
				'source'     => '/shop/*',
				'match_type' => 'wildcard',
				'target'     => '/store/*',
			)
		);
		$this->assertSame( '/a', Redirect_Store::cache()['patterns'][0][2], 'The literal stops before ä.' );
		$this->assertSame( home_url( '/umlaut' ), $this->target( '/ab' ) );
		$this->assertSame( home_url( '/umlaut' ), $this->target( '/aäb' ) );
		// PCRE folds ſ (long s) to s with the u and i flags; the ASCII index must not hide that.
		$this->assertSame( home_url( '/store/x' ), $this->target( '/ſhop/x' ) );
	}

	public function test_a_new_prefix_moves_short_links_and_the_redirect_of_the_dialog_keeps_old_links(): void {
		$this->add(
			array(
				'kind'   => 'short',
				'source' => 'partner',
				'target' => 'https://example.com/',
			)
		);
		// A site whose new redirects ignore no query by default: the Settings tab sends query_mode pass.
		update_option(
			'wpfair_redirect_settings',
			array(
				'short_prefix' => 'link',
				'query_mode'   => 'exact',
			)
		);
		$this->assertSame( 'https://example.com/', $this->target( '/link/partner' ) );
		$this->assertNull( $this->target( '/go/partner' ), 'Without the redirect the old link is gone.' );

		// What the Settings tab creates when "Redirect links with /go/ to /link/" is on (#106).
		$this->add(
			array(
				'source'      => '/go/*',
				'match_type'  => 'wildcard',
				'target'      => '/link/*',
				'status_code' => 301,
				'query_mode'  => 'pass',
			)
		);
		$this->assertSame( home_url( '/link/partner' ), $this->target( '/go/partner' ) );
		$this->assertSame( home_url( '/link/partner?ref=qr' ), $this->target( '/go/partner?ref=qr' ) );
	}

	public function test_the_request_uri_loses_control_characters_but_keeps_encoded_octets(): void {
		$this->assertSame( '/caf%C3%A9/?a=%0A', Path::sanitize_uri( "/caf%C3%A9/\r\n?a=%0A\x00" ) );
		$this->assertSame( '', Path::sanitize_uri( "\n" ) );
	}

	public function test_a_referrer_condition_matches_the_referrer_as_sent(): void {
		$_SERVER['HTTP_REFERER'] = "https://example.org/shop?filter[category]=books\n";
		$context                 = Conditions::context();
		unset( $_SERVER['HTTP_REFERER'] );
		$this->assertSame( 'https://example.org/shop?filter[category]=books', $context['referrer'] );
		$condition = Conditions::sanitize(
			array(
				array(
					'type'     => 'referrer',
					'operator' => 'contains',
					'value'    => 'filter[category]=books',
				),
			)
		);
		$this->assertTrue( Conditions::pass( $condition, $context ) );
	}
}
