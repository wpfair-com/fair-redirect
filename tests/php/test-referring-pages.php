<?php
/**
 * Referring pages per day (#155): what is kept of a referrer, the cleanup, and the move of the referring
 * hosts of earlier versions.
 *
 * @package Fair\Redirect
 */

use Fair\Redirect\Redirect_Store;
use Fair\Redirect\Stats;

/**
 * Tests for Stats::referring_page(), the pages in Stats::cleanup() and migration 10.
 */
class Test_Referring_Pages extends WP_UnitTestCase {

	public function test_a_referrer_keeps_host_and_path_only_and_masks_tokens(): void {
		$this->assertSame(
			array(
				'host' => 'www.reife-frauen.dating',
				'path' => '/region/deutschland/bayern/unterroth-bei-illertissen/',
			),
			Stats::referring_page( 'https://user:secret@WWW.Reife-Frauen.dating/region/deutschland/bayern/unterroth-bei-illertissen/?utm_source=x&token=abc#top' ),
			'No query, no fragment, no user; the host in lower case; a long slug with words stays.'
		);
		$this->assertSame( '/reset/***/done', Stats::referring_page( 'https://shop.example/reset/a8F3k2Q9x7Lm4Pz1Rt6Yw0/done' )['path'], 'A token in the path is masked.' );
		$this->assertSame( '/', Stats::referring_page( 'https://news.example' )['path'] );
		$this->assertNull( Stats::referring_page( '' ) );
		$this->assertNull( Stats::referring_page( home_url( '/blog/' ) ), 'A page of this site is not a referrer.' );
		$this->assertNull( Stats::referring_page( 'android-app://com.example' ) );
		$this->assertSame( 500, strlen( Stats::referring_page( 'https://long.example/' . str_repeat( 'a/', 400 ) )['path'] ) );
	}

	public function test_a_click_counts_its_page_on_its_day_and_the_cleanup_follows_the_retention(): void {
		global $wpdb;
		$id      = Redirect_Store::insert(
			array(
				'source' => '/counted',
				'target' => '/x',
			)
		);
		$context = array(
			'agent'    => 'Mozilla/5.0',
			'mobile'   => false,
			'referrer' => 'https://blog.example/post/?ref=1',
			'country'  => '',
		);
		Stats::record( Redirect_Store::get( $id ), $context );
		Stats::record( Redirect_Store::get( $id ), $context );
		$table = fair_redirect_tables()['pages'];
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT day, host, path, hits FROM %i WHERE redirect_id = %d', $table, $id ), ARRAY_A );
		$this->assertSame(
			array(
				array(
					'day'  => gmdate( 'Y-m-d' ),
					'host' => 'blog.example',
					'path' => '/post/',
					'hits' => '2',
				),
			),
			$rows
		);
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET day = %s WHERE redirect_id = %d', $table, gmdate( 'Y-m-d', time() - 400 * DAY_IN_SECONDS ), $id ) );
		Stats::cleanup();
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE redirect_id = %d', $table, $id ) ), 'Older than the 365 days kept.' );
		// phpcs:enable
	}
}
