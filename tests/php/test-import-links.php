<?php
/**
 * Import sources for link plugins and Permalink Manager: Pretty Links (#27), BetterLinks (#32),
 * Permalink Manager (#33), ThirstyAffiliates and URL Shortify (#35).
 *
 * @package Fair\Redirect
 */

use Fair\Redirect\Import\Importer;
use Fair\Redirect\Import\Source;
use Fair\Redirect\Redirect_Store;

/**
 * Tests for src/import/sources/ of the link plugins.
 */
class Test_Import_Links extends WP_UnitTestCase {

	/** Fixture tables of other plugins: name without prefix => CREATE TABLE with {table}. */
	const TABLES = array(
		'prli_links'                      => "CREATE TABLE {table} (id int NOT NULL AUTO_INCREMENT, name varchar(255), description text, url text, slug varchar(255), nofollow tinyint(1) DEFAULT 0, sponsored tinyint(1) DEFAULT 0, track_me tinyint(1) DEFAULT 1, param_forwarding varchar(255), redirect_type varchar(255) DEFAULT '307', created_at datetime NOT NULL, prettypay_link tinyint(1) DEFAULT 0, deleted_at datetime DEFAULT NULL, uniques int DEFAULT 0, PRIMARY KEY (id))",
		'prli_link_metas'                 => 'CREATE TABLE {table} (id int NOT NULL AUTO_INCREMENT, meta_key varchar(255), meta_value longtext, link_id int NOT NULL, PRIMARY KEY (id))',
		'prli_link_rotations'             => 'CREATE TABLE {table} (id int NOT NULL AUTO_INCREMENT, url varchar(255), weight int NOT NULL DEFAULT 0, link_id int NOT NULL, position int unsigned NOT NULL DEFAULT 0, PRIMARY KEY (id))',
		'betterlinks'                     => "CREATE TABLE {table} (ID bigint unsigned NOT NULL AUTO_INCREMENT, link_title text NOT NULL, link_note text NOT NULL, link_status varchar(20) NOT NULL DEFAULT 'publish', nofollow varchar(10), param_forwarding varchar(10), redirect_type varchar(255) DEFAULT '307', target_url text, short_url varchar(255), wildcards tinyint(1) NOT NULL DEFAULT 0, expire text, PRIMARY KEY (ID))",
		'betterlinks_terms'               => 'CREATE TABLE {table} (ID bigint unsigned NOT NULL AUTO_INCREMENT, term_name text NOT NULL, term_slug varchar(200) NOT NULL, term_type varchar(15) NOT NULL, PRIMARY KEY (ID))',
		'betterlinks_terms_relationships' => 'CREATE TABLE {table} (ID bigint unsigned NOT NULL AUTO_INCREMENT, term_id bigint DEFAULT 0, link_id bigint DEFAULT 0, PRIMARY KEY (ID))',
		'kc_us_links'                     => "CREATE TABLE {table} (id int NOT NULL AUTO_INCREMENT, slug varchar(255), name varchar(255), url text, description text, nofollow tinyint(1) DEFAULT 0, params_forwarding tinyint(1) DEFAULT 0, redirect_type varchar(255) DEFAULT '307', status tinyint(1) DEFAULT 1, password varchar(255), expires_at datetime DEFAULT NULL, PRIMARY KEY (id))",
		'kc_us_groups'                    => 'CREATE TABLE {table} (id int NOT NULL AUTO_INCREMENT, name varchar(255), PRIMARY KEY (id))',
		'kc_us_links_groups'              => 'CREATE TABLE {table} (id int NOT NULL AUTO_INCREMENT, link_id int NOT NULL, group_id int NOT NULL, PRIMARY KEY (id))',
	);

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
		Source::forget_tables();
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
	 * Imported rows keyed by source.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function imported(): array {
		return array_column( Redirect_Store::query(), null, 'source' );
	}

	public function test_link_sources_are_registered(): void {
		$sources = Importer::sources();
		foreach ( array( 'pretty-link', 'betterlinks', 'permalink-manager', 'thirstyaffiliates', 'url-shortify' ) as $id ) {
			$this->assertArrayHasKey( $id, $sources );
			$this->assertSame( 0, $sources[ $id ]->detect(), "$id finds nothing on a clean site." );
		}
	}

	public function test_pretty_links_keep_their_paths_and_skip_trash_pay_and_pixel_links(): void {
		$base = array( 'created_at' => '2026-10-01 10:00:00' );
		$this->insert(
			'prli_links',
			array(
				array(
					'name'             => 'Partner',
					'description'      => 'Spring deal',
					'url'              => 'https://partner.example/?a=1&#038;b=2',
					'slug'             => 'deal/abcd',
					'nofollow'         => 1,
					'param_forwarding' => 'on',
					'redirect_type'    => '301',
				) + $base,
				array(
					'name'             => 'Plain',
					'url'              => 'https://plain.example/',
					'slug'             => 'plain',
					'param_forwarding' => 'off',
					'redirect_type'    => '307',
				) + $base,
				array(
					'url'           => 'https://framed.example/',
					'slug'          => 'framed',
					'redirect_type' => 'cloak',
				) + $base,
				array(
					'slug'          => 'pixel',
					'redirect_type' => 'pixel',
				) + $base,
				array(
					'url'        => 'https://trashed.example/',
					'slug'       => 'trashed',
					'deleted_at' => '2026-10-02 10:00:00',
				) + $base,
				array(
					'url'            => 'https://pay.example/',
					'slug'           => 'pay',
					'prettypay_link' => 1,
				) + $base,
			)
		);
		$source = Importer::source( 'pretty-link' );
		$this->assertSame( 4, $source->detect(), 'Trashed and pay links are not counted.' );
		$totals = Importer::run_all( $source );
		$this->assertSame( 3, $totals['created'] );
		$this->assertSame( 1, $totals['skipped'] );

		$rows = $this->imported();
		$this->assertEqualsCanonicalizing( array( '/deal/abcd', '/framed', '/plain' ), array_keys( $rows ) );
		$this->assertSame( 'short', $rows['/deal/abcd']['kind'] );
		$this->assertSame( 301, $rows['/deal/abcd']['status_code'] );
		$this->assertTrue( $rows['/deal/abcd']['nofollow'] );
		$this->assertSame( 'pass', $rows['/deal/abcd']['query_mode'] );
		$this->assertSame( 'https://partner.example/?a=1&b=2', $rows['/deal/abcd']['target'] );
		$this->assertSame( "Partner\nSpring deal", $rows['/deal/abcd']['note'] );
		$this->assertFalse( $rows['/plain']['nofollow'], 'The short link default of the settings does not override the link.' );
		$this->assertSame( 307, $rows['/plain']['status_code'] );
		$this->assertSame( 'ignore', $rows['/plain']['query_mode'] );
		$this->assertSame( 307, $rows['/framed']['status_code'], 'A cloaked link still ends at the target.' );
		$this->assertSame( 'import:pretty-link', $rows['/plain']['origin'] );
	}

	public function test_pretty_links_pro_expiry_becomes_end_date_hit_limit_and_fallback(): void {
		update_option( 'timezone_string', 'Europe/Berlin' );
		$base  = array(
			'created_at'    => '2026-10-01 10:00:00',
			'redirect_type' => '302',
			'url'           => 'https://shop.example/',
		);
		$ids   = $this->insert(
			'prli_links',
			array(
				array( 'slug' => 'until' ) + $base,
				array(
					'slug'    => 'limited',
					'uniques' => 30,
				) + $base,
				array(
					'slug'    => 'used-up',
					'uniques' => 120,
				) + $base,
				array( 'slug' => 'switched-off' ) + $base,
			)
		);
		$metas = array(
			array( $ids[0], 'enable_expire', '1' ),
			array( $ids[0], 'expire_type', 'date' ),
			array( $ids[0], 'expire_date', '2027-01-31 18:00:00' ),
			array( $ids[0], 'enable_expired_url', '1' ),
			array( $ids[0], 'expired_url', 'https://shop.example/ended' ),
			array( $ids[1], 'enable_expire', '1' ),
			array( $ids[1], 'expire_type', 'clicks' ),
			array( $ids[1], 'expire_clicks', '100' ),
			array( $ids[2], 'enable_expire', '1' ),
			array( $ids[2], 'expire_type', 'clicks' ),
			array( $ids[2], 'expire_clicks', '100' ),
			array( $ids[3], 'enable_expire', '0' ),
			array( $ids[3], 'expire_type', 'date' ),
			array( $ids[3], 'expire_date', '2020-01-01 00:00:00' ),
		);
		$this->insert(
			'prli_link_metas',
			array_map(
				static fn( array $m ) => array(
					'link_id'    => $m[0],
					'meta_key'   => $m[1], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- fixture row.
					'meta_value' => $m[2], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- fixture row.
				),
				$metas
			)
		);
		Importer::run_all( Importer::source( 'pretty-link' ) );
		$rows = $this->imported();
		// Site time Berlin (UTC+1 in winter) becomes UTC.
		$this->assertSame( '2027-01-31 17:00:00', $rows['/until']['ends_at'] );
		$this->assertSame( 'https://shop.example/ended', $rows['/until']['fallback'] );
		$this->assertSame( 70, $rows['/limited']['max_hits'], 'The clicks the link had left.' );
		$this->assertNull( $rows['/limited']['ends_at'] );
		$this->assertNotNull( $rows['/used-up']['ends_at'], 'A used-up link ends at once.' );
		$this->assertSame( 0, $rows['/used-up']['max_hits'] );
		$this->assertNull( $rows['/switched-off']['ends_at'], 'Expiry that is turned off is not taken over.' );
		update_option( 'timezone_string', '' );
	}

	public function test_pretty_links_pro_rotations_become_further_targets(): void {
		$base = array(
			'created_at'    => '2026-10-01 10:00:00',
			'redirect_type' => '302',
		);
		$ids  = $this->insert(
			'prli_links',
			array(
				array(
					'slug' => 'split',
					'url'  => 'https://a.example/',
				) + $base,
				array(
					'slug' => 'geo',
					'url'  => 'https://geo.example/',
				) + $base,
			)
		);
		$this->insert(
			'prli_link_rotations',
			array(
				array(
					'link_id'  => $ids[0],
					'url'      => 'https://c.example/',
					'weight'   => 0,
					'position' => 2,
				),
				array(
					'link_id'  => $ids[0],
					'url'      => 'https://b.example/',
					'weight'   => 50,
					'position' => 1,
				),
				array(
					'link_id' => $ids[1],
					'url'     => 'https://elsewhere.example/',
					'weight'  => 50,
				),
			)
		);
		$this->insert(
			'prli_link_metas',
			array(
				array(
					'link_id'    => $ids[0],
					'meta_key'   => 'rotation_mode', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- fixture row.
					'meta_value' => 'sequential', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- fixture row.
				),
				array(
					'link_id'    => $ids[0],
					'meta_key'   => 'prli-target-url-weight', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- fixture row.
					'meta_value' => '25', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- fixture row.
				),
				array(
					'link_id'    => $ids[1],
					'meta_key'   => 'prli_dynamic_redirection', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- fixture row.
					'meta_value' => 'geo', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- fixture row.
				),
			)
		);
		Importer::run_all( Importer::source( 'pretty-link' ) );
		$rows = $this->imported();
		$this->assertSame(
			array(
				'mode'    => 'turn',
				'weight'  => 25,
				'targets' => array(
					array(
						'url'    => 'https://b.example/',
						'weight' => 50,
					),
					array(
						'url'    => 'https://c.example/',
						'weight' => 1,
					),
				),
			),
			$rows['/split']['rotation']
		);
		$this->assertNull( $rows['/geo']['rotation'], 'Geo targeting is not a rotation.' );
	}

	public function test_betterlinks_maps_categories_wildcards_and_types(): void {
		list( $partner )        = $this->insert(
			'betterlinks',
			array(
				array(
					'link_title'       => 'Partner',
					'link_note'        => '',
					'short_url'        => 'go/partner',
					'target_url'       => 'https://partner.example/',
					'redirect_type'    => '302',
					'nofollow'         => 'true',
					'param_forwarding' => '1',
					'expire'           => '{"status":1,"type":"date","date":"2027-01-01 00:00:00"}',
				),
				array(
					'link_title'    => 'Cloaked',
					'link_note'     => 'Framed',
					'short_url'     => 'cloaked',
					'target_url'    => 'https://cloaked.example/',
					'redirect_type' => 'cloak',
				),
				array(
					'link_title'    => 'Docs',
					'link_note'     => '',
					'short_url'     => 'docs/*',
					'target_url'    => 'https://docs.example/*',
					'redirect_type' => '301',
					'wildcards'     => 1,
				),
				array(
					'link_title'  => 'Draft',
					'link_note'   => '',
					'link_status' => 'draft',
					'short_url'   => 'draft',
					'target_url'  => 'https://draft.example/',
				),
			)
		);
		list( $category, $tag ) = $this->insert(
			'betterlinks_terms',
			array(
				array(
					'term_name' => 'Partners',
					'term_slug' => 'partners',
					'term_type' => 'category',
				),
				array(
					'term_name' => 'Spring',
					'term_slug' => 'spring',
					'term_type' => 'tags',
				),
			)
		);
		$this->insert(
			'betterlinks_terms_relationships',
			array(
				array(
					'term_id' => $tag,
					'link_id' => $partner,
				),
				array(
					'term_id' => $category,
					'link_id' => $partner,
				),
			)
		);
		update_option( 'betterlinks_links', '{"wildcards":false,"is_case_sensitive":true}' );
		$source = Importer::source( 'betterlinks' );
		$this->assertSame( 3, $source->detect(), 'Drafts are not counted.' );
		$dry = Importer::run( $source, 'redirects', 0, 500, true );
		$this->assertSame( 2, $dry['created'] );
		$this->assertSame( 1, $dry['skipped'], 'Wildcards are off.' );

		update_option( 'betterlinks_links', '{"wildcards":true,"is_case_sensitive":true}' );
		$totals = Importer::run_all( Importer::source( 'betterlinks' ) );
		$this->assertSame( 3, $totals['created'] );
		$rows = $this->imported();
		$this->assertSame( 'short', $rows['/go/partner']['kind'] );
		$this->assertSame( 302, $rows['/go/partner']['status_code'] );
		$this->assertTrue( $rows['/go/partner']['nofollow'] );
		$this->assertFalse( $rows['/go/partner']['ignore_case'] );
		$this->assertSame( 'pass', $rows['/go/partner']['query_mode'] );
		$this->assertSame( 'Partners', $rows['/go/partner']['group_name'], 'Tags are not groups.' );
		$this->assertNotNull( $rows['/go/partner']['ends_at'] );
		$this->assertSame( 307, $rows['/cloaked']['status_code'] );
		$this->assertFalse( $rows['/cloaked']['nofollow'] );
		$this->assertSame( "Cloaked\nFramed", $rows['/cloaked']['note'] );
		$this->assertSame( 'wildcard', $rows['/docs/*']['match_type'] );
		$this->assertSame( 'redirect', $rows['/docs/*']['kind'] );
		$this->assertSame( 'https://docs.example/*', $rows['/docs/*']['target'] );
	}

	public function test_permalink_manager_old_uris_lead_to_the_post_or_term(): void {
		$post     = self::factory()->post->create();
		$external = self::factory()->post->create();
		$term     = self::factory()->category->create();
		update_option(
			'permalink-manager-redirects',
			array(
				$post         => array( 'old-uri', 'older/path' ),
				"tax-{$term}" => array( 'old-category' ),
				999999        => array( 'ghost' ),
			)
		);
		update_option(
			'permalink-manager-external-redirects',
			array(
				$external => 'https://elsewhere.example/page',
				$post     => '',
			)
		);
		update_option( 'permalink-manager-uris', array( $external => 'custom/uri' ) );
		update_option( 'permalink-manager', array( 'general' => array( 'redirect' => '302' ) ) );

		$source = Importer::source( 'permalink-manager' );
		$this->assertSame( 5, $source->detect() );
		$totals = Importer::run_all( $source );
		$this->assertSame( 4, $totals['created'] );
		$this->assertSame( 1, $totals['skipped'], 'The old URI of a deleted post.' );

		$rows = $this->imported();
		$this->assertSame( 'post', $rows['/old-uri']['target_type'] );
		$this->assertSame( $post, $rows['/old-uri']['target_id'] );
		$this->assertSame( 302, $rows['/old-uri']['status_code'] );
		$this->assertSame( 'redirect', $rows['/old-uri']['kind'] );
		$this->assertSame( $post, $rows['/older/path']['target_id'] );
		$this->assertSame( 'term', $rows['/old-category']['target_type'] );
		$this->assertSame( $term, $rows['/old-category']['target_id'] );
		$this->assertSame( 'https://elsewhere.example/page', $rows['/custom/uri']['target'] );
		$this->assertSame( 301, $rows['/custom/uri']['status_code'], 'External redirects are always 301.' );
	}

	public function test_thirstyaffiliates_builds_the_cloaked_path_from_prefix_and_category(): void {
		$add   = static function ( string $name, array $meta, string $status = 'publish' ): int {
			$id = self::factory()->post->create(
				array(
					'post_type'   => 'thirstylink',
					'post_status' => $status,
					'post_name'   => $name,
					'post_title'  => ucfirst( $name ),
				)
			);
			foreach ( $meta as $key => $value ) {
				update_post_meta( $id, $key, $value );
			}
			return $id;
		};
		$shoes = $add(
			'shoes',
			array(
				'_ta_destination_url' => 'https://shop.example/shoes',
				'_ta_redirect_type'   => '301',
				'_ta_no_follow'       => 'yes',
				'_ta_pass_query_str'  => 'yes',
			)
		);
		$add(
			'hats',
			array(
				'_ta_destination_url' => 'https://shop.example/hats',
				'_ta_redirect_type'   => 'global',
				'_ta_no_follow'       => 'global',
			)
		);
		$add( 'empty', array( '_ta_redirect_type' => '301' ) );
		$add( 'draft', array( '_ta_destination_url' => 'https://shop.example/draft' ), 'draft' );

		// The taxonomy exists only while ThirstyAffiliates is active; register it to create the fixture.
		register_taxonomy( 'thirstylink-category', 'thirstylink' );
		$category = self::factory()->term->create(
			array(
				'taxonomy' => 'thirstylink-category',
				'name'     => 'Fashion',
				'slug'     => 'fashion',
			)
		);
		wp_set_object_terms( $shoes, array( $category ), 'thirstylink-category' );
		unregister_taxonomy( 'thirstylink-category' );

		update_option( 'ta_link_redirect_type', '307' );
		update_option( 'ta_no_follow', 'category' );
		update_option( 'ta_no_follow_category', array( $category ) );

		$source = Importer::source( 'thirstyaffiliates' );
		$this->assertSame( 3, $source->detect(), 'Drafts are not counted.' );
		$dry = Importer::run( $source, 'redirects', 0, 500, true );
		$this->assertSame( 2, $dry['created'] );
		$this->assertSame( 1, $dry['skipped'], 'A link without destination.' );

		update_option( 'ta_link_prefix', 'custom' );
		update_option( 'ta_link_prefix_custom', 'out' );
		update_option( 'ta_show_cat_in_slug', 'yes' );
		Importer::run_all( $source );
		$rows = $this->imported();
		$this->assertEqualsCanonicalizing( array( '/out/fashion/shoes', '/out/hats' ), array_keys( $rows ) );
		$this->assertSame( 'short', $rows['/out/fashion/shoes']['kind'] );
		$this->assertSame( 301, $rows['/out/fashion/shoes']['status_code'] );
		$this->assertTrue( $rows['/out/fashion/shoes']['nofollow'] );
		$this->assertSame( 'pass', $rows['/out/fashion/shoes']['query_mode'] );
		$this->assertSame( 'Fashion', $rows['/out/fashion/shoes']['group_name'] );
		$this->assertSame( 'Shoes', $rows['/out/fashion/shoes']['note'] );
		$this->assertSame( 307, $rows['/out/hats']['status_code'], 'The global redirect type.' );
		$this->assertFalse( $rows['/out/hats']['nofollow'], 'Nofollow per category, and hats has none.' );
		$this->assertSame( 'ignore', $rows['/out/hats']['query_mode'] );
	}

	public function test_thirstyaffiliates_default_prefix(): void {
		$id = self::factory()->post->create(
			array(
				'post_type' => 'thirstylink',
				'post_name' => 'partner',
			)
		);
		update_post_meta( $id, '_ta_destination_url', 'https://partner.example/' );
		Importer::run_all( Importer::source( 'thirstyaffiliates' ) );
		$this->assertSame( array( '/recommends/partner' ), array_keys( $this->imported() ) );
		$this->assertSame( 302, $this->imported()['/recommends/partner']['status_code'], 'ThirstyAffiliates defaults to 302.' );
	}

	public function test_url_shortify_maps_groups_and_skips_passwords(): void {
		list( $social ) = $this->insert(
			'kc_us_links',
			array(
				array(
					'slug'              => 'social',
					'name'              => 'Social',
					'description'       => 'Profile link',
					'url'               => 'https://social.example/',
					'nofollow'          => 1,
					'params_forwarding' => 1,
					'redirect_type'     => '301',
				),
				array(
					'slug'          => 'pro-type',
					'url'           => 'https://pro.example/',
					'redirect_type' => 'pro-only',
				),
				array(
					'slug'     => 'secret',
					'url'      => 'https://secret.example/',
					'password' => 'hunter2',
				),
				array(
					'slug'   => 'inactive',
					'url'    => 'https://inactive.example/',
					'status' => 0,
				),
			)
		);
		list( $group )  = $this->insert( 'kc_us_groups', array( array( 'name' => 'Profiles' ) ) );
		$this->insert(
			'kc_us_links_groups',
			array(
				array(
					'link_id'  => $social,
					'group_id' => $group,
				),
			)
		);
		$source = Importer::source( 'url-shortify' );
		$this->assertSame( 3, $source->detect(), 'Inactive links are not counted.' );
		$totals = Importer::run_all( $source );
		$this->assertSame( 2, $totals['created'] );
		$this->assertSame( 1, $totals['skipped'], 'The password-protected link.' );

		$rows = $this->imported();
		$this->assertSame( 'short', $rows['/social']['kind'] );
		$this->assertSame( 301, $rows['/social']['status_code'] );
		$this->assertTrue( $rows['/social']['nofollow'] );
		$this->assertSame( 'pass', $rows['/social']['query_mode'] );
		$this->assertSame( 'Profiles', $rows['/social']['group_name'] );
		$this->assertSame( "Social\nProfile link", $rows['/social']['note'] );
		$this->assertSame( 302, $rows['/pro-type']['status_code'] );
		$this->assertFalse( $rows['/pro-type']['nofollow'] );
		$this->assertSame( 'ignore', $rows['/pro-type']['query_mode'] );
	}
}
