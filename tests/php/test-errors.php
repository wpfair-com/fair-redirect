<?php
/**
 * 404 log, suggestions, URL tester and health check.
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Error_Log;
use Wpfair\Redirect\Error_Store;
use Wpfair\Redirect\Health;
use Wpfair\Redirect\Redirect_Store;

/**
 * Tests for src/class-error-log.php, src/class-error-store.php and src/class-health.php.
 */
class Test_Errors extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Redirect_Store::rebuild();
		$this->set_permalink_structure( '/%postname%/' );
	}

	/**
	 * Request context of a browser.
	 *
	 * @param array<string,mixed> $overrides Values to change.
	 * @return array<string,mixed>
	 */
	private function context( array $overrides = array() ): array {
		return array_merge(
			Health::visitor(),
			array(
				'agent'    => 'Mozilla/5.0 (Macintosh)',
				'referrer' => 'https://example.org/page',
			),
			$overrides
		);
	}

	public function test_one_row_per_url_with_a_counter(): void {
		Error_Log::log( '/missing', $this->context() );
		Error_Log::log( '/missing', $this->context() );
		Error_Log::log( '/other', $this->context() );
		$rows = Error_Store::query(
			array(
				'orderby' => 'url',
				'order'   => 'asc',
			)
		);
		$this->assertCount( 2, $rows );
		$this->assertSame( 2, $rows[0]['hits'] );
		$this->assertSame( 'https://example.org/page', $rows[0]['referrer'] );
		$this->assertSame( '', $rows[0]['agent'], 'The agent is kept only when the settings allow it.' );
	}

	public function test_bots_probes_and_ignored_paths_are_not_logged(): void {
		update_option( 'wpfair_redirect_settings', array( 'log_ignore' => "/private\n*.map" ) );
		Error_Log::log( '/a', $this->context( array( 'agent' => 'Googlebot/2.1' ) ) );
		Error_Log::log( '/.env', $this->context() );
		Error_Log::log( '/wp-config.php.bak', $this->context() );
		Error_Log::log( '/private/file', $this->context() );
		Error_Log::log( '/assets/app.js.map', $this->context() );
		$this->assertSame( 0, Error_Store::count() );
	}

	public function test_paths_to_leave_out_are_prefixes_without_case(): void {
		$settings = array( 'log_ignore' => "a.b(c)\n/Private\n/img/*/thumb" ) + wpfair_redirect_settings_defaults();
		$this->assertTrue( Error_Log::ignored( '/a.b(c)/d', 'Mozilla/5.0', $settings ) );
		$this->assertFalse( Error_Log::ignored( '/axb(c)/d', 'Mozilla/5.0', $settings ), 'A plain line is no regex.' );
		$this->assertTrue( Error_Log::ignored( '/PRIVATE/file', 'Mozilla/5.0', $settings ) );
		$this->assertFalse( Error_Log::ignored( '/priv', 'Mozilla/5.0', $settings ) );
		$this->assertTrue( Error_Log::ignored( '/IMG/2026/thumb.png', 'Mozilla/5.0', $settings ) );
		$this->assertFalse( Error_Log::ignored( '/img/thumb', 'Mozilla/5.0', $settings ) );
	}

	public function test_logging_can_be_turned_off(): void {
		update_option( 'wpfair_redirect_settings', array( 'log_404' => false ) );
		Error_Log::log( '/missing', $this->context() );
		$this->assertSame( 0, Error_Store::count() );
	}

	public function test_retention_and_row_limit(): void {
		global $wpdb;
		for ( $i = 1; $i <= 5; $i++ ) {
			Error_Store::record( "/page-$i" );
		}
		// Make /page-1 old and /page-2 older than the others.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test data.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET last_seen = %s WHERE url = %s', Error_Store::table(), gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS ), '/page-1' ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET last_seen = %s WHERE url = %s', Error_Store::table(), gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ), '/page-2' ) );
		// phpcs:enable
		Error_Store::cleanup( 30, 3 );
		$this->assertSame(
			array( '/page-3', '/page-4', '/page-5' ),
			array_column(
				Error_Store::query(
					array(
						'orderby' => 'url',
						'order'   => 'asc',
					)
				),
				'url'
			)
		);
	}

	public function test_a_new_redirect_marks_the_entries_it_covers_as_fixed(): void {
		Error_Store::record( '/old-post' );
		Error_Store::record( '/blog/one' );
		Error_Store::record( '/unrelated' );
		$exact    = Redirect_Store::insert(
			array(
				'source' => '/old-post',
				'target' => '/new',
			)
		);
		$wildcard = Redirect_Store::insert(
			array(
				'source'     => '/blog/*',
				'target'     => '/news/*',
				'match_type' => 'wildcard',
			)
		);
		$rows     = array_column( Error_Store::query(), null, 'url' );
		$this->assertSame( 'fixed', $rows['/old-post']['status'] );
		$this->assertSame( $exact, $rows['/old-post']['redirect_id'] );
		$this->assertSame( $wildcard, $rows['/blog/one']['redirect_id'] );
		$this->assertSame( 'open', $rows['/unrelated']['status'] );
	}

	public function test_a_fixed_url_that_fails_again_is_open_again(): void {
		Error_Store::record( '/again' );
		$id = Error_Store::query()[0]['id'];
		Error_Store::set_status( array( $id ), 'fixed', 1 );
		Error_Store::record( '/again' );
		$this->assertSame( 'open', Error_Store::get( $id )['status'] );
	}

	public function test_suggestions_rank_the_closest_slug_first(): void {
		$exact   = self::factory()->post->create( array( 'post_name' => 'summer-recipes' ) );
		$partial = self::factory()->post->create( array( 'post_name' => 'winter-recipes-for-two' ) );
		self::factory()->post->create( array( 'post_name' => 'unrelated-post' ) );
		$suggestions = Error_Log::suggest( '/blog/2019/summer-recipes.html' );
		$this->assertSame( array( $exact, $partial ), array_column( $suggestions, 'id' ) );
		$this->assertSame( 100, $suggestions[0]['score'] );
	}

	public function test_one_shared_word_is_no_suggestion(): void {
		self::factory()->post->create( array( 'post_name' => 'casual-apfelkuchen' ) );
		$this->assertSame( array(), Error_Log::suggest( '/casual-zimtschnecken/' ) );
	}

	public function test_a_word_most_candidates_share_does_not_count(): void {
		$close = self::factory()->post->create( array( 'post_name' => 'summer-party' ) );
		$near  = self::factory()->post->create( array( 'post_name' => 'news-summer' ) );
		self::factory()->post->create( array( 'post_name' => 'news-winter' ) );
		self::factory()->post->create( array( 'post_name' => 'news-autumn' ) );
		self::factory()->post->create( array( 'post_name' => 'news-spring' ) );
		$this->assertSame( array( $close, $near ), array_column( Error_Log::suggest( '/news-summer-party' ), 'id' ) );
	}

	public function test_a_word_of_few_candidates_still_counts(): void {
		$right = self::factory()->post->create( array( 'post_name' => 'cold-brew-at-home' ) );
		self::factory()->post->create( array( 'post_name' => 'how-to-brew-pour-over-coffee' ) );
		self::factory()->post->create( array( 'post_name' => 'brewing-guides' ) );
		$this->assertSame( array( $right ), array_column( Error_Log::suggest( '/cold-brew-recipe' ), 'id' ) );
	}

	public function test_a_typo_stays_a_suggestion_next_to_a_common_word(): void {
		$right = self::factory()->post->create( array( 'post_name' => 'espresso-guide' ) );
		foreach ( array( 'beans', 'machine', 'grinder', 'cups', 'history' ) as $word ) {
			self::factory()->post->create( array( 'post_name' => 'espresso-' . $word ) );
		}
		$this->assertSame( $right, Error_Log::suggest( '/espresso-gide' )[0]['id'] ?? 0 );
	}

	public function test_short_filler_words_do_not_count(): void {
		$right = self::factory()->post->create( array( 'post_name' => 'cold-brew-at-home' ) );
		self::factory()->post->create( array( 'post_name' => 'how-to-make-espresso' ) );
		$this->assertSame( $right, Error_Log::suggest( '/how-to-make-cold-brew' )[0]['id'] ?? 0 );
	}

	public function test_suggestions_need_one_query(): void {
		self::factory()->post->create_many( 3, array( 'post_name' => 'sample-page' ) );
		$queries = 0;
		$count   = static function ( $sql ) use ( &$queries ) {
			$queries += str_contains( $sql, 'post_name LIKE' ) ? 1 : 0;
			return $sql;
		};
		add_filter( 'query', $count );
		Error_Log::suggest( '/sample-page-old' );
		remove_filter( 'query', $count );
		$this->assertSame( 1, $queries );
	}

	public function test_trace_follows_a_chain_to_the_final_url(): void {
		Redirect_Store::insert(
			array(
				'source' => '/a',
				'target' => '/b',
			)
		);
		Redirect_Store::insert(
			array(
				'source' => '/b',
				'target' => '/c',
			)
		);
		$trace = Health::trace( '/a' );
		$this->assertSame( 'ok', $trace['result'] );
		$this->assertCount( 2, $trace['steps'] );
		$this->assertSame( home_url( '/c' ), $trace['final'] );
	}

	public function test_loops_are_found_including_regex(): void {
		Redirect_Store::insert(
			array(
				'source' => '/x',
				'target' => '/y',
			)
		);
		Redirect_Store::insert(
			array(
				'source' => '/y',
				'target' => '/x',
			)
		);
		Redirect_Store::insert(
			array(
				'source'     => '^/shop/.*$',
				'target'     => '/shop/all',
				'match_type' => 'regex',
			)
		);
		$this->assertSame( 'loop', Health::trace( '/x' )['result'] );
		$types = array_column( Health::problems(), 'type', 'source' );
		$this->assertSame( 'loop', $types['/x'] );
		$this->assertSame( 'loop', $types['^/shop/.*$'] );
	}

	public function test_chain_fix_updates_the_first_redirect_and_keeps_the_others(): void {
		$first  = Redirect_Store::insert(
			array(
				'source' => '/one',
				'target' => '/two',
			)
		);
		$second = Redirect_Store::insert(
			array(
				'source' => '/two',
				'target' => '/three',
			)
		);
		$chain  = array_values( array_filter( Health::problems(), static fn( $p ) => 'chain' === $p['type'] ) );
		$this->assertSame( $first, $chain[0]['id'] );
		$this->assertTrue( Health::shorten( $first ) );
		$this->assertSame( '/three', Redirect_Store::get( $first )['target'] );
		$this->assertSame( '/three', Redirect_Store::get( $second )['target'] );
	}

	public function test_deleted_targets_expired_schedules_and_hidden_pages(): void {
		$post = self::factory()->post->create( array( 'post_name' => 'target-post' ) );
		$live = self::factory()->post->create( array( 'post_name' => 'live-page' ) );
		Redirect_Store::insert(
			array(
				'source'      => '/to-post',
				'target_type' => 'post',
				'target_id'   => $post,
			)
		);
		Redirect_Store::insert(
			array(
				'source'  => '/expired',
				'target'  => '/x',
				'ends_at' => gmdate( 'c', time() - DAY_IN_SECONDS ),
			)
		);
		Redirect_Store::insert(
			array(
				'source' => '/live-page',
				'target' => '/x',
			)
		);
		$used_up = Redirect_Store::insert(
			array(
				'source'   => '/used-up',
				'target'   => '/x',
				'max_hits' => 2,
			)
		);
		Redirect_Store::insert(
			array(
				'source'   => '/ended-with-fallback',
				'target'   => '/x',
				'ends_at'  => gmdate( 'c', time() - DAY_IN_SECONDS ),
				'fallback' => '/offer-ended',
			)
		);
		global $wpdb;
		$wpdb->update( Redirect_Store::table(), array( 'hits' => 2 ), array( 'id' => $used_up ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test setup.
		wp_delete_post( $post, true );
		$problems = Health::problems();
		$types    = array_column( $problems, 'type', 'source' );
		$this->assertSame( 'expired', $types['/used-up'] );
		$this->assertStringContainsString( 'hit limit', array_column( $problems, 'message', 'source' )['/used-up'] ?? wp_json_encode( $problems ) );
		$this->assertArrayNotHasKey( '/ended-with-fallback', $types, 'A fallback URL keeps it running.' );
		// A chain through the fallback of an ended redirect is not offered for shortening: shortening changes
		// the target, which no visitor reaches any more.
		Redirect_Store::insert(
			array(
				'source'   => '/hop-old',
				'target'   => '/old-target',
				'ends_at'  => gmdate( 'c', time() - DAY_IN_SECONDS ),
				'fallback' => '/hop-middle',
			)
		);
		Redirect_Store::insert(
			array(
				'source' => '/hop-middle',
				'target' => '/hop-end',
			)
		);
		$this->assertArrayNotHasKey( '/hop-old', array_column( Health::problems(), 'type', 'source' ) );
		$this->assertSame( 'wpfair_redirect_no_chain', Health::shorten( (int) Redirect_Store::query( array( 'search' => '/hop-old' ) )[0]['id'] )->get_error_code() );
		// Two ended redirects whose fallbacks point at each other still loop, and the check says so.
		foreach ( array( array( '/ping', '/pong' ), array( '/pong', '/ping' ) ) as $pair ) {
			Redirect_Store::insert(
				array(
					'source'   => $pair[0],
					'target'   => '/x',
					'ends_at'  => gmdate( 'c', time() - DAY_IN_SECONDS ),
					'fallback' => $pair[1],
				)
			);
		}
		$this->assertSame( 'loop', array_column( Health::problems(), 'type', 'source' )['/ping'] ?? null );
		$this->assertSame( 'target_missing', $types['/to-post'] );
		$this->assertSame( 'expired', $types['/expired'] );
		$this->assertSame( 'hides_page', $types['/live-page'] );
		$this->assertNotEmpty( $live );
	}

	public function test_query_strings_are_masked_and_the_referrer_has_no_query(): void {
		Error_Log::log(
			'/old?email=a%40b.c&token=x&page=2',
			$this->context( array( 'referrer' => 'https://mail.example/inbox?id=secret#x' ) )
		);
		$row = Error_Store::query()[0];
		$this->assertSame( '/old?email=***&token=***&page=2', $row['url'] );
		$this->assertSame( 'https://mail.example/inbox', $row['referrer'] );
	}

	public function test_a_full_log_only_counts_known_urls(): void {
		update_option( 'wpfair_redirect_settings', array( 'log_max' => 100 ) );
		Error_Store::record( '/known' );
		// A scan of new URLs: the limit holds at once, not after a cache expires.
		for ( $i = 0; $i < 150; $i++ ) {
			Error_Store::record( "/scan-$i" );
		}
		$this->assertSame( 110, Error_Store::count(), '100 plus 10 % room until the daily cleanup.' );
		Error_Store::record( '/known' );
		$rows = array_column( Error_Store::query( array( 'per_page' => 0 ) ), 'hits', 'url' );
		$this->assertSame( 2, $rows['/known'], 'Known URLs still count up.' );
	}

	public function test_a_full_log_turns_new_urls_away_without_counting_its_rows(): void {
		update_option( 'wpfair_redirect_settings', array( 'log_max' => 100 ) );
		for ( $i = 0; $i < 110; $i++ ) {
			Error_Store::record( "/scan-$i" );
		}
		$counts = 0;
		add_filter(
			'query',
			static function ( $sql ) use ( &$counts ) {
				$counts += substr_count( $sql, 'SELECT COUNT(*)' );
				return $sql;
			}
		);
		for ( $i = 110; $i < 140; $i++ ) {
			Error_Store::record( "/scan-$i" );
		}
		$this->assertSame( 1, $counts, 'The first new URL finds the log full; the next ones are turned away for a minute (#195).' );
		$this->assertSame( 110, Error_Store::count() );
		// A refused insert is no full log (#195, Codex): a valid URL after an invalid one is still logged.
		Error_Store::clear();
		Error_Store::record( "/bad-\xFF" );
		Error_Store::record( '/good' );
		$this->assertSame( array( '/good' ), array_column( Error_Store::query(), 'url' ) );
		// Emptying the log takes new URLs again at once.
		Error_Store::clear();
		Error_Store::record( '/after-clear' );
		$this->assertSame( 1, Error_Store::count() );
	}

	public function test_redirecting_an_encoded_404_url_matches_it(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the REST test pattern of WordPress core.
		do_action( 'rest_api_init', $wp_rest_server );
		wpfair_redirect_grant_capability();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Error_Log::log( '/literal%2520space?x=%2F', $this->context() );
		$entry = Error_Store::query()[0];
		$this->assertSame( '/literal%20space?x=%2F', $entry['url'] );
		$request = new WP_REST_Request( 'POST', '/wpfair-redirect/v1/404s/batch' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'action' => 'redirect',
					'ids'    => array( $entry['id'] ),
					'target' => '/new',
					// The target is made up; this test is about the encoded source (#181 checks targets).
					'anyway' => true,
				)
			)
		);
		$this->assertSame( 1, rest_do_request( $request )->get_data()['changed'] );
		$this->assertNotNull( Wpfair\Redirect\Matcher::find( '/literal%2520space?x=%2F', $this->context() ), 'The same request finds the new redirect.' );
	}

	public function test_redirecting_hundreds_of_404s_rebuilds_the_cache_once(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the REST test pattern of WordPress core.
		do_action( 'rest_api_init', $wp_rest_server );
		wpfair_redirect_grant_capability();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		for ( $i = 0; $i < 300; $i++ ) {
			Error_Store::record( "/gone-$i" );
		}
		$ids = array_column( Error_Store::query( array( 'per_page' => 500 ) ), 'id' );
		// Not selected, but covered by the redirect of /gone-1 (case and trailing slash are ignored).
		Error_Store::record( '/GONE-1/' );
		Error_Store::record( '/unrelated' );
		$rebuilds = 0;
		add_action(
			'wpfair_redirect_redirects_changed',
			static function () use ( &$rebuilds ) {
				++$rebuilds;
			}
		);
		$request = new WP_REST_Request( 'POST', '/wpfair-redirect/v1/404s/batch' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'action' => 'redirect',
					'ids'    => $ids,
					'target' => '/new',
					'anyway' => true,
				)
			)
		);
		$data = rest_do_request( $request )->get_data();
		$this->assertSame( 300, $data['changed'] );
		$this->assertSame( 1, $rebuilds, 'One cache rebuild for the whole batch (#194).' );
		$this->assertEqualsCanonicalizing( array_map( 'intval', $ids ), $data['fixed'], 'The response names every fixed entry.' );
		$rows = array_column( Error_Store::query( array( 'per_page' => 500 ) ), null, 'url' );
		for ( $i = 0; $i < 300; $i++ ) {
			$this->assertSame( 'fixed', $rows[ "/gone-$i" ]['status'] );
		}
		$this->assertSame( 'fixed', $rows['/GONE-1/']['status'], 'Entries the new redirects cover are fixed too.' );
		$this->assertSame( $rows['/gone-1']['redirect_id'], $rows['/GONE-1/']['redirect_id'] );
		$this->assertSame( 'open', $rows['/unrelated']['status'] );
		$this->assertNotNull( Wpfair\Redirect\Matcher::find( '/gone-299', $this->context() ), 'The rebuilt cache knows the new redirects.' );
	}

	public function test_made_up_referrers_count_as_other_beyond_the_limit(): void {
		global $wpdb;
		$id = Redirect_Store::insert(
			array(
				'source' => '/ref',
				'target' => '/x',
			)
		);
		for ( $i = 0; $i < Wpfair\Redirect\Stats::MAX_PAGES + 5; $i++ ) {
			Wpfair\Redirect\Stats::record( Redirect_Store::get( $id ), $this->context( array( 'referrer' => "https://site.example/page-$i/" ) ) );
		}
		// A known page still counts after the limit.
		Wpfair\Redirect\Stats::record( Redirect_Store::get( $id ), $this->context( array( 'referrer' => 'https://site.example/page-0/' ) ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads the test result.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT host, path, hits FROM %i WHERE redirect_id = %d', wpfair_redirect_tables()['pages'], $id ), ARRAY_A );
		$this->assertCount( Wpfair\Redirect\Stats::MAX_PAGES + 1, $rows );
		$by_path = array_column( $rows, 'hits', 'path' );
		$this->assertSame( '2', $by_path['/page-0/'] );
		$this->assertSame( '5', array_column( $rows, 'hits', 'host' )['other'] );
	}

	public function test_the_statistics_count_every_referred_hit_beyond_the_top_ten(): void {
		$id = Redirect_Store::insert(
			array(
				'source' => '/many',
				'target' => '/x',
			)
		);
		for ( $i = 0; $i < 12; $i++ ) {
			Wpfair\Redirect\Stats::record( Redirect_Store::get( $id ), $this->context( array( 'referrer' => "https://site-$i.example/" ) ) );
		}
		Wpfair\Redirect\Stats::record( Redirect_Store::get( $id ), $this->context( array( 'referrer' => '' ) ) );
		$stats = Wpfair\Redirect\Stats::for_redirect( $id );
		$this->assertCount( 10, $stats['referrers'] );
		$this->assertSame( 12, $stats['referred'], 'The rest of the 13 hits counts as direct.' );
		$today = gmdate( 'Y-m-d' );
		$range = Wpfair\Redirect\Stats::range( 'redirect', $today, $today, array( $id ) );
		$this->assertCount( 12, $range['sites'] );
		$this->assertSame( 1, $range['direct'] );
		$this->assertSame( 13, Redirect_Store::get( $id )['hits'] );
	}

	public function test_a_hit_that_loses_the_insert_race_still_counts(): void {
		// The row appears between this request's UPDATE (no row yet) and its INSERT, as a parallel request
		// would add it: the INSERT is ignored, and the hit counts on the existing row.
		$add = static function ( $query ) {
			static $done = false;
			if ( ! $done && str_starts_with( ltrim( $query ), 'INSERT IGNORE' ) ) {
				$done = true;
				Error_Store::merge(
					array(
						'url'  => '/raced',
						'hits' => 1,
					)
				);
			}
			return $query;
		};
		add_filter( 'query', $add );
		Error_Store::record( '/raced' );
		remove_filter( 'query', $add );
		$rows = array_column( Error_Store::query( array( 'per_page' => 0 ) ), 'hits', 'url' );
		$this->assertSame( 2, $rows['/raced'] );
	}
}
