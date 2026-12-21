<?php
/**
 * The click log of Pretty Links comes along as statistics of the imported short links (#207).
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Import\Importer;
use Wpfair\Redirect\Redirect_Store;

/**
 * Tests for Pretty_Link::hits(), Pretty_Link::import_stats() and Stats::import().
 */
class Test_Import_Link_Stats extends WP_UnitTestCase {

	/** Fixture tables in the format of Pretty Links 4.0.18 (src/Database/Migrator.php), without the columns the import does not read. */
	const TABLES = array(
		'prli_links'      => "CREATE TABLE {table} (id int NOT NULL AUTO_INCREMENT, name varchar(255), description text, url text, slug varchar(255), nofollow tinyint(1) DEFAULT 0, track_me tinyint(1) DEFAULT 1, param_forwarding varchar(255), redirect_type varchar(255) DEFAULT '307', created_at datetime NOT NULL, prettypay_link tinyint(1) DEFAULT 0, clicks bigint unsigned NOT NULL DEFAULT 0, uniques bigint unsigned NOT NULL DEFAULT 0, deleted_at datetime DEFAULT NULL, PRIMARY KEY (id))",
		'prli_clicks'     => "CREATE TABLE {table} (id int NOT NULL AUTO_INCREMENT, ip varchar(255) DEFAULT NULL, browser varchar(255) DEFAULT NULL, btype varchar(255) DEFAULT NULL, bversion varchar(255) DEFAULT NULL, os varchar(255) DEFAULT NULL, referer varchar(255) DEFAULT NULL, host varchar(255) DEFAULT NULL, uri varchar(255) DEFAULT NULL, robot tinyint DEFAULT 0, first_click tinyint DEFAULT 0, created_at datetime NOT NULL, link_id int DEFAULT NULL, vuid varchar(25) DEFAULT NULL, country char(2) NOT NULL DEFAULT '', device_type varchar(32) NOT NULL DEFAULT '', user_id bigint unsigned DEFAULT NULL, PRIMARY KEY (id), KEY link_id_created_at (link_id, created_at))",
		'prli_link_metas' => 'CREATE TABLE {table} (id int NOT NULL AUTO_INCREMENT, meta_key varchar(255), meta_value longtext, link_id int NOT NULL, PRIMARY KEY (id))',
	);

	const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36';
	const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';
	const BOT    = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

	/**
	 * Creates the fixture tables once, outside the per-test transaction: CREATE TABLE would commit it.
	 */
	public static function wpSetUpBeforeClass(): void {
		global $wpdb;
		foreach ( self::TABLES as $name => $sql ) {
			$table = $wpdb->prefix . $name;
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- test fixture.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
			$wpdb->query( str_replace( '{table}', $table, $sql ) );
			// phpcs:enable
		}
	}

	/**
	 * Drops the fixture tables.
	 */
	public static function wpTearDownAfterClass(): void {
		global $wpdb;
		foreach ( array_keys( self::TABLES ) as $name ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- test fixture.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $name ) );
		}
	}

	public function set_up(): void {
		parent::set_up();
		Redirect_Store::rebuild();
		wpfair_redirect_forget_import_tables();
		Importer::$transactional = null;
	}

	/**
	 * The import commits its own transactions, which ends the one of the test case; what they committed is
	 * removed here, so the next test starts clean.
	 */
	public function tear_down(): void {
		global $wpdb;
		remove_all_filters( 'query' );
		parent::tear_down();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- test cleanup.
		foreach ( array_keys( self::TABLES ) as $name ) {
			$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $wpdb->prefix . $name ) );
		}
		foreach ( array( 'redirects', 'stats', 'pages', 'breakdown', 'errors' ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', wpfair_redirect_tables()[ $table ] ) );
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s', $wpdb->options, 'wpfair_redirect_dismissed' ) );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET option_value = '0' WHERE option_name = %s", $wpdb->options, Redirect_Store::STALE ) );
		$wpdb->query( 'COMMIT' );
		// phpcs:enable
		wp_cache_flush();
		Redirect_Store::rebuild();
	}

	/**
	 * Inserts rows into a fixture table.
	 *
	 * @param string                         $name Table name without prefix.
	 * @param array<int,array<string,mixed>> $rows Rows.
	 * @return int[] IDs of the rows.
	 */
	private function insert( string $name, array $rows ): array {
		global $wpdb;
		$ids = array();
		foreach ( $rows as $row ) {
			$wpdb->insert( $wpdb->prefix . $name, $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test fixture.
			$ids[] = (int) $wpdb->insert_id;
		}
		return $ids;
	}

	/**
	 * One click row as Pretty Links writes it (ClickWriter::writeRow): the full user agent in `browser`.
	 *
	 * @param int                 $link Link ID.
	 * @param string              $when UTC time.
	 * @param array<string,mixed> $more Further columns.
	 * @return array<string,mixed>
	 */
	private function click( int $link, string $when, array $more = array() ): array {
		return $more + array(
			'link_id'     => $link,
			'created_at'  => $when,
			'ip'          => '203.0.113.7',
			'vuid'        => 'abc123',
			'browser'     => self::CHROME,
			'referer'     => '',
			'uri'         => '/go/deal?token=secret',
			'country'     => '',
			'robot'       => 0,
			'first_click' => 1,
			'user_id'     => 3,
		);
	}

	/**
	 * Three live links, a trashed one, a pixel link and a pay link, each with clicks.
	 *
	 * @return array<string,int> Slug => link ID.
	 */
	private function links(): array {
		$base = array( 'created_at' => '2025-01-01 10:00:00' );
		$ids  = $this->insert(
			'prli_links',
			array(
				array(
					'slug' => 'go/deal',
					'url'  => 'https://partner.example/',
				) + $base,
				array(
					'slug' => 'quiet',
					'url'  => 'https://quiet.example/',
				) + $base,
				array(
					'slug'       => 'trashed',
					'url'        => 'https://trashed.example/',
					'deleted_at' => '2026-01-01 10:00:00',
				) + $base,
				array(
					'slug'          => 'pixel',
					'redirect_type' => 'pixel',
				) + $base,
				array(
					'slug'           => 'pay',
					'url'            => 'https://pay.example/',
					'prettypay_link' => 1,
				) + $base,
			)
		);
		return array_combine( array( 'deal', 'quiet', 'trashed', 'pixel', 'pay' ), $ids );
	}

	/**
	 * Clicks of every link: for `deal` two days within the retention and one far older.
	 *
	 * @param array<string,int> $links Slug => link ID.
	 * @return array{today: string, yesterday: string, old: string}
	 */
	private function clicks( array $links ): array {
		$today     = gmdate( 'Y-m-d' );
		$yesterday = gmdate( 'Y-m-d', time() - DAY_IN_SECONDS );
		$old       = gmdate( 'Y-m-d', time() - 400 * DAY_IN_SECONDS );
		$rows      = array(
			$this->click(
				$links['deal'],
				"$yesterday 08:00:00",
				array(
					'referer' => 'https://news.example/post/a?utm=x&key=secret',
					'country' => 'de',
				)
			),
			$this->click(
				$links['deal'],
				"$yesterday 09:00:00",
				array(
					'referer' => 'https://news.example/post/a',
					'country' => 'DE',
				)
			),
			$this->click(
				$links['deal'],
				"$yesterday 10:00:00",
				array(
					'browser' => self::IPHONE,
					'referer' => 'https://shop.example/reset/aB3dE5fG7hJ9kL2m',
				)
			),
			$this->click(
				$links['deal'],
				"$today 06:30:00",
				array(
					'browser' => self::BOT,
					'robot'   => 1,
				)
			),
			$this->click( $links['deal'], "$today 07:45:00", array( 'robot' => 1 ) ),
			$this->click( $links['deal'], "$old 12:00:00" ),
			$this->click( $links['trashed'], "$today 07:00:00" ),
			$this->click( $links['pixel'], "$today 07:00:00" ),
			$this->click( $links['pay'], "$today 07:00:00" ),
		);
		$this->insert( 'prli_clicks', $rows );
		return compact( 'today', 'yesterday', 'old' );
	}

	/**
	 * Rows of one of our statistics tables for a redirect.
	 *
	 * @param string $table Key of wpfair_redirect_tables().
	 * @param int    $id    Redirect ID.
	 * @param string $order ORDER BY columns.
	 * @return array<int,array<string,mixed>>
	 */
	private function stats( string $table, int $id, string $order ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test, fixed ORDER BY.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE redirect_id = %d ORDER BY $order", wpfair_redirect_tables()[ $table ], $id ), ARRAY_A );
	}

	/**
	 * Imported rows keyed by source.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function imported(): array {
		return array_column( Redirect_Store::query(), null, 'source' );
	}

	public function test_click_log_becomes_daily_statistics_of_the_imported_link(): void {
		$days   = $this->clicks( $this->links() );
		$totals = Importer::run_all( Importer::source( 'pretty-link' ) );
		$this->assertSame( 2, $totals['created'] );
		$this->assertSame( 5, $totals['hits'], 'The clicks of the days the statistics keep.' );

		$rows = $this->imported();
		$deal = $rows['/go/deal'];
		$this->assertSame( 6, $deal['hits'], 'The counter takes every logged click, older days included.' );
		$this->assertSame( $days['today'] . ' 07:45:00', $deal['last_hit'] );
		$this->assertSame( 0, $rows['/quiet']['hits'] );
		$this->assertNull( $rows['/quiet']['last_hit'] );

		$daily = $this->stats( 'stats', $deal['id'], 'day' );
		$this->assertSame(
			array(
				array( $days['yesterday'], '3', '1', '0' ),
				array( $days['today'], '2', '0', '2' ),
			),
			array_map( static fn( $row ) => array( $row['day'], $row['hits'], $row['mobile'], $row['bots'] ), $daily ),
			'Per day: hits, mobile (iPhone) and bots (robot flag or a bot agent); the day older than the retention stays out.'
		);

		$breakdown = array();
		foreach ( $this->stats( 'breakdown', $deal['id'], 'day, dimension, value' ) as $row ) {
			$breakdown[ $row['day'] ][ $row['dimension'] ][ $row['value'] ] = (int) $row['hits'];
		}
		$this->assertSame(
			array(
				'browser' => array(
					'chrome' => 2,
					'safari' => 1,
				),
				'country' => array(
					'DE'      => 2,
					'unknown' => 1,
				),
				'device'  => array(
					'desktop' => 2,
					'mobile'  => 1,
				),
			),
			$breakdown[ $days['yesterday'] ]
		);
		$this->assertSame( array( 'bot' => 2 ), $breakdown[ $days['today'] ]['device'] );
		$this->assertSame( array( 'bot' => 2 ), $breakdown[ $days['today'] ]['browser'] );
		$this->assertSame( array( 'unknown' => 2 ), $breakdown[ $days['today'] ]['country'] );

		$pages = array_map( static fn( $row ) => array( $row['host'], $row['path'], (int) $row['hits'] ), $this->stats( 'pages', $deal['id'], 'host, path' ) );
		$this->assertSame(
			array(
				array( 'news.example', '/post/a', 2 ),
				array( 'shop.example', '/reset/***', 1 ),
			),
			$pages,
			'Referrers without their query string, a token in the path masked.'
		);

		global $wpdb;
		$stored = '';
		foreach ( array( 'stats', 'breakdown', 'pages' ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test.
			$stored .= wp_json_encode( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', wpfair_redirect_tables()[ $table ] ) ) );
		}
		foreach ( array( '203.0.113.7', 'abc123', 'secret', 'utm' ) as $private ) {
			$this->assertStringNotContainsString( $private, $stored, 'No IP address, visitor ID or query value is stored.' );
		}
	}

	public function test_dry_run_counts_the_clicks_each_new_link_brings(): void {
		$links = $this->links();
		$this->clicks( $links );
		$batch = Importer::run( Importer::source( 'pretty-link' ), 'redirects', 0, 500, true );
		$this->assertSame( 5, $batch['hits'] );
		$items = array_column( $batch['items'], null, 'source' );
		$this->assertSame( 5, $items['/go/deal']['hits'] );
		$this->assertArrayNotHasKey( 'hits', $items['/quiet'], 'A link without clicks has no count.' );
		$this->assertArrayNotHasKey( 'hits', $items['/pixel'], 'A skipped link brings nothing.' );
		$this->assertSame( array(), $this->imported(), 'The dry run writes nothing.' );
	}

	public function test_a_second_import_counts_nothing_twice_and_undo_removes_the_statistics(): void {
		$this->clicks( $this->links() );
		$source = Importer::source( 'pretty-link' );
		Importer::run_all( $source );
		$again = Importer::run_all( $source );
		$this->assertSame( 0, $again['created'] );
		$this->assertSame( 0, $again['hits'] );
		$deal = $this->imported()['/go/deal'];
		$this->assertSame( 6, $deal['hits'] );
		$this->assertSame( 5, array_sum( array_map( 'intval', array_column( $this->stats( 'stats', $deal['id'], 'day' ), 'hits' ) ) ) );

		$this->assertSame( 2, Importer::undo( 'import:pretty-link' ) );
		foreach ( array( 'stats', 'breakdown', 'pages' ) as $table ) {
			$this->assertSame( array(), $this->stats( $table, $deal['id'], 'day' ), "Undo removes the rows of $table." );
		}
	}

	public function test_chosen_items_bring_their_clicks_but_not_those_of_another_or_a_trashed_link(): void {
		$links = $this->links();
		$this->clicks( $links );
		$source = Importer::source( 'pretty-link' );
		$items  = array(
			// Sent back from the browser with the ID of a trashed link.
			array(
				'source'  => '/go/deal',
				'target'  => 'https://partner.example/',
				'kind'    => 'short',
				'link_id' => $links['trashed'],
			),
			// The ID of a live link, but not this item's source.
			array(
				'source'  => '/other',
				'target'  => 'https://other.example/',
				'kind'    => 'short',
				'link_id' => $links['deal'],
			),
		);
		$result = Importer::items( $items, 'import:pretty-link', 0, 2, false, 2 );
		$this->assertSame( 2, $result['created'] );
		$this->assertSame( 0, $result['hits'] );
		foreach ( $this->imported() as $row ) {
			$this->assertSame( 0, $row['hits'] );
			$this->assertSame( array(), $this->stats( 'stats', $row['id'], 'day' ) );
		}
	}

	public function test_nothing_comes_along_while_statistics_are_off(): void {
		$this->clicks( $this->links() );
		update_option( 'wpfair_redirect_settings', array( 'stats' => false ) + wpfair_redirect_get_settings() );
		$source = Importer::source( 'pretty-link' );
		$this->assertSame( 0, Importer::run( $source, 'redirects', 0, 500, true )['hits'] );
		$totals = Importer::run_all( $source );
		$this->assertSame( 0, $totals['hits'] );
		$this->assertSame( 0, $this->imported()['/go/deal']['hits'] );
	}

	public function test_a_click_limit_keeps_the_clicks_it_had_left(): void {
		$links = $this->links();
		$this->clicks( $links );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test fixture.
		$wpdb->update( $wpdb->prefix . 'prli_links', array( 'uniques' => 4 ), array( 'id' => $links['deal'] ) );
		foreach ( array(
			'enable_expire' => '1',
			'expire_type'   => 'clicks',
			'expire_clicks' => '10',
		) as $key => $value ) {
			$this->insert(
				'prli_link_metas',
				array(
					array(
						'link_id'    => $links['deal'],
						'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- fixture row.
						'meta_value' => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- fixture row.
					),
				)
			);
		}
		Importer::run_all( Importer::source( 'pretty-link' ) );
		$deal = $this->imported()['/go/deal'];
		$this->assertSame( 6, $deal['hits'] );
		$this->assertSame( 12, $deal['max_hits'], '6 clicks left of 10 unique visitors, on top of the 6 imported hits.' );
	}

	public function test_referring_pages_beyond_the_limit_count_as_other(): void {
		$links = $this->links();
		$day   = gmdate( 'Y-m-d' );
		$rows  = array();
		for ( $i = 0; $i < 205; $i++ ) {
			$rows[] = $this->click( $links['quiet'], "$day 08:00:00", array( 'referer' => "https://site$i.example/" ) );
		}
		// The page with most clicks is kept, whatever its place.
		$rows[] = $this->click( $links['quiet'], "$day 09:00:00", array( 'referer' => 'https://site204.example/' ) );
		$this->insert( 'prli_clicks', $rows );
		Importer::run_all( Importer::source( 'pretty-link' ) );
		$pages = array_column( $this->stats( 'pages', $this->imported()['/quiet']['id'], 'host' ), 'hits', 'host' );
		$this->assertCount( 201, $pages );
		$this->assertSame( '2', $pages['site204.example'] );
		$this->assertSame( '5', $pages['other'] );
	}

	public function test_the_busiest_agents_and_referrers_are_read_and_the_rest_is_counted_per_day(): void {
		$links = $this->links();
		$day   = gmdate( 'Y-m-d' );
		$rows  = array();
		for ( $i = 0; $i < 1005; $i++ ) {
			$rows[] = $this->click(
				$links['quiet'],
				"$day 08:00:00",
				array(
					'browser' => self::CHROME . " Build/$i",
					'referer' => "https://site$i.example/",
					'robot'   => $i < 3 ? 1 : 0,
				)
			);
		}
		$this->insert( 'prli_clicks', $rows );
		$totals = Importer::run_all( Importer::source( 'pretty-link' ) );
		$this->assertSame( 1005, $totals['hits'] );
		$id     = $this->imported()['/quiet']['id'];
		$device = array();
		foreach ( $this->stats( 'breakdown', $id, 'dimension, value' ) as $row ) {
			$device[ $row['dimension'] ][ $row['value'] ] = (int) $row['hits'];
		}
		$this->assertSame( 1005, array_sum( $device['device'] ), 'Every click has a device type.' );
		$this->assertSame( 1005, array_sum( $device['browser'] ) );
		$this->assertSame( 3, $device['device']['bot'], 'Flagged bots stay bots, also in the tail.' );
		$this->assertSame( 5, $device['device']['unknown'] ?? 0, 'The 5 user agents beyond the 1,000 busiest are unknown.' );
		$pages = array_column( $this->stats( 'pages', $id, 'host' ), 'hits', 'host' );
		$this->assertCount( 201, $pages );
		$this->assertSame( '805', $pages['other'], 'Pages beyond 200 and referrers beyond the 1,000 busiest are other.' );
		$this->assertSame( array( array( $day, '1005', '0', '3' ) ), array_map( static fn( $row ) => array( $row['day'], $row['hits'], $row['mobile'], $row['bots'] ), $this->stats( 'stats', $id, 'day' ) ) );
	}

	/**
	 * Imports the two live links through the items of a dry run, as the dialog does.
	 *
	 * @return array<string,mixed>|WP_Error
	 */
	private function import_items() {
		$dry   = Importer::run( Importer::source( 'pretty-link' ), 'redirects', 0, 500, true );
		$items = array_values( array_filter( array_column( $dry['items'], 'item' ) ) );
		return Importer::items( $items, 'import:pretty-link', 0, count( $items ), false, count( $items ) );
	}

	/**
	 * Runs a callback with a query rewritten so it fails, without printing the database error.
	 *
	 * @param string   $start The start of the SQL to break.
	 * @param callable $run   Callback.
	 * @return mixed What the callback returns.
	 */
	private function failing( string $start, callable $run ) {
		global $wpdb;
		add_filter( 'query', static fn( string $sql ): string => str_starts_with( $sql, $start ) ? ( 'ROLLBACK' === $start ? 'SELECT 1' : 'SELECT * FROM no_such_table' ) : $sql );
		$quiet  = $wpdb->suppress_errors( true );
		$result = $run();
		$wpdb->suppress_errors( $quiet );
		remove_all_filters( 'query' );
		return $result;
	}

	public function test_a_failed_write_keeps_neither_the_link_nor_its_statistics_and_a_new_import_brings_both(): void {
		$this->clicks( $this->links() );
		$table  = wpfair_redirect_tables()['breakdown'];
		$failed = $this->failing( "INSERT INTO `$table`", fn() => $this->import_items() );
		$this->assertWPError( $failed );
		$this->assertSame( 'wpfair_redirect_history', $failed->get_error_code() );
		$this->assertArrayNotHasKey( '/go/deal', $this->imported(), 'The redirect is rolled back with its statistics.' );
		global $wpdb;
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', wpfair_redirect_tables()['stats'] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test.

		$result = $this->import_items();
		$this->assertNotWPError( $result );
		$deal = $this->imported()['/go/deal'];
		$this->assertSame( 6, $deal['hits'] );
		$this->assertSame( 5, array_sum( array_map( 'intval', array_column( $this->stats( 'stats', $deal['id'], 'day' ), 'hits' ) ) ) );
	}

	public function test_the_stale_mark_is_written_before_the_transaction_and_survives_its_rollback(): void {
		global $wpdb;
		update_option( Redirect_Store::STALE, 0 );
		$this->clicks( $this->links() );
		$order = array();
		add_filter(
			'query',
			static function ( string $sql ) use ( &$order ): string {
				if ( 'START TRANSACTION' === $sql ) {
					$order[] = 'start';
				} elseif ( preg_match( '/^(UPDATE|INSERT)\b/', $sql ) && str_contains( $sql, "'" . Redirect_Store::STALE . "'" ) ) {
					$order[] = 'mark';
				}
				return $sql;
			}
		);
		// The first history write fails, so the first transaction rolls back (#220).
		$table  = wpfair_redirect_tables()['breakdown'];
		$failed = $this->failing( "INSERT INTO `$table`", fn() => $this->import_items() );
		$this->assertWPError( $failed );
		$this->assertSame( array( 'mark', 'start' ), array_slice( $order, 0, 2 ), 'The mark is written before START TRANSACTION.' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads the stored row, not the cached option.
		$stored = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, Redirect_Store::STALE ) );
		$this->assertGreaterThan( 0, $stored, 'The rollback does not take the mark along.' );
	}

	public function test_a_failed_read_of_the_click_log_keeps_neither_the_link_nor_its_statistics(): void {
		$this->clicks( $this->links() );
		global $wpdb;
		$failed = $this->failing( 'SELECT DATE(created_at) AS day, browser', fn() => $this->import_items() );
		$this->assertWPError( $failed );
		$this->assertSame( array(), $this->imported() );
		$this->assertWPError( $this->failing( 'SELECT link_id, COUNT(*)', fn() => Importer::run( Importer::source( 'pretty-link' ), 'redirects', 0, 500, true ) ), 'A failed read in the dry run is an error too.' );
		$this->assertSame( 2, $this->import_items()['created'] );
		$this->assertSame( 6, $this->imported()['/go/deal']['hits'] );
	}

	/**
	 * The items of a dry run of the two live links, as the dialog sends them back.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function dry_items(): array {
		$dry = Importer::run( Importer::source( 'pretty-link' ), 'redirects', 0, 500, true );
		return array_values( array_filter( array_column( $dry['items'], 'item' ) ) );
	}

	public function test_an_overlapping_import_of_the_same_source_waits_for_the_lock_and_then_refuses(): void {
		global $wpdb;
		$this->clicks( $this->links() );
		$items = $this->dry_items();
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$name  = substr( $wpdb->prefix . 'wpfair_redirect_import_' . get_current_blog_id() . '_pretty-link', 0, 64 );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ), 'A second connection holds the lock.' );
		$refused = Importer::items( $items, 'import:pretty-link', 0, 2, false, 2 );
		$this->assertWPError( $refused );
		$this->assertSame( 'wpfair_redirect_import_running', $refused->get_error_code() );
		$this->assertStringContainsString( 'Pretty Links', $refused->get_error_message() );
		$this->assertSame( array(), $this->imported() );
		$other->query( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		$other->close();

		$this->assertSame( 2, Importer::items( $items, 'import:pretty-link', 0, 2, false, 2 )['created'] );
		$this->assertSame( 0, Importer::items( $items, 'import:pretty-link', 0, 2, false, 2 )['created'], 'In turn, the second import finds both present.' );
		$this->assertSame( '1', $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', $name ) ), 'The lock is released after each request.' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test.
	}

	public function test_a_failed_check_of_the_click_log_table_is_an_error_and_not_remembered(): void {
		$this->clicks( $this->links() );
		$items = $this->dry_items();
		wpfair_redirect_forget_import_tables();
		$failed = $this->failing( 'SHOW TABLES LIKE', fn() => Importer::items( $items, 'import:pretty-link', 0, 2, false, 2 ) );
		$this->assertWPError( $failed );
		$this->assertSame( 'wpfair_redirect_source_read', $failed->get_error_code() );
		$this->assertSame( array(), $this->imported(), 'No link is created without its history.' );
		$this->assertSame( 2, Importer::items( $items, 'import:pretty-link', 0, 2, false, 2 )['created'] );
		$this->assertSame( 6, $this->imported()['/go/deal']['hits'] );
	}

	public function test_without_transactional_tables_a_failed_history_deletes_its_redirect(): void {
		$this->clicks( $this->links() );
		$items                   = $this->dry_items();
		Importer::$transactional = false;
		$table                   = wpfair_redirect_tables()['breakdown'];
		// Like MyISAM: the rollback does nothing, and the breakdown cannot be written.
		$failed = $this->failing(
			'ROLLBACK',
			fn() => $this->failing( "INSERT INTO `$table`", fn() => Importer::items( $items, 'import:pretty-link', 0, 2, false, 2 ) )
		);
		$this->assertWPError( $failed );
		$this->assertSame( array(), $this->imported(), 'The redirect is deleted, as the rollback did nothing.' );
		global $wpdb;
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', wpfair_redirect_tables()['stats'] ) ), 'Its daily rows go with it.' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test.
		$this->assertSame( 2, Importer::items( $items, 'import:pretty-link', 0, 2, false, 2 )['created'] );
		$this->assertSame( 6, $this->imported()['/go/deal']['hits'] );
	}
}
