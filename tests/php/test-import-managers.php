<?php
/**
 * Import sources of standalone redirect managers: 301 Redirects – Redirect Manager and 301 Redirects by
 * WebFactory (#25), Quick Page/Post Redirect (#26), 404 to 301 (#28), Redirection by Socialdude (#29)
 * and SEO Redirection (#31).
 *
 * @package Fair\Redirect
 */

use Fair\Redirect\Error_Store;
use Fair\Redirect\Health;
use Fair\Redirect\Import\Importer;
use Fair\Redirect\Import\Source;
use Fair\Redirect\Matcher;
use Fair\Redirect\Redirect_Store;

/**
 * Tests for src/import/sources/ of #25, #26, #28, #29 and #31.
 */
class Test_Import_Managers extends WP_UnitTestCase {

	/** Fixture tables of other plugins: name without prefix => CREATE TABLE with {table}. */
	const TABLES = array(
		'redirects'             => "CREATE TABLE {table} (id mediumint(9) NOT NULL AUTO_INCREMENT, url_from varchar(1024) NOT NULL DEFAULT '', url_to varchar(1024) NOT NULL DEFAULT '', status varchar(12) NOT NULL DEFAULT '301', type varchar(12) NOT NULL DEFAULT 'url', count mediumint(9) NOT NULL DEFAULT 0, UNIQUE KEY id (id))",
		'ts_redirects'          => 'CREATE TABLE {table} (id bigint(20) PRIMARY KEY AUTO_INCREMENT, title text, section text, new_link text, old_link text)',
		'404_to_301_redirects'  => "CREATE TABLE {table} (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, source varchar(2048) NOT NULL, source_hash char(40) NOT NULL, match_type varchar(10) NOT NULL DEFAULT 'exact', target_type varchar(10) NOT NULL DEFAULT 'link', target_url varchar(2048) NOT NULL DEFAULT '', target_page_id bigint(20) unsigned DEFAULT NULL, redirect_type smallint(5) unsigned NOT NULL DEFAULT 301, is_active tinyint(3) unsigned NOT NULL DEFAULT 1, hits int(10) unsigned NOT NULL DEFAULT 0, last_hit_at datetime DEFAULT NULL, notes text, modified_by bigint(20) unsigned DEFAULT NULL, query_handling varchar(10) NOT NULL DEFAULT 'ignore', created_at datetime NOT NULL, updated_at datetime NOT NULL, PRIMARY KEY (id))",
		'404_to_301_logs'       => "CREATE TABLE {table} (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, url varchar(2048) NOT NULL, url_hash char(40) NOT NULL, ref varchar(2048) NOT NULL DEFAULT '', ip varbinary(16) NOT NULL DEFAULT '', ua varchar(512) NOT NULL DEFAULT '', method varchar(10) NOT NULL DEFAULT 'GET', hits int(10) unsigned NOT NULL DEFAULT 1, redirect_id bigint(20) unsigned DEFAULT NULL, status tinyint(3) unsigned NOT NULL DEFAULT 0, override_redirect tinyint(3) unsigned NOT NULL DEFAULT 0, override_email tinyint(3) unsigned NOT NULL DEFAULT 0, created_at datetime NOT NULL, updated_at datetime NOT NULL, PRIMARY KEY (id))",
		'404_to_301'            => 'CREATE TABLE {table} (id bigint(20) NOT NULL AUTO_INCREMENT, date datetime NOT NULL, url varchar(512) NOT NULL, ref varchar(512), ip varchar(40), ua varchar(512), redirect varchar(512), options longtext, PRIMARY KEY (id))',
		'irrp_redirections'     => "CREATE TABLE {table} (`id` int NOT NULL AUTO_INCREMENT, `from` varchar(250) DEFAULT NULL, `match` varchar(250) DEFAULT NULL, `to` varchar(250) NOT NULL, `status` tinyint(1) DEFAULT 1, `timestamp` bigint(11) NOT NULL, `type` varchar(25) DEFAULT 'redirection', PRIMARY KEY (`id`))",
		'irrp_redirectionmeta'  => 'CREATE TABLE {table} (`meta_id` int NOT NULL AUTO_INCREMENT, `redirect_id` int NOT NULL, `meta_key` varchar(250) NOT NULL, `meta_value` text DEFAULT NULL, PRIMARY KEY (`meta_id`))',
		'irrp_redirection_logs' => 'CREATE TABLE {table} (`id` int NOT NULL AUTO_INCREMENT, `redirect_id` int NOT NULL, `request_url` text NOT NULL, `response_url` text NOT NULL, `request_date` datetime NOT NULL, `request_timestamp` int NOT NULL, `request_code` smallint(6) NOT NULL, `response_code` smallint(6) NOT NULL, `log_code` varchar(100) NOT NULL, `count` int DEFAULT 1, `extras` longtext DEFAULT NULL, PRIMARY KEY (`id`))',
		'WP_SEO_Redirection'    => "CREATE TABLE {table} (`ID` int(11) unsigned NOT NULL AUTO_INCREMENT, `enabled` int(1) NOT NULL DEFAULT '1', `redirect_from` varchar(191) NOT NULL, `redirect_from_type` varchar(255) NOT NULL, `redirect_from_folder_settings` int(1) NOT NULL, `redirect_from_subfolders` int(1) NOT NULL DEFAULT '1', `redirect_to` varchar(255) NOT NULL, `redirect_to_type` varchar(255) NOT NULL, `redirect_to_folder_settings` int(1) NOT NULL DEFAULT '1', `regex` varchar(255) NOT NULL, `redirect_type` varchar(255) NOT NULL, `url_type` int(2) NOT NULL DEFAULT 1, `postID` int(11) unsigned DEFAULT NULL, `import_flag` tinyint(1) NOT NULL DEFAULT 0, `hits` int(11) unsigned NOT NULL DEFAULT 0, `access_date` datetime DEFAULT NULL, PRIMARY KEY (`ID`), UNIQUE KEY `redirect_from` (`redirect_from`))",
		'WP_SEO_404_links'      => 'CREATE TABLE {table} (`ID` int(11) unsigned NOT NULL AUTO_INCREMENT, `ctime` datetime NOT NULL, `link` varchar(255) NOT NULL, `referrer` varchar(255) NOT NULL, `ip` varchar(20) NOT NULL, `country` varchar(100) NOT NULL, `os` varchar(20) NOT NULL, `browser` varchar(20) NOT NULL, PRIMARY KEY (`ID`), UNIQUE KEY `link` (`link`))',
	);

	/**
	 * Creates the fixture tables once, outside the per-test transaction (see Test_Import).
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
		Source::forget_tables();
	}

	/**
	 * Inserts rows into a fixture table.
	 *
	 * @param string                         $name Table name without prefix.
	 * @param array<int,array<string,mixed>> $rows Rows.
	 * @return int[] IDs.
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
	 * Imported redirects keyed by source.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function imported(): array {
		return array_column( Redirect_Store::query(), null, 'source' );
	}

	/**
	 * Where a URL is redirected to now, or null.
	 *
	 * @param string $uri Request URI.
	 */
	private function target_of( string $uri ): ?string {
		$match = Matcher::find( $uri, Health::visitor( array( 'not_found' => false ) ) );
		return $match ? $match['url'] : null;
	}

	public function test_sources_are_registered(): void {
		$sources = Importer::sources();
		foreach ( array( 'eps-301-redirects', '301-redirects', 'quick-pagepost-redirect', '404-to-301', 'redirect-redirection', 'seo-redirection' ) as $id ) {
			$this->assertArrayHasKey( $id, $sources );
		}
		$this->assertTrue( $sources['eps-301-redirects']->drops_data() );
		$this->assertTrue( $sources['301-redirects']->drops_data() );
		$this->assertTrue( $sources['404-to-301']->drops_data() );
		$this->assertTrue( $sources['redirect-redirection']->drops_data() );
		$this->assertFalse( $sources['seo-redirection']->drops_data() );
		$this->assertFalse( $sources['quick-pagepost-redirect']->drops_data() );
	}

	public function test_nothing_is_detected_while_the_tables_are_empty(): void {
		foreach ( array( 'eps-301-redirects', '301-redirects', 'quick-pagepost-redirect', '404-to-301', 'redirect-redirection', 'seo-redirection' ) as $id ) {
			$source = Importer::source( $id );
			$this->assertSame( 0, $source->detect(), $id );
			$this->assertSame( 0, $source->detect_404(), $id );
		}
	}

	public function test_eps_301_redirects_from_the_table_and_the_404_option(): void {
		$post = self::factory()->post->create();
		$this->insert(
			'redirects',
			array(
				array(
					'url_from' => 'old-page/',
					'url_to'   => '/new-page',
				),
				array(
					'url_from' => 'caf%C3%A9',
					'url_to'   => 'https://example.com/x?a=1&#038;b=2',
					'status'   => '302',
				),
				array(
					'url_from' => 'off',
					'url_to'   => '/x',
					'status'   => 'inactive',
				),
				array(
					'url_from' => 'to-post',
					'url_to'   => (string) $post,
					'type'     => 'post',
				),
				array(
					'url_from' => 'numeric-url',
					'url_to'   => (string) $post,
				),
				array(
					'url_from' => 'broken-post',
					'url_to'   => 'abc',
					'type'     => 'post',
				),
				array(
					'url_from' => 'marker',
					'status'   => '404',
				),
			)
		);
		$now = current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- the plugin stores this form.
		update_option(
			'eps_redirects_404_log',
			array(
				array(
					'timestamp'  => $now,
					'url'        => '/missing',
					'user_agent' => 'Firefox',
				),
				array(
					'timestamp'  => $now - 3600,
					'url'        => '/missing',
					'user_agent' => 'Firefox',
				),
				array(
					'timestamp'  => $now,
					'url'        => '/other?x=1',
					'user_agent' => 'Safari',
				),
			)
		);

		$source = Importer::source( 'eps-301-redirects' );
		$this->assertSame( 6, $source->detect(), 'The 404 marker row is no redirect.' );
		$this->assertSame( 2, $source->detect_404() );
		$totals = Importer::run_all( $source );
		$this->assertSame( 5, $totals['created'] );
		$this->assertSame( 1, $totals['skipped'] );
		$this->assertSame( 2, $totals['errors'] );

		$rows = $this->imported();
		$this->assertTrue( $rows['/old-page/']['ignore_case'] );
		$this->assertTrue( $rows['/old-page/']['ignore_slash'] );
		$this->assertSame( 'exact', $rows['/old-page/']['query_mode'] );
		$this->assertSame( 302, $rows['/café']['status_code'] );
		$this->assertSame( 'https://example.com/x?a=1&b=2', $rows['/café']['target'] );
		$this->assertFalse( $rows['/off']['enabled'] );
		$this->assertSame( 'post', $rows['/to-post']['target_type'] );
		$this->assertSame( $post, $rows['/numeric-url']['target_id'] );

		$errors = array_column( Error_Store::query(), null, 'url' );
		$this->assertSame( 2, $errors['/missing']['hits'] );
		$this->assertSame( get_gmt_from_date( gmdate( 'Y-m-d H:i:s', $now - 3600 ) ), $errors['/missing']['first_seen'] );
		$this->assertArrayHasKey( '/other?x=1', $errors );
	}

	public function test_eps_301_redirects_ignores_the_old_option_once_the_table_exists(): void {
		$source = new Fair\Redirect\Import\Sources\Eps_301_Redirects();
		$this->assertSame( 0, $source->detect() );
		update_option( 'eps_redirects', array( 'legacy/' => '/new%20page' ) );
		$this->assertSame( 0, $source->detect(), 'The table exists with the plugin columns, so the old option is stale.' );
	}

	public function test_301_redirects_by_webfactory(): void {
		$this->insert(
			'ts_redirects',
			array(
				array(
					'title'    => 'Old offer',
					'section'  => 'Shop',
					'old_link' => home_url( '/Offer/' ),
					'new_link' => home_url( '/shop/' ),
				),
				array(
					'title'    => '',
					'section'  => '',
					'old_link' => '/page?id=5',
					'new_link' => 'https://example.com/',
				),
			)
		);
		update_option(
			'301_redirects_404_log',
			array(
				array(
					'timestamp'  => current_time( 'timestamp' ), // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- the plugin stores this form.
					'url'        => '/lost',
					'user_agent' => 'Windows Chrome',
				),
			)
		);
		$source = Importer::source( '301-redirects' );
		$this->assertSame( 2, $source->detect() );
		$this->assertSame( 1, $source->detect_404() );
		$totals = Importer::run_all( $source );
		$this->assertSame( 2, $totals['created'] );
		$this->assertSame( 1, $totals['errors'] );

		$rows = $this->imported();
		$this->assertSame( 'Old offer', $rows['/Offer/']['note'] );
		$this->assertSame( 'Shop', $rows['/Offer/']['group_name'] );
		$this->assertSame( '/shop/', $rows['/Offer/']['target'] );
		$this->assertFalse( $rows['/Offer/']['ignore_case'] );
		$this->assertFalse( $rows['/Offer/']['ignore_slash'] );
		$this->assertSame( 301, $rows['/page?id=5']['status_code'] );
		$this->assertSame( 'exact', $rows['/page?id=5']['query_mode'] );
	}

	public function test_quick_pagepost_redirect_from_option_and_post_meta(): void {
		$this->set_permalink_structure( '/%postname%/' );
		update_option(
			'quickppr_redirects',
			array(
				'/old-page/'                      => '/new-page/',
				home_url( '/full/?a=1&#038;b=2' ) => 'https://example.com/',
				'/empty/'                         => '',
			)
		);
		update_option( 'ppr_override-casesensitive', '1' );

		$add       = static function ( array $meta, string $status = 'publish' ): int {
			$id = self::factory()->post->create(
				array(
					'post_status' => $status,
					'post_title'  => 'Post ' . $status,
				)
			);
			foreach ( $meta as $key => $value ) {
				update_post_meta( $id, $key, $value );
			}
			return $id;
		};
		$target    = self::factory()->post->create();
		$published = $add(
			array(
				'_pprredirect_url'    => '/landing',
				'_pprredirect_active' => '1',
			)
		);
		$to_post   = $add(
			array(
				'_pprredirect_url'    => (string) $target,
				'_pprredirect_active' => '1',
				'_pprredirect_type'   => '307',
			)
		);
		$inactive  = $add(
			array(
				'_pprredirect_url'  => 'www.example.com/away',
				'_pprredirect_type' => '301',
			)
		);
		$add(
			array(
				'_pprredirect_url'    => '/x',
				'_pprredirect_active' => '1',
				'_pprredirect_type'   => 'meta',
			)
		);
		$add(
			array(
				'_pprredirect_url'    => '/draft-target',
				'_pprredirect_active' => '1',
			),
			'draft'
		);
		$add( array( '_pprredirect_url' => '/trashed' ), 'trash' );

		$source = Importer::source( 'quick-pagepost-redirect' );
		$this->assertSame( 8, $source->detect(), 'Three Quick Redirects and five posts outside the trash.' );
		$dry = Importer::run( $source, 'redirects', 0, 2, true );
		$this->assertFalse( $dry['done'] );
		$totals = Importer::run_all( $source );
		$this->assertSame( 6, $totals['created'] );
		$this->assertSame( 2, $totals['skipped'] );

		$rows = $this->imported();
		$this->assertSame( 301, $rows['/old-page/']['status_code'] );
		$this->assertFalse( $rows['/old-page/']['ignore_case'], 'The plugin was set to case-sensitive.' );
		$this->assertSame( 'pass', $rows['/old-page/']['query_mode'] );
		$this->assertSame( 'exact', $rows['/full/?a=1&b=2']['query_mode'] );
		$this->assertSame( '/', $rows['/empty/']['target'] );

		$path = static fn( int $id ): string => Redirect_Store::clean_source( get_permalink( $id ) );
		$this->assertSame( 302, $rows[ $path( $published ) ]['status_code'], 'No type means 302 at runtime.' );
		$this->assertSame( '/landing', $rows[ $path( $published ) ]['target'] );
		$this->assertStringContainsString( (string) $published, $rows[ $path( $published ) ]['note'] );
		$this->assertSame( 'post', $rows[ $path( $to_post ) ]['target_type'] );
		$this->assertSame( 307, $rows[ $path( $to_post ) ]['status_code'] );
		$this->assertFalse( $rows[ $path( $inactive ) ]['enabled'] );
		$this->assertSame( 'http://www.example.com/away', $rows[ $path( $inactive ) ]['target'] );

		update_option( 'ppr_override-active', '1' );
		$this->assertStringContainsString( 'imported turned off', $source->notes() );
	}

	public function test_404_to_301_version_4(): void {
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$row  = static fn( array $data ): array => $data + array(
			'source_hash' => sha1( $data['source'] ),
			'created_at'  => '2026-10-01 10:00:00',
			'updated_at'  => '2026-10-01 10:00:00',
		);
		$this->insert(
			'404_to_301_redirects',
			array(
				$row(
					array(
						'source'     => '/plain?utm=x',
						'target_url' => '/target',
						'notes'      => 'Note',
					)
				),
				$row(
					array(
						'source'         => '/keep?id=1',
						'target_url'     => '/target',
						'query_handling' => 'require',
					)
				),
				$row(
					array(
						'source'         => '/pass',
						'target_url'     => '/target',
						'query_handling' => 'preserve',
						'is_active'      => 0,
					)
				),
				$row(
					array(
						'source'        => '/blog/',
						'match_type'    => 'prefix',
						'target_url'    => '/news',
						'redirect_type' => 302,
					)
				),
				$row(
					array(
						'source'     => '#^/p/(\d+)$#i',
						'match_type' => 'regex',
						'target_url' => '/post/$1',
					)
				),
				$row(
					array(
						'source'     => '^/q/(\d+)',
						'match_type' => 'regex',
						'target_url' => '/r/${1}',
					)
				),
				$row(
					array(
						'source'     => '^/broken/(',
						'match_type' => 'regex',
						'target_url' => '/x',
					)
				),
				$row(
					array(
						'source'        => '/gone',
						'target_type'   => 'none',
						'redirect_type' => 410,
					)
				),
				$row(
					array(
						'source'         => '/about-us',
						'target_type'    => 'page',
						'target_page_id' => $page,
					)
				),
				$row(
					array(
						'source'      => '/nothing',
						'target_type' => 'none',
					)
				),
			)
		);
		$this->insert(
			'404_to_301_logs',
			array(
				array(
					'url'        => '/missing',
					'url_hash'   => sha1( '/missing' ),
					'ref'        => 'https://example.com/',
					'hits'       => 7,
					'created_at' => '2026-09-01 08:00:00',
					'updated_at' => '2026-10-01 08:00:00',
				),
			)
		);
		$this->insert(
			'404_to_301',
			array(
				array(
					'date'     => '2026-08-01 10:00:00',
					'url'      => '/old-log',
					'ref'      => 'N/A',
					'redirect' => '/somewhere',
				),
				array(
					'date' => '2026-08-02 10:00:00',
					'url'  => '/old-log',
					'ref'  => 'N/A',
				),
			)
		);

		$source = Importer::source( '404-to-301' );
		$this->assertSame( 10, $source->detect(), 'Version 3 redirects were copied into version 4.' );
		$this->assertSame( 2, $source->detect_404() );
		$totals = Importer::run_all( $source );
		$this->assertSame( 8, $totals['created'] );
		$this->assertSame( 2, $totals['skipped'] );
		$this->assertSame( 2, $totals['errors'] );

		$rows = $this->imported();
		$this->assertSame( 'ignore', $rows['/plain']['query_mode'] );
		$this->assertSame( 'Note', $rows['/plain']['note'] );
		$this->assertSame( 'exact', $rows['/keep?id=1']['query_mode'] );
		$this->assertSame( 'pass', $rows['/pass']['query_mode'] );
		$this->assertFalse( $rows['/pass']['enabled'] );
		$this->assertSame( 'wildcard', $rows['/blog*']['match_type'] );
		$this->assertSame( 302, $rows['/blog*']['status_code'] );
		$this->assertSame( '^/p/(\d+)$', $rows['^/p/(\d+)$']['source'] );
		$this->assertTrue( $rows['^/p/(\d+)$']['ignore_case'] );
		$this->assertFalse( $rows['^/q/(\d+)']['ignore_case'] );
		$this->assertSame( '/r/$1', $rows['^/q/(\d+)']['target'] );
		$this->assertSame( 410, $rows['/gone']['status_code'] );
		$this->assertSame( $page, $rows['/about-us']['target_id'] );

		$this->assertSame( home_url( '/news' ), $this->target_of( '/blog/2024/post' ) );
		$this->assertSame( home_url( '/post/12' ), $this->target_of( '/P/12' ) );

		$errors = array_column( Error_Store::query(), null, 'url' );
		$this->assertSame( 7, $errors['/missing']['hits'] );
		$this->assertSame( '2026-09-01 08:00:00', $errors['/missing']['first_seen'] );
		$this->assertSame( 2, $errors['/old-log']['hits'] );
		$this->assertSame( '', $errors['/old-log']['referrer'] );
	}

	public function test_404_to_301_version_3_rows(): void {
		$source = new Fair\Redirect\Import\Sources\Redirect_404_To_301();
		$item   = $source->map_legacy(
			array(
				'url'      => '/old',
				'redirect' => '/new',
				'options'  => 'a:1:{s:4:"type";s:3:"302";}',
			)
		);
		$this->assertSame( 302, $item['status_code'] );
		$this->assertSame( '/new', $item['target'] );
		$object = $source->map_legacy(
			array(
				'url'      => '/old',
				'redirect' => '/new',
				'options'  => 'O:8:"stdClass":0:{}',
			)
		);
		$this->assertSame( 301, $object['status_code'], 'Objects are never instantiated.' );
	}

	public function test_redirect_redirection_with_meta_and_rules(): void {
		$home = home_url();
		$ids  = $this->insert(
			'irrp_redirections',
			array(
				array(
					'from'      => $home . '/old?lang=de',
					'match'     => '/old',
					'to'        => $home . '/new',
					'timestamp' => 1,
				),
				array(
					'from'      => $home . '/off',
					'match'     => '/off',
					'to'        => 'https://example.com/',
					'status'    => 0,
					'timestamp' => 1,
				),
				array(
					'from'      => $home . '/not-modified',
					'match'     => '/not-modified',
					'to'        => $home . '/x',
					'timestamp' => 1,
				),
				array(
					'from'      => '',
					'match'     => '',
					'to'        => $home . '/y',
					'timestamp' => 1,
					'type'      => 'redirection_rule',
				),
				array(
					'from'      => $home . '/members',
					'match'     => '/members',
					'to'        => $home . '/login',
					'timestamp' => 1,
				),
				array(
					'from'      => $home . '/by-ip',
					'match'     => '/by-ip',
					'to'        => $home . '/z',
					'timestamp' => 1,
				),
			)
		);
		// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- fixture in the plugin's format.
		$meta = array(
			$ids[0] => array(
				'ignore_case'       => '1',
				'ignore_parameters' => '',
				'redirect_code'     => '302',
			),
			$ids[1] => array(
				'ignore_parameters'  => '1',
				'pass_on_parameters' => '1',
			),
			$ids[2] => array( 'redirect_code' => '304' ),
			$ids[4] => array(
				'ignore_parameters'         => '1',
				'inclusion_exclusion_rules' => '1',
				'redirect_options'          => 'are_case',
				'rules_group1'              => serialize(
					array(
						'enabled'    => '1',
						'login_info' => 'logged_in',
					)
				),
				'rules_group2'              => serialize(
					array(
						'enabled'   => '1',
						'role'      => 'does_not_have',
						'role_name' => 'subscriber',
					)
				),
				'rules_group6'              => serialize(
					array(
						'enabled' => '',
						'ip'      => 'matches',
					)
				),
			),
			$ids[5] => array(
				'inclusion_exclusion_rules' => '1',
				'redirect_options'          => 'are_case',
				'rules_group6'              => serialize(
					array(
						'enabled'  => '1',
						'ip'       => 'matches',
						'ip_value' => '127.0.0.1',
					)
				),
			),
		);
		// phpcs:enable
		foreach ( $meta as $id => $values ) {
			foreach ( $values as $key => $value ) {
				$this->insert(
					'irrp_redirectionmeta',
					array(
						array(
							'redirect_id' => $id,
							'meta_key'    => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- another plugin's table.
							'meta_value'  => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- another plugin's table.
						),
					)
				);
			}
		}
		$log = array(
			'redirect_id'   => 0,
			'response_url'  => '404',
			'request_code'  => 404,
			'response_code' => 404,
			'log_code'      => 'is_404_no_redirect',
		);
		$this->insert(
			'irrp_redirection_logs',
			array(
				$log + array(
					'request_url'       => $home . '/missing/',
					'request_date'      => '2026-10-01 12:00:00',
					'request_timestamp' => strtotime( '2026-10-02 12:00:00 UTC' ),
					'count'             => 3,
				),
				array(
					'request_url'       => $home . '/fixed/',
					'request_date'      => '2026-10-01 12:00:00',
					'request_timestamp' => 1,
					'log_code'          => 'is_not_404_redirect',
				) + $log,
			)
		);

		$source = Importer::source( 'redirect-redirection' );
		$this->assertSame( 6, $source->detect() );
		$this->assertSame( 1, $source->detect_404() );
		$totals = Importer::run_all( $source );
		$this->assertSame( 3, $totals['created'] );
		$this->assertSame( 3, $totals['skipped'] );
		$this->assertSame( 1, $totals['errors'] );

		$rows = $this->imported();
		$this->assertSame( 302, $rows['/old?lang=de']['status_code'] );
		$this->assertSame( 'exact', $rows['/old?lang=de']['query_mode'] );
		$this->assertTrue( $rows['/old?lang=de']['ignore_case'] );
		$this->assertSame( '/new', $rows['/old?lang=de']['target'] );
		$this->assertFalse( $rows['/off']['enabled'] );
		$this->assertSame( 'pass', $rows['/off']['query_mode'] );
		$this->assertFalse( $rows['/off']['ignore_case'] );
		$this->assertSame( 301, $rows['/off']['status_code'] );
		$this->assertSame( array( 'login', 'role' ), array_column( $rows['/members']['conditions'], 'type' ) );
		$this->assertSame( 'not', $rows['/members']['conditions'][1]['operator'] );
		$this->assertSame( 'ignore', $rows['/members']['query_mode'] );

		$error = Error_Store::query()[0];
		$this->assertSame( '/missing/', $error['url'] );
		$this->assertSame( 3, $error['hits'] );
		$this->assertSame( '2026-10-02 12:00:00', $error['last_seen'] );
	}

	public function test_seo_redirection_pages_folders_and_mysql_regex(): void {
		$base = array(
			'enabled'                       => 1,
			'redirect_from_folder_settings' => 0,
			'redirect_from_subfolders'      => 1,
			'redirect_to_type'              => 'Page',
			'redirect_to_folder_settings'   => 1,
			'regex'                         => '',
			'redirect_type'                 => '301',
		);
		$this->insert(
			'WP_SEO_Redirection',
			array(
				array(
					'redirect_from'      => '/old-page/',
					'redirect_from_type' => 'Page',
					'redirect_to'        => '/new-page/',
				) + $base,
				array(
					'redirect_from'                 => '/old/',
					'redirect_from_type'            => 'Folder',
					'redirect_from_folder_settings' => 2,
					'redirect_from_subfolders'      => 0,
					'redirect_to'                   => '/new/',
					'redirect_to_type'              => 'Folder',
					'redirect_to_folder_settings'   => 2,
					'regex'                         => '^\/old\/.*',
				) + $base,
				array(
					'redirect_from'                 => '/flat/',
					'redirect_from_type'            => 'Folder',
					'redirect_from_folder_settings' => 3,
					'redirect_from_subfolders'      => 1,
					'redirect_to'                   => '/home/',
					'regex'                         => '^\/flat\/[^/]+$',
				) + $base,
				array(
					'redirect_from'      => '^/item-[0-9]+$',
					'redirect_from_type' => 'Regex',
					'redirect_to'        => '/items/',
					'regex'              => '^/item-[0-9]+$',
					'redirect_type'      => '307',
					'enabled'            => 0,
				) + $base,
				array(
					'redirect_from'      => '^/a[[.hyphen.]]b',
					'redirect_from_type' => 'Regex',
					'redirect_to'        => '/x/',
					'regex'              => '^/a[[.hyphen.]]b',
				) + $base,
				array(
					'redirect_from'      => '/gone/',
					'redirect_from_type' => 'Page',
					'redirect_to'        => '/x/',
					'redirect_type'      => '410',
				) + $base,
			)
		);
		$this->insert(
			'WP_SEO_404_links',
			array(
				array(
					'ctime'    => '2026-10-01 09:00:00',
					'link'     => '/broken-link',
					'referrer' => 'https://example.com/',
					'ip'       => '',
					'country'  => '',
					'os'       => '',
					'browser'  => '',
				),
			)
		);

		$source = Importer::source( 'seo-redirection' );
		$this->assertSame( 6, $source->detect() );
		$this->assertSame( 1, $source->detect_404() );
		$totals = Importer::run_all( $source );
		$this->assertSame( 4, $totals['created'] );
		$this->assertSame( 2, $totals['skipped'] );
		$this->assertSame( 1, $totals['errors'] );

		$rows = $this->imported();
		$this->assertSame( 'exact', $rows['/old-page/']['match_type'] );
		$this->assertTrue( $rows['/old-page/']['ignore_case'] );
		$this->assertSame( 'regex', $rows['^/item-[0-9]+$']['match_type'] );
		$this->assertSame( 307, $rows['^/item-[0-9]+$']['status_code'] );
		$this->assertFalse( $rows['^/item-[0-9]+$']['enabled'] );

		$this->assertSame( home_url( '/new/a/b' ), $this->target_of( '/old/a/b' ) );
		$this->assertSame( home_url( '/new/' ), $this->target_of( '/old' ) );
		$this->assertNull( $this->target_of( '/older' ) );
		$this->assertSame( home_url( '/home/' ), $this->target_of( '/flat/one/' ) );
		$this->assertNull( $this->target_of( '/flat/one/two' ) );
		$this->assertNull( $this->target_of( '/flat/' ), 'Setting 3 is only what is inside the folder.' );

		$error = Error_Store::query()[0];
		$this->assertSame( '/broken-link', $error['url'] );
		$this->assertSame( 'https://example.com/', $error['referrer'] );
	}
}
