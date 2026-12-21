<?php
/**
 * Referring pages per day (#155): what is kept of a referrer, the cleanup, and the move of the referring
 * hosts of earlier versions.
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Redirect_Store;
use Wpfair\Redirect\Stats;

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
		$path = static fn( string $url ) => Stats::referring_page( $url )['path'];
		$this->assertSame( '/reset/***/done', $path( 'https://shop.example/reset/a8F3k2Q9x7Lm4Pz1Rt6Yw0/done' ), 'A token in the path is masked.' );
		$this->assertSame( '/reset/***/done', $path( 'https://shop.example/reset/a8F3k2Q9x7-Lm4Pz1Rt6Yw0/done' ), 'Also a URL-safe one with a hyphen.' );
		$this->assertSame( '/order/***/', $path( 'https://shop.example/order/202611110123456/' ), 'A long number.' );
		$this->assertSame( '/reset/***/done', $path( 'https://shop.example/reset/a8F3k2Q9%2Fx7Lm4Pz1Rt6Yw0/done' ), 'Base64 with an encoded slash.' );
		$this->assertSame( '/reset/***/done', $path( 'https://shop.example/reset/Zm9vYmFy%2BYmF6cXV4MTIzNDU2Nzg5%3D/done' ), 'Base64 with + and =.' );
		$this->assertSame( '/reset/***/done', $path( 'https://shop.example/reset/a8F3k2%2BQ9xLmPzAb/done' ), 'Short base64 with +.' );
		$this->assertSame( '/reset/***/done', $path( 'https://shop.example/reset/a8F3k2%2FQ9xLmPzAb/done' ), 'Short base64 with an encoded slash.' );
		$this->assertSame( '/reset/***/done', $path( 'https://shop.example/reset/a8F3k2+Q9xLmPzAb/done' ), 'A plain + too.' );
		$this->assertSame( '/reset/***/done', $path( 'https://shop.example/reset/a8F3k2~Q9xLmPzAb/done' ), 'A ~ does not split a token.' );
		$this->assertSame( '/reset/***/done', $path( 'https://shop.example/reset/a8F3k2%7EQ9xLmPzAb/done' ), 'Nor an encoded one.' );
		$this->assertSame( '/reset/***/done', $path( 'https://shop.example/reset/a8F3k2-Q9xLmPzAb/done' ), 'Nor a hyphen.' );
		$this->assertSame( '/reset/***/done', $path( 'https://shop.example/reset/a8F3k2_Q9xLmPzAb/done' ), 'Nor an underscore.' );
		$this->assertSame( '/invite/***/', $path( 'https://app.example/invite/3f2b8c1e-9d4a-4b7e-a1c2-5e6f7a8b9c0d/' ), 'A UUID.' );
		$this->assertSame( '/cancellations/***', $path( 'https://calendly.example/cancellations/59174c19-18c9-4960-ad08-255becca6315' ), 'Any UUID.' );
		$this->assertSame( '/file/***/', $path( 'https://cdn.example/file/9f86d081884c7d659a2feaa0c55ad015/' ), 'A hash.' );
		$this->assertSame( '/s/***/', $path( 'https://app.example/s/QmFzZVNlY3JldFRva2Vu/' ), 'Mixed case without digits.' );
		foreach ( array(
			'/2026-sommer-aktion-berlin-mitte/',
			'/iphone15-pro-max-angebot/',
			'/%E6%9D%B1%E4%BA%AC%E9%83%BD%E6%96%B0%E5%AE%BF%E5%8C%BA/',
			'/%C3%9Cbergr%C3%B6%C3%9Fen-mode-damen/',
			'/blog/2026/11/11/gute-nachrichten/',
			'/blackfriday2026/',
			'/blackfriday2025/',
			'/Casual-Apfelkuchen-Insta/',
			'/mp3-player-test2026/',
			'/product/sku-4711-blau/',
			'/blog/b2b-vs-b2c-marketing/',
			'/blog/b2b-and-b2c-ecommerce/',
			'/4x4-offroad-touren/',
		) as $page ) {
			$this->assertSame( $page, $path( 'https://site.example' . $page ), 'A page name stays: ' . $page );
		}
		$this->assertSame( '/', $path( 'https://news.example' ) );
		$this->assertNull( Stats::referring_page( '' ) );
		// A short link on the site's own pages: which page brings the clicks is the point (#155).
		$this->assertSame(
			array(
				'host' => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
				'path' => (string) wp_parse_url( home_url( '/blog/post/' ), PHP_URL_PATH ),
			),
			Stats::referring_page( home_url( '/blog/post/' ) )
		);
		$this->assertNull( Stats::referring_page( admin_url( 'admin.php?page=wpfair-redirect-wp-admin' ) ), 'Not the admin.' );
		$this->assertNull( Stats::referring_page( wp_login_url() ), 'Not the login.' );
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
		$table = wpfair_redirect_tables()['pages'];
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
