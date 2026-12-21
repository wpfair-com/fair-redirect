<?php
/**
 * Hits by device type, browser and country (#65): daily counts only, nothing about a visitor.
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Redirect_Store;
use Wpfair\Redirect\Stats;

/**
 * Tests for the breakdown in src/class-stats.php.
 */
class Test_Breakdown extends WP_UnitTestCase {

	const CHROME_MAC             = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36';
	const SAFARI_IPHONE          = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';
	const EDGE_WINDOWS           = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36 Edg/130.0';
	const FIREFOX_ANDROID_TABLET = 'Mozilla/5.0 (Android 14; Tablet; rv:131.0) Gecko/131.0 Firefox/131.0';

	public function test_device_and_browser_families(): void {
		$this->assertSame( 'desktop', Stats::device( self::CHROME_MAC, false ) );
		$this->assertSame( 'mobile', Stats::device( self::SAFARI_IPHONE, true ) );
		$this->assertSame( 'tablet', Stats::device( self::FIREFOX_ANDROID_TABLET, true ) );
		$this->assertSame( 'bot', Stats::device( 'Googlebot/2.1', false ) );
		$this->assertSame( 'chrome', Stats::browser( self::CHROME_MAC ) );
		$this->assertSame( 'safari', Stats::browser( self::SAFARI_IPHONE ) );
		$this->assertSame( 'edge', Stats::browser( self::EDGE_WINDOWS ), 'Edge also names Chrome and Safari.' );
		$this->assertSame( 'firefox', Stats::browser( self::FIREFOX_ANDROID_TABLET ) );
		$this->assertSame( 'bot', Stats::browser( '' ) );
		$this->assertSame( 'other', Stats::browser( 'SomeReader/1.0' ) );
	}

	public function test_hits_are_counted_per_day_and_summed_for_the_window(): void {
		$id      = Redirect_Store::insert(
			array(
				'source' => '/counted',
				'target' => '/x',
			)
		);
		$context = static fn( string $agent, bool $mobile, string $country ) => array(
			'agent'    => $agent,
			'mobile'   => $mobile,
			'referrer' => '',
			'country'  => $country,
		);
		$row     = Redirect_Store::get( $id );
		Stats::record( $row, $context( self::CHROME_MAC, false, 'AT' ) );
		Stats::record( $row, $context( self::CHROME_MAC, false, 'AT' ) );
		Stats::record( $row, $context( self::SAFARI_IPHONE, true, '' ) );
		$breakdown = Stats::for_redirect( $id, 30 )['breakdown'];
		$this->assertSame(
			array(
				array(
					'value' => 'desktop',
					'hits'  => 2,
				),
				array(
					'value' => 'mobile',
					'hits'  => 1,
				),
			),
			$breakdown['device']
		);
		$this->assertSame( array( 'chrome', 'safari' ), array_column( $breakdown['browser'], 'value' ) );
		$this->assertSame( array( 'AT', 'unknown' ), array_column( $breakdown['country'], 'value' ), 'Without a country source the hit counts as unknown.' );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test setup: rows of an old day.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET day = %s WHERE redirect_id = %d AND dimension = %s', wpfair_redirect_tables()['breakdown'], gmdate( 'Y-m-d', time() - 400 * DAY_IN_SECONDS ), $id, 'browser' ) );
		$this->assertSame( array(), Stats::for_redirect( $id, 30 )['breakdown']['browser'], 'Outside the window.' );
		Stats::cleanup();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- checks the cleanup.
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE dimension = %s', wpfair_redirect_tables()['breakdown'], 'browser' ) ), 'Old days go with the retention.' );
		Redirect_Store::delete( array( $id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- checks the cleanup.
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE redirect_id = %d', wpfair_redirect_tables()['breakdown'], $id ) ) );
	}

	public function test_nothing_is_counted_while_statistics_are_off(): void {
		update_option( 'wpfair_redirect_settings', array( 'stats' => false ) );
		$id = Redirect_Store::insert(
			array(
				'source' => '/quiet',
				'target' => '/x',
			)
		);
		Stats::record(
			Redirect_Store::get( $id ),
			array(
				'agent'    => self::CHROME_MAC,
				'mobile'   => false,
				'referrer' => '',
				'country'  => 'DE',
			)
		);
		$this->assertSame( array(), Stats::for_redirect( $id, 30 )['breakdown']['device'] );
	}
}
