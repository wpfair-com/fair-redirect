<?php
/**
 * Import sources of #34, #36 and #37: The SEO Framework, Page Links To, Simple Post Redirect (per post),
 * SmartCrawl, 404 Solution, Squirrly SEO (tables), All 404 Redirect to Homepage and Link Juice Keeper (404
 * log only), with fixtures in the form each plugin stores its data.
 *
 * @package Fair\Redirect
 */

use Fair\Redirect\Error_Store;
use Fair\Redirect\Import\Importer;
use Fair\Redirect\Import\Source;
use Fair\Redirect\Redirect_Store;

/**
 * Tests for the further import sources.
 */
class Test_Import_Misc extends WP_UnitTestCase {

	/** Fixture tables of other plugins: name without prefix => CREATE TABLE with {table}. */
	const TABLES = array(
		'smartcrawl_redirects'       => "CREATE TABLE {table} (id bigint unsigned NOT NULL AUTO_INCREMENT, title varchar(200) NOT NULL DEFAULT '', source varchar(500) NOT NULL DEFAULT '', path varchar(500) NOT NULL DEFAULT '', destination varchar(200) NOT NULL DEFAULT '', type smallint NOT NULL DEFAULT 0, options varchar(500) NOT NULL DEFAULT '', rules varchar(500) NOT NULL DEFAULT '', PRIMARY KEY (id))",
		'abj404_redirects'           => 'CREATE TABLE {table} (id bigint NOT NULL AUTO_INCREMENT, url varchar(2048) NOT NULL, status bigint NOT NULL, type bigint NOT NULL, final_dest varchar(2048) NOT NULL, code bigint NOT NULL, disabled int NOT NULL DEFAULT 0, timestamp bigint NOT NULL DEFAULT 0, score decimal(5,2) DEFAULT NULL, start_ts bigint DEFAULT NULL, end_ts bigint DEFAULT NULL, PRIMARY KEY (id))',
		'abj404_redirect_conditions' => "CREATE TABLE {table} (id bigint NOT NULL AUTO_INCREMENT, redirect_id bigint NOT NULL, logic varchar(3) NOT NULL DEFAULT 'AND', condition_type varchar(32) NOT NULL, operator varchar(16) NOT NULL DEFAULT 'equals', value varchar(1024) NOT NULL, sort_order int NOT NULL DEFAULT 0, PRIMARY KEY (id))",
		'abj404_logsv2'              => "CREATE TABLE {table} (id bigint NOT NULL AUTO_INCREMENT, timestamp bigint NOT NULL, user_ip varchar(512) NOT NULL DEFAULT '', referrer varchar(512) DEFAULT NULL, requested_url varchar(2048) NOT NULL, dest_url varchar(512) NOT NULL, PRIMARY KEY (id))",
		'qss'                        => 'CREATE TABLE {table} (id bigint unsigned NOT NULL AUTO_INCREMENT, blog_id int NOT NULL, post varchar(255) NOT NULL, URL varchar(255) NOT NULL, url_hash varchar(32) NOT NULL, seo text NOT NULL, date_time datetime NOT NULL, PRIMARY KEY (id), UNIQUE KEY url_hash (url_hash))',
		'redirects_404'              => 'CREATE TABLE {table} (id bigint unsigned NOT NULL AUTO_INCREMENT, url text NOT NULL, ip_address varchar(45) NULL, referrer text NULL, count int NOT NULL DEFAULT 1, last_redirected datetime NOT NULL, created_at timestamp DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (id))',
		'link_juice_keeper'          => "CREATE TABLE {table} (id bigint NOT NULL AUTO_INCREMENT, date datetime NOT NULL, url varchar(512) NOT NULL, ref varchar(512) NOT NULL DEFAULT '', ip varchar(40) NOT NULL DEFAULT '', ua varchar(512) NOT NULL DEFAULT '', status bigint NOT NULL DEFAULT 1, PRIMARY KEY (id))",
	);

	/** IDs of the sources this class covers. */
	const SOURCES = array( 'the-seo-framework', 'page-links-to', 'simple-post-redirect', 'smartcrawl', '404-solution', 'squirrly-seo', 'all-404-redirect-to-homepage', 'link-juice-keeper' );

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
		$this->set_permalink_structure( '/%postname%/' );
		Redirect_Store::rebuild();
		Source::forget_tables();
	}

	/**
	 * Inserts rows into a fixture table.
	 *
	 * @param string                         $name Table name without prefix.
	 * @param array<int,array<string,mixed>> $rows Rows.
	 * @return int[] Inserted IDs.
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
	 * A post with meta.
	 *
	 * @param array<string,mixed>  $args Post fields.
	 * @param array<string,string> $meta Meta.
	 */
	private function post( array $args, array $meta ): int {
		$id = self::factory()->post->create( $args );
		foreach ( $meta as $key => $value ) {
			update_post_meta( $id, $key, $value );
		}
		return $id;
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
	 * Imported 404 entries keyed by URL.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function errors(): array {
		return array_column( Error_Store::query(), null, 'url' );
	}

	public function test_sources_are_registered_and_find_nothing_on_a_clean_site(): void {
		$sources = Importer::sources();
		foreach ( self::SOURCES as $id ) {
			$this->assertArrayHasKey( $id, $sources );
			$this->assertSame( 0, $sources[ $id ]->detect(), $id );
			$this->assertSame( 0, $sources[ $id ]->detect_404(), $id );
		}
	}

	public function test_the_seo_framework_imports_posts_terms_authors_and_the_homepage(): void {
		create_initial_taxonomies(); // Category links with the pretty permalinks of set_up().
		$this->post(
			array(
				'post_name'  => 'tsf-post',
				'post_title' => 'TSF post',
			),
			array( 'redirect' => '/target-a' )
		);
		$this->post(
			array(
				'post_title'  => 'TSF Draft',
				'post_status' => 'draft',
			),
			array( 'redirect' => 'https://example.com/draft' )
		);
		$this->post(
			array(
				'post_name'   => 'tsf-trash',
				'post_status' => 'trash',
			),
			array( 'redirect' => '/x' )
		);
		$term = self::factory()->category->create( array( 'slug' => 'news' ) );
		update_term_meta( $term, 'autodescription-term-settings', array( 'redirect' => 'https://example.com/news' ) );
		$empty = self::factory()->category->create( array( 'slug' => 'empty' ) );
		update_term_meta(
			$empty,
			'autodescription-term-settings',
			array(
				'redirect' => '',
				'noindex'  => 1,
			)
		);
		$user = self::factory()->user->create( array( 'user_nicename' => 'jane' ) );
		update_user_meta( $user, 'autodescription-user-settings', array( 'redirect' => '/about' ) );
		update_option(
			'autodescription-site-settings',
			array(
				'homepage_redirect' => 'https://example.com/',
				'pta'               => array(
					'fair_missing' => array( 'redirect' => '/x' ),
					'fair_empty'   => array( 'redirect' => '' ),
				),
			)
		);

		$source = Importer::source( 'the-seo-framework' );
		$this->assertSame( 7, $source->detect(), 'Homepage, one archive, one term, one author, three posts.' );
		// Small batches cross the boundaries between homepage, terms, authors and posts.
		$offset  = 0;
		$created = 0;
		$skipped = 0;
		do {
			$batch    = Importer::run( $source, 'redirects', $offset, 2 );
			$offset   = $batch['next'];
			$created += $batch['created'];
			$skipped += $batch['skipped'];
		} while ( ! $batch['done'] );
		$this->assertSame( 5, $created );
		$this->assertSame( 2, $skipped, 'The unregistered archive and the trashed post.' );

		$rows = $this->imported();
		$this->assertSame( 'https://example.com/', $rows['/']['target'] );
		$this->assertSame( '/target-a', $rows['/tsf-post/']['target'] );
		$this->assertSame( 301, $rows['/tsf-post/']['status_code'] );
		$this->assertSame( 'ignore', $rows['/tsf-post/']['query_mode'] );
		$this->assertTrue( $rows['/tsf-post/']['enabled'] );
		$this->assertStringContainsString( 'TSF post', $rows['/tsf-post/']['note'] );
		$this->assertFalse( $rows['/tsf-draft/']['enabled'], 'A draft redirected nothing; its future address comes in turned off.' );
		$this->assertSame( 'https://example.com/news', $rows['/category/news/']['target'] );
		$this->assertSame( '/about', $rows['/author/jane/']['target'] );
		$this->assertSame( 'import:the-seo-framework', $rows['/author/jane/']['origin'] );
	}

	public function test_page_links_to_and_simple_post_redirect_use_the_post_address(): void {
		$this->post(
			array( 'post_name' => 'linked' ),
			array(
				'_links_to'        => 'www.example.com/x?a=1&#038;b=2',
				'_links_to_target' => '_blank',
			)
		);
		$this->post(
			array( 'post_name' => 'moved' ),
			array( 'me_spr_post_redirect' => 'https://example.com/moved' )
		);
		$this->post(
			array(
				'post_title'  => 'Later',
				'post_status' => 'pending',
			),
			array( 'me_spr_post_redirect' => '/elsewhere' )
		);

		$links = Importer::source( 'page-links-to' );
		$this->assertSame( 1, $links->detect() );
		$this->assertSame( 1, Importer::run_all( $links )['created'] );
		$simple = Importer::source( 'simple-post-redirect' );
		$this->assertSame( 2, $simple->detect() );
		$this->assertSame( 2, Importer::run_all( $simple )['created'] );

		$rows = $this->imported();
		$this->assertSame( 'http://www.example.com/x?a=1&b=2', $rows['/linked/']['target'] );
		$this->assertSame( 'import:page-links-to', $rows['/linked/']['origin'] );
		$this->assertSame( 301, $rows['/moved/']['status_code'] );
		$this->assertTrue( $rows['/moved/']['ignore_slash'] );
		$this->assertTrue( $rows['/moved/']['enabled'] );
		$this->assertFalse( $rows['/later/']['enabled'] );
	}

	public function test_smartcrawl_maps_plain_regex_post_and_gone_redirects(): void {
		$post = self::factory()->post->create();
		$this->insert(
			'smartcrawl_redirects',
			array(
				array(
					'title'       => 'Plain',
					'source'      => '/Old-Page?ref=1',
					'path'        => '/old-page?ref=1',
					'destination' => '/new-page',
					'type'        => 301,
				),
				array(
					'source'      => 'https?://example\.org/blog/(.*)',
					'path'        => 'regex',
					'destination' => '/news/$1',
					'type'        => 302,
					'options'     => 'regex',
				),
				array(
					'source'      => '(unclosed',
					'path'        => 'regex',
					'destination' => '/x',
					'type'        => 301,
					'options'     => 'regex',
				),
				array(
					'source'      => '/zero',
					'path'        => '/zero',
					'destination' => '/x',
					'type'        => 0,
				),
				array(
					'source'      => '/to-post',
					'path'        => '/to-post',
					'destination' => wp_json_encode(
						array(
							'id'   => $post,
							'type' => 'post',
						)
					),
					'type'        => 301,
				),
				array(
					'source' => '/gone',
					'path'   => '/gone',
					'type'   => 410,
				),
				array(
					'source'      => '/geo',
					'path'        => '/geo',
					'destination' => '/default',
					'type'        => 302,
					'rules'       => '[{"indicate":"from","countries":["DE"],"url":"/de"}]',
				),
			)
		);
		$source = Importer::source( 'smartcrawl' );
		$this->assertSame( 7, $source->detect() );
		$dry = Importer::run( $source, 'redirects', 0, 500, true );
		$this->assertSame( 5, $dry['created'] );
		$this->assertSame( 3, $dry['skipped'], 'Invalid pattern, no status code, and the note on the country rules.' );
		Importer::run_all( $source );

		$rows = $this->imported();
		$this->assertSame( 'exact', $rows['/Old-Page?ref=1']['query_mode'] );
		$this->assertTrue( $rows['/Old-Page?ref=1']['ignore_case'] );
		$this->assertSame( 'Plain', $rows['/Old-Page?ref=1']['note'] );
		$this->assertSame( 'regex', $rows['^/blog/(.*)$']['match_type'], 'Scheme and host are removed, the anchors added.' );
		$this->assertSame( 302, $rows['^/blog/(.*)$']['status_code'] );
		$this->assertSame( 'post', $rows['/to-post']['target_type'] );
		$this->assertSame( $post, $rows['/to-post']['target_id'] );
		$this->assertSame( 410, $rows['/gone']['status_code'] );
		$this->assertSame( '/default', $rows['/geo']['target'] );
		$this->assertArrayNotHasKey( '/zero', $rows );
	}

	public function test_404_solution_maps_redirects_conditions_and_its_log(): void {
		$post = self::factory()->post->create();
		$ids  = $this->insert(
			'abj404_redirects',
			array(
				array( 'url' => '/old-a', 'status' => 1, 'type' => 4, 'final_dest' => 'https://example.com/a', 'code' => 301 ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
				array( 'url' => '/old-b', 'status' => 2, 'type' => 1, 'final_dest' => (string) $post, 'code' => 302, 'score' => 87.5 ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
				array( 'url' => '^/shop/(\d+)$', 'status' => 6, 'type' => 4, 'final_dest' => '/store/$1', 'code' => 301 ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
				array( 'url' => '/captured', 'status' => 3, 'type' => 0, 'final_dest' => '0', 'code' => 301 ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
				array( 'url' => '/trashed', 'status' => 1, 'type' => 5, 'final_dest' => '', 'code' => 301, 'disabled' => 1 ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
				array( 'url' => '/shown', 'status' => 1, 'type' => 0, 'final_dest' => '0', 'code' => 301 ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
				array( 'url' => '/gone', 'status' => 1, 'type' => 5, 'final_dest' => '', 'code' => 410 ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
				array( 'url' => '/members', 'status' => 1, 'type' => 4, 'final_dest' => '/dashboard', 'code' => 302 ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
				array( 'url' => '/office', 'status' => 1, 'type' => 5, 'final_dest' => '', 'code' => 301 ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
				array( 'url' => '/either', 'status' => 1, 'type' => 5, 'final_dest' => '', 'code' => 301 ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
				array( 'url' => 'sale?x=1', 'status' => 1, 'type' => 4, 'final_dest' => '/deal', 'code' => 0, 'start_ts' => 1767225600, 'end_ts' => 1769904000 ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
			)
		);
		$this->insert(
			'abj404_redirect_conditions',
			array(
				array( 'redirect_id' => $ids[7], 'condition_type' => 'login_status', 'value' => 'logged_in' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
				array( 'redirect_id' => $ids[7], 'condition_type' => 'user_agent', 'operator' => 'contains', 'value' => 'Firefox', 'sort_order' => 1 ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
				array( 'redirect_id' => $ids[8], 'condition_type' => 'ip_range', 'operator' => 'cidr', 'value' => '10.0.0.0/8' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
				array( 'redirect_id' => $ids[9], 'condition_type' => 'login_status', 'value' => 'logged_in' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
				array( 'redirect_id' => $ids[9], 'logic' => 'OR', 'condition_type' => 'user_role', 'value' => 'editor', 'sort_order' => 1 ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
			)
		);
		$this->insert(
			'abj404_logsv2',
			array(
				array( 'timestamp' => 1790000000, 'requested_url' => '/missing', 'dest_url' => '404', 'referrer' => 'https://ref.example/' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
				array( 'timestamp' => 1790003600, 'requested_url' => '/missing', 'dest_url' => '404' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
				array( 'timestamp' => 1790000000, 'requested_url' => '/other?b=2', 'dest_url' => '404' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
				array( 'timestamp' => 1790000000, 'requested_url' => '/old-a', 'dest_url' => 'https://example.com/a' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
			)
		);
		update_option( 'abj404_settings', array( 'default_redirect' => '307' ) );

		$source = Importer::source( '404-solution' );
		$this->assertSame( 9, $source->detect(), 'Captured and trashed rows are not redirects.' );
		$this->assertSame( 2, $source->detect_404(), 'Redirected requests are not 404 errors.' );
		$totals = Importer::run_all( $source );
		$this->assertSame( 6, $totals['created'] );
		$this->assertSame( 3, $totals['skipped'] );
		$this->assertSame( 2, $totals['errors'] );

		$rows = $this->imported();
		$this->assertSame( 'https://example.com/a', $rows['/old-a']['target'] );
		$this->assertSame( 'post', $rows['/old-b']['target_type'] );
		$this->assertStringContainsString( '87.5', $rows['/old-b']['note'] );
		$this->assertSame( 'regex', $rows['^/shop/(\d+)$']['match_type'] );
		$this->assertFalse( $rows['^/shop/(\d+)$']['ignore_case'] );
		$this->assertSame( 410, $rows['/gone']['status_code'] );
		$this->assertSame( 'login', $rows['/members']['conditions'][0]['type'] );
		$this->assertSame( 'in', $rows['/members']['conditions'][0]['value'] );
		$this->assertSame( 'agent', $rows['/members']['conditions'][1]['type'] );
		$this->assertSame( 307, $rows['/sale?x=1']['status_code'], 'Code 0 takes the default of the settings.' );
		$this->assertSame( 'exact', $rows['/sale?x=1']['query_mode'] );
		$this->assertSame( '2026-01-01 00:00:00', $rows['/sale?x=1']['starts_at'] );
		$this->assertArrayNotHasKey( '/office', $rows );
		$this->assertArrayNotHasKey( '/either', $rows );

		$errors = $this->errors();
		$this->assertSame( 2, $errors['/missing']['hits'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', 1790003600 ), $errors['/missing']['last_seen'] );
		$this->assertArrayHasKey( '/other?b=2', $errors );
	}

	public function test_squirrly_seo_reads_the_serialized_settings(): void {
		$post   = self::factory()->post->create( array( 'post_name' => 'squirrly-post' ) );
		$row    = static fn( string $url, array $owner, array $seo, int $blog = 1 ) => array(
			'blog_id'   => $blog,
			'post'      => maybe_serialize( $owner ),
			'URL'       => $url,
			'url_hash'  => md5( $url . $blog ),
			'seo'       => maybe_serialize( $seo ),
			'date_time' => '2026-10-01 10:00:00',
		);
		$this->insert(
			'qss',
			array(
				$row( 'http://example.org/renamed/', array( 'ID' => $post ), array( 'doseo' => 1, 'redirect' => '/new', 'redirect_type' => 302 ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
				$row( 'http://example.org/landing/', array( 'ID' => 0 ), array( 'doseo' => 0, 'redirect' => 'https://example.com/', 'redirect_type' => 301 ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
				$row( 'http://example.org/gone/', array( 'ID' => 0 ), array( 'redirect' => '/x', 'redirect_type' => 410 ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
				$row( 'http://example.org/plain/', array( 'ID' => 0 ), array( 'redirect' => '', 'redirect_type' => 301 ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
				$row( 'http://example.org/other-site/', array( 'ID' => 0 ), array( 'redirect' => '/y' ), 99 ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
			)
		);
		$source = Importer::source( 'squirrly-seo' );
		$this->assertSame( 3, $source->detect(), 'Empty redirects and other sites do not count.' );
		$totals = Importer::run_all( $source );
		$this->assertSame( 2, $totals['created'] );
		$this->assertSame( 1, $totals['skipped'] );

		$rows = $this->imported();
		$this->assertSame( 302, $rows['/squirrly-post/']['status_code'], 'The post\'s current address, not the stored URL.' );
		$this->assertTrue( $rows['/squirrly-post/']['enabled'] );
		$this->assertFalse( $rows['/landing/']['enabled'], 'SEO settings turned off: the redirect never ran.' );
	}

	public function test_all_404_redirect_to_homepage_imports_only_its_log(): void {
		$this->insert(
			'redirects_404',
			array(
				array( 'url' => 'http://example.org/lost-page', 'ip_address' => '192.0.2.1', 'count' => 3, 'last_redirected' => '2026-10-01 12:00:00', 'created_at' => '2026-09-01 08:00:00' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
				array( 'url' => 'http://example.org/lost-page', 'ip_address' => '192.0.2.2', 'count' => 2, 'last_redirected' => '2026-10-02 12:00:00', 'created_at' => '2026-09-02 08:00:00', 'referrer' => 'https://ref.example/' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
				array( 'url' => 'http://example.org/other?x=1', 'count' => 1, 'last_redirected' => '2026-10-03 12:00:00', 'created_at' => '2026-10-03 12:00:00' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
			)
		);
		$source = Importer::source( 'all-404-redirect-to-homepage' );
		$this->assertSame( 0, $source->detect(), 'The global target is not a per-URL redirect.' );
		$this->assertSame( 2, $source->detect_404() );
		$this->assertFalse( $source->drops_data() );
		$this->assertNotSame( '', $source->notes() );
		$totals = Importer::run_all( $source );
		$this->assertSame( 0, $totals['created'] );
		$this->assertSame( 2, $totals['errors'] );

		$errors = $this->errors();
		$this->assertSame( 5, $errors['/lost-page']['hits'] );
		$this->assertSame( '2026-09-01 08:00:00', $errors['/lost-page']['first_seen'] );
		$this->assertSame( '2026-10-02 12:00:00', $errors['/lost-page']['last_seen'] );
		$this->assertArrayHasKey( '/other?x=1', $errors );
		$this->assertSame( 0, Redirect_Store::count() );
	}

	public function test_link_juice_keeper_imports_its_log_in_utc(): void {
		update_option( 'timezone_string', '' );
		update_option( 'gmt_offset', 2 );
		$this->insert(
			'link_juice_keeper',
			array(
				array( 'date' => '2026-10-01 12:00:00', 'url' => '/gone-page?a=1&#038;b=2', 'ref' => 'https://ref.example/?p=1&#038;q=2' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
				array( 'date' => '2026-10-05 12:00:00', 'url' => '/gone-page?a=1&#038;b=2' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
				array( 'date' => '2026-10-02 12:00:00', 'url' => '/x' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- one fixture row per line.
			)
		);
		$source = Importer::source( 'link-juice-keeper' );
		$this->assertSame( 0, $source->detect() );
		$this->assertSame( 2, $source->detect_404() );
		$this->assertTrue( $source->drops_data(), 'Its uninstall deletes the log.' );
		$this->assertSame( 2, Importer::run_all( $source )['errors'] );

		$errors = $this->errors();
		$this->assertSame( 2, $errors['/gone-page?a=1&b=2']['hits'] );
		$this->assertSame( '2026-10-01 10:00:00', $errors['/gone-page?a=1&b=2']['first_seen'] );
		$this->assertSame( '2026-10-05 10:00:00', $errors['/gone-page?a=1&b=2']['last_seen'] );
		$this->assertSame( 'https://ref.example/?p=1&q=2', $errors['/gone-page?a=1&b=2']['referrer'] );
	}
}
