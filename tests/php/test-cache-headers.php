<?php
/**
 * Answers that change with the visitor or the time are not cached (#103): what Matcher::find() reports
 * through `$varies`, for a redirect that applies and for one it passes over.
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Health;
use Wpfair\Redirect\Matcher;
use Wpfair\Redirect\Redirect_Store;
use Wpfair\Redirect\Redirector;

/**
 * Tests for Matcher::varies() and the `$varies` argument of Matcher::find().
 */
class Test_Cache_Headers extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Redirect_Store::rebuild();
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
	 * What find() reports for a request, and whether it matched.
	 *
	 * @param string              $uri     Request URI.
	 * @param array<string,mixed> $context Context overrides.
	 * @return array{0: string[]|null, 1: bool}
	 */
	private function varies( string $uri, array $context = array() ): array {
		$varies = null;
		$match  = Matcher::find(
			$uri,
			$context + array(
				'logged_in' => false,
				'roles'     => array(),
				'mobile'    => false,
				'language'  => '',
				'referrer'  => '',
				'agent'     => 'Mozilla/5.0',
				'cookies'   => array(),
				'not_found' => true,
				'country'   => '',
				'weekday'   => 1,
				'minute'    => 600,
			),
			array(),
			$varies
		);
		return array( $varies, null !== $match );
	}

	/**
	 * A condition.
	 *
	 * @param string $type     Type.
	 * @param string $value    Value.
	 * @param string $operator Operator.
	 * @return array<string,string>
	 */
	private function condition( string $type, string $value, string $operator = 'is' ): array {
		return array(
			'type'     => $type,
			'operator' => $operator,
			'value'    => $value,
		);
	}

	public function test_a_plain_redirect_and_a_page_without_one_stay_cacheable(): void {
		$this->add( array( 'source' => '/plain' ) );
		$this->assertSame( array( null, true ), $this->varies( '/plain' ) );
		$this->assertSame( array( null, false ), $this->varies( '/nothing-here' ) );
	}

	public function test_a_device_condition_varies_on_the_user_agent_whether_it_applies_or_not(): void {
		$this->add(
			array(
				'source'     => '/app',
				'conditions' => array( $this->condition( 'device', 'mobile' ) ),
			)
		);
		// The mobile visitor is redirected, the desktop visitor gets the page: neither answer may be cached.
		$this->assertSame( array( array( 'User-Agent', 'Sec-CH-UA-Mobile' ), true ), $this->varies( '/app', array( 'mobile' => true ) ) );
		$this->assertSame( array( array( 'User-Agent', 'Sec-CH-UA-Mobile' ), false ), $this->varies( '/app' ) );
	}

	public function test_each_condition_names_the_header_it_reads(): void {
		$cases = array(
			'/login'    => array( $this->condition( 'login', 'in' ), array( 'Cookie' ) ),
			'/lang'     => array( $this->condition( 'language', 'de' ), array( 'Accept-Language' ) ),
			'/ref'      => array( $this->condition( 'referrer', 'example.com', 'contains' ), array( 'Referer' ) ),
			'/agent'    => array( $this->condition( 'agent', 'bot', 'contains' ), array( 'User-Agent' ) ),
			'/cookie'   => array( $this->condition( 'cookie', 'seen', 'exists' ), array( 'Cookie' ) ),
			// Time and weekday read no header: no-cache alone.
			'/weekday'  => array( $this->condition( 'weekday', '6' ), array() ),
			'/combined' => array( array( $this->condition( 'device', 'mobile' ), $this->condition( 'agent', 'x', 'contains' ), $this->condition( 'login', 'in' ) ), array( 'User-Agent', 'Sec-CH-UA-Mobile', 'Cookie' ) ),
		);
		foreach ( $cases as $source => list( $conditions, $headers ) ) {
			$this->add(
				array(
					'source'     => $source,
					'conditions' => isset( $conditions['type'] ) ? array( $conditions ) : $conditions,
				)
			);
			$this->assertSame( $headers, $this->varies( $source )[0], $source );
		}
	}

	public function test_the_country_varies_on_the_header_of_its_source(): void {
		update_option( 'wpfair_redirect_settings', array( 'country_source' => 'cloudflare' ) );
		$this->add(
			array(
				'source'     => '/shop',
				'conditions' => array( $this->condition( 'country', 'DE' ) ),
			)
		);
		$this->assertSame( array( 'CF-IPCOUNTRY' ), $this->varies( '/shop' )[0] );

		// The server's GeoIP module is no request header: no-cache without Vary.
		update_option( 'wpfair_redirect_settings', array( 'country_source' => 'geoip' ) );
		$this->assertSame( array(), $this->varies( '/shop' )[0] );
	}

	public function test_only_when_the_page_does_not_exist_keeps_a_redirect_cacheable(): void {
		// Automatic redirects carry this condition; it depends on the site's content, not the visitor.
		$this->add(
			array(
				'source'     => '/renamed',
				'conditions' => array( $this->condition( 'not_found', 'yes' ) ),
			)
		);
		$this->assertSame( array( null, true ), $this->varies( '/renamed' ) );
	}

	public function test_dates_hit_limits_and_rotation_vary_with_time(): void {
		$future = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
		$past   = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$this->add(
			array(
				'source'    => '/soon',
				'starts_at' => $future,
			)
		);
		$this->add(
			array(
				'source'    => '/started',
				'starts_at' => $past,
			)
		);
		$this->add(
			array(
				'source'  => '/until',
				'ends_at' => $future,
			)
		);
		$this->add(
			array(
				'source'   => '/limited',
				'max_hits' => 100,
			)
		);
		$this->add(
			array(
				'source'   => '/over',
				'ends_at'  => $past,
				'fallback' => '/after',
			)
		);
		$this->add(
			array(
				'kind'     => 'short',
				'source'   => '/go/spin',
				'target'   => 'https://example.com/a',
				'rotation' => array(
					'mode'    => 'random',
					'weight'  => 50,
					'targets' => array(
						array(
							'url'    => 'https://example.com/b',
							'weight' => 50,
						),
					),
				),
			)
		);
		// Not started yet: the page now, the redirect from tomorrow.
		$this->assertSame( array( array(), false ), $this->varies( '/soon' ) );
		$this->assertSame( array( null, true ), $this->varies( '/started' ), 'Started, no end: the same answer from now on.' );
		$this->assertSame( array( array(), true ), $this->varies( '/until' ) );
		$this->assertSame( array( array(), true ), $this->varies( '/limited' ) );
		$this->assertSame( array( null, true ), $this->varies( '/over' ), 'Ended: the fallback answers from now on.' );
		$this->assertSame( array( array(), true ), $this->varies( '/go/spin' ) );
	}

	public function test_a_plain_redirect_from_a_404_drops_the_no_cache_headers_of_the_404(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$this->add( array( 'source' => '/gone-page' ) );
		$this->add(
			array(
				'source'  => '/gone-soon',
				'ends_at' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		$this->go_to( '/gone-page/' );
		$this->assertTrue( is_404() );
		$varies       = null;
		$timed_varies = null;
		$plain        = Matcher::find( '/gone-page', Health::visitor( array( 'not_found' => true ) ), array(), $varies );
		$this->assertTrue( Redirector::cacheable_404( $plain, $varies ) );
		// An answer that changes with the time stays uncached (#103), and so do 410 and logged-in visitors.
		$timed = Matcher::find( '/gone-soon', Health::visitor( array( 'not_found' => true ) ), array(), $timed_varies );
		$this->assertFalse( Redirector::cacheable_404( $timed, $timed_varies ) );
		$this->assertFalse( Redirector::cacheable_404( array( 'url' => '' ) + $plain, null ) );
		wp_set_current_user( self::factory()->user->create() );
		$this->assertFalse( Redirector::cacheable_404( $plain, null ) );
		// A redirect from a page that exists: WordPress sent no 404 headers to drop.
		wp_set_current_user( 0 );
		$this->go_to( '/' );
		$this->assertFalse( Redirector::cacheable_404( $plain, null ) );
	}
}
