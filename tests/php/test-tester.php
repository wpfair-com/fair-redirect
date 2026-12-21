<?php
/**
 * The URL tester names a redirect that exists but did not answer, and why (#223), instead of saying that
 * wpfair Redirect has no redirect for the URL.
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Health;
use Wpfair\Redirect\Redirect_Store;

/**
 * Tests for Health::trace() skipped and Matcher::unanswered().
 */
class Test_Tester extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Redirect_Store::rebuild();
	}

	/**
	 * Saves a redirect.
	 *
	 * @param array<string,mixed> $data Fields.
	 */
	private function add( array $data ): int {
		$id = Redirect_Store::insert( $data + array( 'target' => '/new' ) );
		$this->assertIsInt( $id );
		return $id;
	}

	/**
	 * The reasons the tester gives for a URL, by redirect ID.
	 *
	 * @param string $url URL or path.
	 * @return array<int,string>
	 */
	private function reasons( string $url ): array {
		$trace = Health::trace( $url, array(), true );
		$this->assertSame( 'none', $trace['result'], $url );
		return array_column( $trace['skipped'], 'reason', 'id' );
	}

	public function test_a_redirect_that_is_off_is_named(): void {
		$exact    = $this->add(
			array(
				'source'  => '/summer-sale',
				'enabled' => false,
			)
		);
		$wildcard = $this->add(
			array(
				'source'     => '/old/*',
				'match_type' => 'wildcard',
				'enabled'    => false,
			)
		);
		$this->assertSame( array( $exact => 'off' ), $this->reasons( '/summer-sale' ) );
		$this->assertSame( array( $wildcard => 'off' ), $this->reasons( '/old/page' ) );
		$skipped = Health::trace( '/summer-sale', array(), true )['skipped'][0];
		$this->assertSame( '/summer-sale', $skipped['source'] );
		$this->assertSame( 'redirect', $skipped['kind'] );
	}

	public function test_a_condition_that_does_not_apply_is_named(): void {
		$id = $this->add(
			array(
				'source'     => '/menu',
				'conditions' => array(
					array(
						'type'     => 'device',
						'operator' => 'is',
						'value'    => 'mobile',
					),
				),
			)
		);
		$this->assertSame( array( $id => 'condition' ), $this->reasons( '/menu' ) );
		// The tester can act as a phone; then the redirect answers.
		$trace = Health::trace( '/menu', array( 'mobile' => true ), true );
		$this->assertSame( 'ok', $trace['result'] );
		$this->assertSame( array(), $trace['skipped'] );
	}

	public function test_only_when_the_page_does_not_exist_has_its_own_reason(): void {
		$this->set_permalink_structure( '/%postname%/' );
		self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'about',
				'post_status' => 'publish',
			)
		);
		$id = $this->add(
			array(
				'source'     => '/about/',
				'conditions' => array(
					array(
						'type'     => 'not_found',
						'operator' => 'is',
						'value'    => 'yes',
					),
				),
			)
		);
		$this->assertSame( array( $id => 'page_exists' ), $this->reasons( '/about/' ) );
	}

	public function test_schedule_and_hit_limit_are_named_with_their_date_and_limit(): void {
		global $wpdb;
		$later = $this->add(
			array(
				'source'    => '/later',
				'starts_at' => gmdate( 'c', time() + HOUR_IN_SECONDS ),
			)
		);
		$over  = $this->add(
			array(
				'source'  => '/over',
				'ends_at' => gmdate( 'c', time() - HOUR_IN_SECONDS ),
			)
		);
		$used  = $this->add(
			array(
				'source'   => '/used',
				'max_hits' => 3,
				'kind'     => 'redirect',
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test data.
		$wpdb->update( Redirect_Store::table(), array( 'hits' => 3 ), array( 'id' => $used ) );
		Redirect_Store::rebuild();

		$this->assertSame( array( $later => 'starts' ), $this->reasons( '/later' ) );
		$this->assertSame( Redirect_Store::get( $later )['starts_at'], Health::trace( '/later', array(), true )['skipped'][0]['date'] );
		$this->assertSame( array( $over => 'ended' ), $this->reasons( '/over' ) );
		$this->assertNotSame( '', Health::trace( '/over', array(), true )['skipped'][0]['date'] );
		$this->assertSame( array( $used => 'limit' ), $this->reasons( '/used' ) );
		$this->assertSame( 3, Health::trace( '/used', array(), true )['skipped'][0]['max_hits'] );
	}

	public function test_a_target_post_that_is_gone_is_named(): void {
		$post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$id   = $this->add(
			array(
				'source'      => '/to-post',
				'target_type' => 'post',
				'target'      => '',
				'target_id'   => $post,
			)
		);
		wp_delete_post( $post, true );
		$this->assertSame( array( $id => 'target' ), $this->reasons( '/to-post' ) );
	}

	public function test_nothing_is_named_without_a_redirect_or_when_one_answers(): void {
		$this->assertSame( array(), $this->reasons( '/nothing-here' ) );
		$this->add( array( 'source' => '/works' ) );
		$this->add(
			array(
				'source'  => '/works-off',
				'enabled' => false,
			)
		);
		$trace = Health::trace( '/works', array(), true );
		$this->assertSame( 'ok', $trace['result'] );
		$this->assertSame( array(), $trace['skipped'] );
		// Another URL with a similar source is not named.
		$this->assertSame( array(), $this->reasons( '/work' ) );
	}

	public function test_an_ended_redirect_with_a_fallback_still_answers(): void {
		$this->add(
			array(
				'source'   => '/promo',
				'ends_at'  => gmdate( 'c', time() - HOUR_IN_SECONDS ),
				'fallback' => '/promo-ended',
			)
		);
		$trace = Health::trace( '/promo', array(), true );
		$this->assertCount( 1, $trace['steps'] );
		$this->assertSame( array(), $trace['skipped'] );
	}

	public function test_only_the_tester_explains_and_the_link_scan_runs_no_diagnostic_query(): void {
		global $wpdb;
		$this->add(
			array(
				'source'  => '/summer-sale',
				'enabled' => false,
			)
		);
		$this->add(
			array(
				'source'     => '/old/*',
				'match_type' => 'wildcard',
				'enabled'    => false,
			)
		);
		// Without the flag (link scan, Check) nothing is explained.
		$this->assertSame( array(), Health::trace( '/summer-sale' )['skipped'] );
		// The link scan asks Health::trace() for an internal URL without a redirect: no query reads turned off
		// redirects or every pattern.
		$queries = array();
		$watch   = static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $watch );
		\Wpfair\Redirect\Link_Scan::internal( home_url( '/summer-sale' ), true );
		\Wpfair\Redirect\Link_Scan::internal( home_url( '/old/page' ), true );
		remove_filter( 'query', $watch );
		$table = Redirect_Store::table();
		foreach ( $queries as $sql ) {
			$this->assertStringNotContainsString( "match_type IN ('wildcard','regex') ORDER BY", $sql );
			if ( str_contains( $sql, $table ) && str_contains( $sql, 'source_hash IN' ) ) {
				$this->assertStringContainsString( 'enabled = 1', $sql );
			}
		}
	}
}
