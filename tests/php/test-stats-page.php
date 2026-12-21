<?php
/**
 * The statistics page (#141): redirects or short links in a range of days, filtered by link and group, and
 * the small 30-day chart of the lists.
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Redirect_Store;
use Wpfair\Redirect\Stats;

/**
 * Tests for Stats::range(), Stats::sparks() and GET wpfair-redirect/v1/stats.
 */
class Test_Stats_Page extends WP_UnitTestCase {

	/**
	 * IDs: partner (short, group Social), newsletter (short), old (redirect).
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		wpfair_redirect_grant_capability();
		$this->ids = array(
			'partner'    => Redirect_Store::insert(
				array(
					'kind'       => 'short',
					'source'     => '/go/partner',
					'target'     => 'https://example.org/p',
					'group_name' => 'Social',
				)
			),
			'newsletter' => Redirect_Store::insert(
				array(
					'kind'   => 'short',
					'source' => '/go/newsletter',
					'target' => 'https://example.org/n',
				)
			),
			'old'        => Redirect_Store::insert(
				array(
					'source' => '/old/',
					'target' => '/new/',
				)
			),
		);
		// Today, 10 days ago and 100 days ago; mobile and bots of each day.
		$this->day( 'partner', 0, 10, 4, 1 );
		$this->day( 'partner', 10, 5, 0, 0 );
		$this->day( 'partner', 100, 50, 0, 0 );
		$this->day( 'newsletter', 0, 3, 3, 0 );
		$this->day( 'old', 0, 7, 0, 7 );
		global $wpdb;
		$tables = wpfair_redirect_tables();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's tables.
		$wpdb->insert(
			$tables['breakdown'],
			array(
				'redirect_id' => $this->ids['partner'],
				'day'         => gmdate( 'Y-m-d' ),
				'dimension'   => 'device',
				'value'       => 'mobile',
				'hits'        => 4,
			)
		);
		$wpdb->insert(
			$tables['breakdown'],
			array(
				'redirect_id' => $this->ids['partner'],
				'day'         => gmdate( 'Y-m-d', time() - 100 * DAY_IN_SECONDS ),
				'dimension'   => 'device',
				'value'       => 'desktop',
				'hits'        => 50,
			)
		);
		$wpdb->insert(
			$tables['pages'],
			array(
				'redirect_id' => $this->ids['partner'],
				'day'         => gmdate( 'Y-m-d' ),
				'host'        => 'instagram.com',
				'path'        => '/p/abc/',
				'page_hash'   => md5( 'instagram.com/p/abc/' ),
				'hits'        => 6,
			)
		);
		$wpdb->insert(
			$tables['pages'],
			array(
				'redirect_id' => $this->ids['partner'],
				'day'         => gmdate( 'Y-m-d', time() - 100 * DAY_IN_SECONDS ),
				'host'        => 'old.example',
				'path'        => '/',
				'page_hash'   => md5( 'old.example/' ),
				'hits'        => 40,
			)
		);
		$wpdb->update( $tables['redirects'], array( 'hits' => 65 ), array( 'id' => $this->ids['partner'] ) );
		// phpcs:enable
	}

	/**
	 * Stores one daily row.
	 *
	 * @param string $name   Key of $this->ids.
	 * @param int    $ago    Days before today.
	 * @param int    $hits   Hits.
	 * @param int    $mobile Of these on mobile.
	 * @param int    $bots   Of these by bots.
	 */
	private function day( string $name, int $ago, int $hits, int $mobile, int $bots ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's table.
		$wpdb->insert(
			wpfair_redirect_tables()['stats'],
			array(
				'redirect_id' => $this->ids[ $name ],
				'day'         => gmdate( 'Y-m-d', time() - $ago * DAY_IN_SECONDS ),
				'hits'        => $hits,
				'mobile'      => $mobile,
				'bots'        => $bots,
			)
		);
	}

	/**
	 * GET /stats.
	 *
	 * @param array<string,mixed> $params Parameters.
	 */
	private function get( array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/wpfair-redirect/v1/stats' );
		$request->set_query_params( $params );
		return rest_do_request( $request );
	}

	public function test_a_range_counts_its_days_and_its_kind_only(): void {
		$from = gmdate( 'Y-m-d', time() - 29 * DAY_IN_SECONDS );
		$to   = gmdate( 'Y-m-d' );
		$data = Stats::range( 'short', $from, $to );
		$this->assertSame(
			array(
				'hits'   => 18,
				'mobile' => 7,
				'bots'   => 1,
				'links'  => 2,
			),
			$data['totals'],
			'The day 100 days ago and the redirect are left out.'
		);
		$this->assertSame( array( $this->ids['partner'], $this->ids['newsletter'] ), array_column( $data['links'], 'id' ), 'Most hits first.' );
		$this->assertSame( array( 15, 3 ), array_column( $data['links'], 'hits' ) );
		$this->assertSame(
			array(
				array(
					'value' => 'mobile',
					'hits'  => 4,
				),
			),
			$data['breakdown']['device']
		);
		$this->assertSame( 7, Stats::range( 'redirect', $from, $to )['totals']['hits'] );
	}

	public function test_one_link_or_one_group_narrows_everything_also_the_referring_pages(): void {
		$from    = gmdate( 'Y-m-d', time() - 99 * DAY_IN_SECONDS );
		$to      = gmdate( 'Y-m-d' );
		$partner = Stats::range( 'short', $from, $to, array( $this->ids['partner'] ) );
		$this->assertSame( 15, $partner['totals']['hits'] );
		$this->assertSame(
			array(
				array(
					'host' => 'instagram.com',
					'hits' => 6,
				),
			),
			$partner['sites'],
			'Only the range: the page of 100 days ago is left out.'
		);
		$this->assertSame( '/p/abc/', $partner['pages'][0]['path'] );
		$this->assertSame( 9, $partner['direct'], '15 hits in the range, 6 of them from a page.' );
		$this->assertSame( 15, Stats::range( 'short', $from, $to, array(), 'Social' )['totals']['hits'] );
		$this->assertSame( 0, Stats::range( 'short', $from, $to, array( $this->ids['old'] ) )['totals']['hits'], 'A redirect is not a short link.' );
		$with_old = Stats::range( 'short', gmdate( 'Y-m-d', time() - 100 * DAY_IN_SECONDS ), $to, array( $this->ids['partner'] ) );
		$this->assertSame( 65, $with_old['totals']['hits'] );
	}

	public function test_the_list_carries_30_days_for_rows_with_hits(): void {
		$sparks = Stats::sparks( array( $this->ids['partner'], $this->ids['newsletter'] ) );
		$this->assertEqualsCanonicalizing( array( $this->ids['partner'], $this->ids['newsletter'] ), array_keys( $sparks ), 'Only the redirects asked for (#195).' );
		$this->assertSame( array(), Stats::sparks( array() ) );
		$this->assertCount( 30, $sparks[ $this->ids['partner'] ] );
		$this->assertSame( 10, $sparks[ $this->ids['partner'] ][29], 'Today is last.' );
		$this->assertSame( 5, $sparks[ $this->ids['partner'] ][19] );
		$this->assertSame( 15, array_sum( $sparks[ $this->ids['partner'] ] ), 'Not the day 100 days ago.' );
		$request = new WP_REST_Request( 'GET', '/wpfair-redirect/v1/redirects' );
		$request->set_query_params( array( 'kind' => 'short' ) );
		$rows = array_column( rest_do_request( $request )->get_data(), null, 'id' );
		$this->assertSame( 10, $rows[ $this->ids['partner'] ]['spark'][29] );
		// A page of the list reads the daily rows of its own redirects only.
		$read = array();
		add_filter(
			'query',
			static function ( $sql ) use ( &$read ) {
				if ( str_contains( $sql, 'SELECT redirect_id, day, hits' ) ) {
					$read[] = $sql;
				}
				return $sql;
			}
		);
		$request->set_query_params(
			array(
				'kind'     => 'redirect',
				'per_page' => 1,
			)
		);
		rest_do_request( $request );
		$this->assertCount( 1, $read );
		$this->assertStringContainsString( 'redirect_id IN (' . $this->ids['old'] . ')', $read[0] );
		$request->set_query_params( array( 'kind' => 'short' ) );
		update_option( 'wpfair_redirect_settings', array( 'stats' => false ) );
		$rows = array_column( rest_do_request( $request )->get_data(), null, 'id' );
		$this->assertSame( array(), $rows[ $this->ids['partner'] ]['spark'], 'Statistics off: no chart.' );
	}

	public function test_rest_reads_a_range_and_refuses_a_wrong_one(): void {
		$data = $this->get(
			array(
				'kind' => 'short',
				'ids'  => array( $this->ids['partner'] ),
			)
		)->get_data();
		$this->assertSame( gmdate( 'Y-m-d' ), $data['to'], 'Today by default.' );
		$this->assertSame( gmdate( 'Y-m-d', time() - 29 * DAY_IN_SECONDS ), $data['from'], '30 days by default.' );
		$this->assertSame( 15, $data['totals']['hits'] );
		$this->assertTrue( $data['enabled'] );
		$this->assertSame( 365, $data['retention'] );
		$this->assertSame( array(), $data['targets'] );
		foreach ( array(
			array(
				'from' => '2026-02-30',
				'to'   => '2026-03-01',
			),
			array(
				'from' => '2026-03-02',
				'to'   => '2026-03-01',
			),
			array(
				'from' => '2010-01-01',
				'to'   => '2026-03-01',
			),
		) as $range ) {
			$this->assertSame( 400, $this->get( $range )->get_status(), wp_json_encode( $range ) );
		}
		$this->assertSame( 400, $this->get( array( 'kind' => 'both' ) )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->get()->get_status() );
	}

	public function test_every_used_link_counts_also_beyond_500(): void {
		global $wpdb;
		$tables = wpfair_redirect_tables();
		$today  = gmdate( 'Y-m-d' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's tables, many rows at once.
		for ( $i = 0; $i < 505; $i++ ) {
			$wpdb->insert(
				$tables['redirects'],
				array(
					'source'      => "/many-$i",
					'source_hash' => md5( "/many-$i" ),
					'kind'        => 'redirect',
					'target'      => '/x',
				)
			);
			$wpdb->insert(
				$tables['stats'],
				array(
					'redirect_id' => $wpdb->insert_id,
					'day'         => $today,
					'hits'        => 1,
				)
			);
		}
		// phpcs:enable
		$data = Stats::range( 'redirect', $today, $today );
		$this->assertSame( 506, $data['totals']['links'], 'The 505 and the one from set_up().' );
		$this->assertCount( 506, $data['links'] );
	}
}
