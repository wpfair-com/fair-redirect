<?php
/**
 * Import sources of the SEO suites: Rank Math, Yoast SEO Premium, All in One SEO Pro, SEOPress, SiteSEO
 * and Slim SEO, with fixtures in the form each plugin stores its data.
 *
 * @package Fair\Redirect
 */

use Fair\Redirect\Error_Store;
use Fair\Redirect\Import\Importer;
use Fair\Redirect\Import\Source;
use Fair\Redirect\Redirect_Store;

/**
 * Tests for src/import/sources/ of the SEO suites.
 */
class Test_Import_Seo extends WP_UnitTestCase {

	/** Fixture tables of other plugins: name without prefix => CREATE TABLE with {table}. */
	const TABLES = array(
		'rank_math_redirections'    => "CREATE TABLE {table} (id bigint unsigned NOT NULL AUTO_INCREMENT, sources longtext NOT NULL, url_to text NOT NULL, header_code smallint unsigned NOT NULL, hits bigint unsigned NOT NULL DEFAULT 0, status varchar(25) NOT NULL DEFAULT 'active', created datetime NOT NULL DEFAULT '2000-01-01 00:00:00', updated datetime NOT NULL DEFAULT '2000-01-01 00:00:00', last_accessed datetime NOT NULL DEFAULT '2000-01-01 00:00:00', PRIMARY KEY (id))",
		'rank_math_404_logs'        => "CREATE TABLE {table} (id bigint unsigned NOT NULL AUTO_INCREMENT, uri varchar(255) NOT NULL, accessed datetime NOT NULL, times_accessed bigint unsigned NOT NULL DEFAULT 1, referer varchar(255) NOT NULL DEFAULT '', user_agent varchar(255) NOT NULL DEFAULT '', PRIMARY KEY (id))",
		'aioseo_redirects'          => "CREATE TABLE {table} (id bigint unsigned NOT NULL AUTO_INCREMENT, source_url text NOT NULL, target_url text NOT NULL, type smallint NOT NULL DEFAULT 301, query_param varchar(20) NOT NULL DEFAULT 'ignore', `group` varchar(20) NOT NULL DEFAULT 'manual', regex tinyint NOT NULL DEFAULT 0, ignore_slash tinyint NOT NULL DEFAULT 1, ignore_case tinyint NOT NULL DEFAULT 1, enabled tinyint NOT NULL DEFAULT 1, custom_rules text, post_id bigint unsigned DEFAULT NULL, hits bigint unsigned NOT NULL DEFAULT 0, PRIMARY KEY (id))",
		'aioseo_redirects_404_logs' => 'CREATE TABLE {table} (id bigint unsigned NOT NULL AUTO_INCREMENT, url text NOT NULL, referrer text, created datetime NOT NULL, PRIMARY KEY (id))',
		'slim_seo_404'              => 'CREATE TABLE {table} (id bigint unsigned NOT NULL AUTO_INCREMENT, url varchar(255) NOT NULL, hit int unsigned NOT NULL DEFAULT 1, created_at datetime NOT NULL, updated_at datetime NOT NULL, PRIMARY KEY (id))',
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
		$this->set_permalink_structure( '/%postname%/' );
		Redirect_Store::rebuild();
		Source::forget_tables();
	}

	/**
	 * Inserts rows into a fixture table.
	 *
	 * @param string                         $name Table name without prefix.
	 * @param array<int,array<string,mixed>> $rows Rows.
	 */
	private function insert( string $name, array $rows ): void {
		global $wpdb;
		foreach ( $rows as $row ) {
			$wpdb->insert( $wpdb->prefix . $name, $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test fixture.
		}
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
	 * Imported 404 log entries keyed by URL.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function errors(): array {
		return array_column( Error_Store::query(), null, 'url' );
	}

	/**
	 * A post with meta.
	 *
	 * @param array<string,mixed> $post Post fields.
	 * @param array<string,mixed> $meta Meta.
	 */
	private function post( array $post, array $meta ): int {
		$id = self::factory()->post->create( $post );
		foreach ( $meta as $key => $value ) {
			update_post_meta( $id, $key, $value );
		}
		return $id;
	}

	public function test_sources_are_registered(): void {
		$sources = Importer::sources();
		foreach ( array( 'rank-math', 'yoast-seo-premium', 'aioseo', 'seopress', 'siteseo', 'slim-seo' ) as $id ) {
			$this->assertArrayHasKey( $id, $sources );
			$this->assertSame( 0, $sources[ $id ]->detect(), "$id finds nothing on a clean site." );
			$this->assertSame( 0, $sources[ $id ]->detect_404(), "$id finds no 404 log on a clean site." );
		}
		$this->assertNotSame( '', $sources['yoast-seo-premium']->notes() );
		$this->assertNotSame( '', $sources['aioseo']->notes() );
	}

	/**
	 * Rank Math's tables: one row per redirect with a serialized list of sources.
	 */
	private function rank_math_fixture(): void {
		// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- fixture in Rank Math's format.
		// Rank Math runs stripslashes() on regex patterns before matching, so they are stored slashed.
		$sources = static fn( array ...$entries ) => serialize(
			array_map(
				static fn( $s ) => array(
					'ignore'     => $s[2] ?? '',
					'pattern'    => $s[0],
					'comparison' => $s[1],
				),
				$entries
			)
		);
		$this->insert(
			'rank_math_redirections',
			array(
				array(
					'sources'     => $sources( array( 'old-page', 'exact', 'case' ) ),
					'url_to'      => home_url( '/new-page' ),
					'header_code' => 301,
					'updated'     => '2026-10-05 10:00:00',
				),
				array(
					'sources'     => $sources( array( 'promo', 'contains' ), array( 'shop', 'start' ), array( '.html', 'end' ), array( '(unclosed', 'regex' ) ),
					'url_to'      => home_url( '/sale' ),
					'header_code' => 302,
					'status'      => 'inactive',
					'updated'     => '2026-10-04 10:00:00',
				),
				array(
					'sources'     => $sources( array( '^blog/(\\\\d+)$', 'regex' ) ),
					'url_to'      => home_url( '/news/$1' ),
					'header_code' => 307,
					'updated'     => '2026-10-03 10:00:00',
				),
				array(
					'sources'     => $sources( array( 'gone', 'exact' ) ),
					'url_to'      => '',
					'header_code' => 410,
				),
				array(
					'sources'     => $sources( array( 'trashed', 'exact' ) ),
					'url_to'      => home_url( '/x' ),
					'header_code' => 301,
					'status'      => 'trashed',
				),
				array(
					'sources'     => $sources( array( 'bad-request', 'exact' ) ),
					'url_to'      => home_url( '/x' ),
					'header_code' => 400,
				),
				array(
					'sources'     => 'not serialized',
					'url_to'      => home_url( '/x' ),
					'header_code' => 301,
				),
			)
		);
		// phpcs:enable
		$this->insert(
			'rank_math_404_logs',
			array(
				array(
					'uri'            => 'missing',
					'accessed'       => '2026-10-01 10:00:00',
					'times_accessed' => 3,
				),
				array(
					'uri'      => 'missing',
					'accessed' => '2026-10-02 10:00:00',
					'referer'  => 'https://ref.example/',
				),
				array(
					'uri'      => 'other?x=1',
					'accessed' => '2026-10-03 10:00:00',
				),
			)
		);
	}

	public function test_rank_math_splits_sources_and_maps_comparisons(): void {
		$this->rank_math_fixture();
		$source = Importer::source( 'rank-math' );
		$this->assertSame( 6, $source->detect(), 'Trashed rows are left out.' );
		$this->assertSame( 2, $source->detect_404() );
		$this->assertFalse( $source->drops_data() );

		$dry = Importer::run( $source, 'redirects', 0, 500, true );
		$this->assertSame( 6, $dry['processed'] );
		$this->assertSame( 6, $dry['created'], 'The row with four sources gives three redirects.' );
		$this->assertSame( 3, $dry['skipped'] );
		$this->assertSame( 0, Redirect_Store::count() );

		$totals = Importer::run_all( $source );
		$this->assertSame( 6, $totals['created'] );
		$this->assertSame( 2, $totals['errors'] );
		$rows = $this->imported();
		$this->assertSame( '/new-page', $rows['/old-page']['target'] );
		$this->assertTrue( $rows['/old-page']['ignore_case'] );
		$this->assertSame( 'pass', $rows['/old-page']['query_mode'] );
		$this->assertSame( 0, $rows['/old-page']['position'], 'Last updated comes first, as Rank Math matches.' );
		$this->assertSame( 'regex', $rows['promo']['match_type'] );
		$this->assertFalse( $rows['promo']['ignore_case'] );
		$this->assertFalse( $rows['promo']['enabled'] );
		$this->assertSame( 302, $rows['promo']['status_code'] );
		$this->assertArrayHasKey( '^/shop', $rows );
		$this->assertArrayHasKey( '\.html$', $rows );
		$this->assertSame( 307, $rows['^/blog/(\d+)$']['status_code'] );
		$this->assertSame( '/news/$1', $rows['^/blog/(\d+)$']['target'] );
		$this->assertSame( 'none', $rows['/gone']['target_type'] );
		$this->assertSame( 'import:rank-math', $rows['/gone']['origin'] );

		$errors = $this->errors();
		$this->assertSame( 4, $errors['/missing']['hits'] );
		$this->assertSame( '2026-10-01 10:00:00', $errors['/missing']['first_seen'] );
		$this->assertArrayHasKey( '/other?x=1', $errors );
	}

	public function test_yoast_seo_premium_from_the_option(): void {
		$this->set_permalink_structure( '/%postname%/' );
		update_option(
			'wpseo-premium-redirects-base',
			array(
				'old'            => array(
					'origin' => 'old',
					'url'    => 'new',
					'type'   => 301,
					'format' => 'plain',
				),
				'^/blog/(.*)'    => array(
					'origin' => '^/blog/(.*)',
					'url'    => '/news/$1',
					'type'   => '302',
					'format' => 'regex',
				),
				'^category/(.*)' => array(
					'origin' => '^category/(.*)',
					'url'    => 'topics/$1',
					'type'   => 301,
					'format' => 'regex',
				),
				'gone'           => array(
					'origin' => 'gone',
					'url'    => '',
					'type'   => 410,
					'format' => 'plain',
				),
				'search?q=1'     => array(
					'origin' => 'search?q=1',
					'url'    => 'https://example.com/find',
					'type'   => 307,
					'format' => 'plain',
				),
				'not-found'      => array(
					'origin' => 'not-found',
					'url'    => '',
					'type'   => 404,
					'format' => 'plain',
				),
				'broken'         => 'broken',
			)
		);
		$source = Importer::source( 'yoast-seo-premium' );
		$this->assertSame( 7, $source->detect() );
		$this->assertSame( 0, $source->detect_404() );
		$totals = Importer::run_all( $source );
		$this->assertSame( 5, $totals['created'] );
		$this->assertSame( 2, $totals['skipped'] );
		$rows = $this->imported();
		// Yoast sends "new" as /new/ when the permalinks end in a slash; one redirect, no second hop.
		$this->assertSame( '/new/', $rows['/old']['target'] );
		$this->assertSame( 'regex', $rows['^/blog/(.*)']['match_type'] );
		$this->assertSame( 302, $rows['^/blog/(.*)']['status_code'] );
		$this->assertFalse( $rows['^/blog/(.*)']['ignore_case'], 'Yoast matches a regex case-sensitive.' );
		$this->assertSame( '/news/$1', $rows['^/blog/(.*)']['target'], 'A capture at the end may be a file.' );
		// On a site at the root, Yoast tests "^category/" against "/category/…": it never matched, and still does not.
		$this->assertSame( '^category/(.*)', $rows['^category/(.*)']['source'] );
		$this->assertSame( 410, $rows['/gone']['status_code'] );
		$this->assertSame( 'exact', $rows['/search?q=1']['query_mode'] );
		$this->assertSame( 'https://example.com/find', $rows['/search?q=1']['target'] );
	}

	public function test_yoast_targets_get_the_slash_yoast_adds(): void {
		$this->set_permalink_structure( '/%postname%/' );
		$target = array( Fair\Redirect\Import\Sources\Yoast_Seo_Premium::class, 'target' );
		$this->assertSame( '/about/', $target( 'about' ) );
		$this->assertSame( '/', $target( '/' ) );
		$this->assertSame( '/shop/?p=1', $target( 'shop/?p=1' ) );
		$this->assertSame( '/files/plan.pdf', $target( 'files/plan.pdf' ) );
		$this->assertSame( '/page#top', $target( 'page#top' ) );
		$this->assertSame( 'https://example.com/a', $target( 'https://example.com/a' ) );
		$this->assertSame( '', $target( '' ) );
		$this->set_permalink_structure( '/%postname%' );
		$this->assertSame( '/about', $target( 'about' ) );
	}

	public function test_aioseo_maps_flags_and_custom_rules(): void {
		$this->insert(
			'aioseo_redirects',
			array(
				array(
					'source_url'   => '/old',
					'target_url'   => '/new',
					'type'         => 301,
					'query_param'  => 'exact',
					'group'        => 'manual',
					'ignore_slash' => 0,
					'ignore_case'  => 0,
				),
				array(
					'source_url' => '^/blog/(.*)',
					'target_url' => '/news/$1',
					'type'       => 302,
					'regex'      => 1,
				),
				array(
					'source_url' => '^shop/(.*)',
					'target_url' => '/store/$1',
					'type'       => 301,
					'regex'      => 1,
				),
				array(
					'source_url' => '/gone',
					'target_url' => '',
					'type'       => 410,
					'enabled'    => 0,
				),
				array(
					'source_url'   => '/members',
					'target_url'   => '/login',
					'type'         => 301,
					'custom_rules' => '[{"type":"login","value":"loggedin"}]',
				),
				array(
					'source_url'   => '/staff',
					'target_url'   => '/intranet',
					'type'         => 302,
					'group'        => 'modified',
					'custom_rules' => '[{"type":"role","value":["editor"]}]',
				),
				array(
					'source_url'   => '/cleared',
					'target_url'   => '/new',
					'type'         => 301,
					'custom_rules' => '[{"type":null,"value":null}]',
				),
				array(
					'source_url'   => '/team',
					'target_url'   => '/intranet',
					'type'         => 302,
					'custom_rules' => '[{"type":"role","value":["editor","author"]}]',
				),
				array(
					'source_url'   => '/office',
					'target_url'   => '/intranet',
					'type'         => 302,
					'custom_rules' => '[{"type":"ip","value":["10.0.0.1"]}]',
				),
				array(
					'source_url' => '/not-found',
					'target_url' => '',
					'type'       => 404,
				),
				array(
					'source_url' => '/proxy',
					'target_url' => '/elsewhere',
					'type'       => 0,
				),
				array(
					'source_url'  => '/campaign',
					'target_url'  => '/landing',
					'type'        => 301,
					'query_param' => 'utm',
				),
			)
		);
		$this->insert(
			'aioseo_redirects_404_logs',
			array(
				array(
					'url'      => '/missing',
					'referrer' => 'https://ref.example/',
					'created'  => '2026-10-01 10:00:00',
				),
				array(
					'url'     => '/missing',
					'created' => '2026-10-02 10:00:00',
				),
				array(
					'url'     => '/other',
					'created' => '2026-10-03 10:00:00',
				),
			)
		);
		$source = Importer::source( 'aioseo' );
		$this->assertSame( 12, $source->detect() );
		$this->assertSame( 2, $source->detect_404() );
		$totals = Importer::run_all( $source );
		$this->assertSame( 7, $totals['created'] );
		$this->assertSame( 5, $totals['skipped'] );
		$this->assertSame( 2, $totals['errors'] );
		$rows = $this->imported();
		$this->assertFalse( $rows['/old']['ignore_case'] );
		$this->assertFalse( $rows['/old']['ignore_slash'] );
		$this->assertSame( 'exact', $rows['/old']['query_mode'] );
		$this->assertSame( '', $rows['/old']['group_name'] );
		$this->assertTrue( $rows['/cleared']['ignore_slash'] );
		$this->assertSame( 'ignore', $rows['/cleared']['query_mode'] );
		$this->assertSame( array(), $rows['/cleared']['conditions'] );
		$this->assertSame( 'regex', $rows['^/blog/(.*)']['match_type'] );
		$this->assertSame( 'regex', $rows['^/shop/(.*)']['match_type'] );
		$this->assertFalse( $rows['/gone']['enabled'] );
		$this->assertSame( 410, $rows['/gone']['status_code'] );
		$this->assertSame( array( 'login', 'in' ), array( $rows['/members']['conditions'][0]['type'], $rows['/members']['conditions'][0]['value'] ) );
		$this->assertSame( array( 'role', 'editor' ), array( $rows['/staff']['conditions'][0]['type'], $rows['/staff']['conditions'][0]['value'] ) );
		$this->assertSame( 'Modified posts', $rows['/staff']['group_name'] );
		foreach ( array( '/team', '/office', '/not-found', '/proxy', '/campaign' ) as $skipped ) {
			$this->assertArrayNotHasKey( $skipped, $rows );
		}
		$this->assertStringContainsString(
			'Pass through',
			$source->map(
				array(
					'source_url' => '/proxy',
					'type'       => 0,
				)
			)['skip'] ?? ''
		);
		foreach ( array( '{"type":"login","value":"loggedin"}', '["login"]', '[{"type":"","value":"loggedin"}]', '[{"type":null,"value":null},{"value":"editor"}]' ) as $malformed ) {
			$this->assertArrayHasKey(
				'skip',
				$source->map(
					array(
						'source_url'   => '/malformed',
						'type'         => 301,
						'custom_rules' => $malformed,
					)
				),
				$malformed
			);
		}
		$this->assertStringContainsString(
			'customer',
			$source->map(
				array(
					'source_url'   => '/shop-only',
					'type'         => 301,
					'custom_rules' => '[{"type":"role","value":["customer"]}]',
				)
			)['skip'] ?? ''
		);
		$this->assertStringContainsString(
			'UTM',
			$source->map(
				array(
					'source_url'  => '/campaign',
					'type'        => 301,
					'query_param' => 'utm',
				)
			)['skip'] ?? ''
		);
		$errors = $this->errors();
		$this->assertSame( 2, $errors['/missing']['hits'] );
		$this->assertSame( 'https://ref.example/', $errors['/missing']['referrer'] );
	}

	public function test_seopress_reads_the_manager_posts_terms_and_the_404_log(): void {
		$meta = static fn( string $type, string $value, array $more = array() ) => array(
			'_seopress_redirections_enabled' => 'yes',
			'_seopress_redirections_type'    => $type,
			'_seopress_redirections_value'   => $value,
		) + $more;
		$this->post(
			array(
				'post_type'  => 'seopress_404',
				'post_title' => 'old-page',
			),
			$meta( '301', '/new-page', array( '_seopress_redirections_param' => 'with_ignored_param' ) )
		);
		$this->post(
			array(
				'post_type'   => 'seopress_404',
				'post_title'  => '/draft',
				'post_status' => 'draft',
			),
			$meta( '302', '/x' )
		);
		$this->post(
			array(
				'post_type'  => 'seopress_404',
				'post_title' => '^blog/(.*)$',
			),
			$meta( '301', '/news/$1', array( '_seopress_redirections_enabled_regex' => 'yes' ) )
		);
		$this->post(
			array(
				'post_type'  => 'seopress_404',
				'post_title' => 'gone',
			),
			$meta( '410', '' )
		);
		$this->post(
			array(
				'post_type'  => 'seopress_404',
				'post_title' => 'members',
			),
			$meta( '302', '/dashboard', array( '_seopress_redirections_logged_status' => 'only_logged_in' ) )
		);
		$this->post(
			array(
				'post_type'   => 'seopress_404',
				'post_title'  => 'trashed',
				'post_status' => 'trash',
			),
			$meta( '301', '/x' )
		);
		$this->post(
			array(
				'post_type'  => 'seopress_404',
				'post_title' => 'missing-page',
			),
			array()
		);
		$this->post( array( 'post_name' => 'moved' ), $meta( '301', 'https://example.com/elsewhere' ) );
		$this->post(
			array(
				'post_name'   => 'unpublished',
				'post_status' => 'draft',
			),
			$meta( '301', '/x' )
		);
		create_initial_taxonomies(); // Term links follow the permalink structure of set_up().
		$term = self::factory()->category->create( array( 'slug' => 'old-category' ) );
		foreach ( $meta( '307', '/category-target' ) as $key => $value ) {
			update_term_meta( $term, $key, $value );
		}

		$source = Importer::source( 'seopress' );
		$this->assertSame( 8, $source->detect(), 'Five manager entries, two posts, one term.' );
		$this->assertSame( 1, $source->detect_404() );
		$totals = Importer::run_all( $source );
		$this->assertSame( 7, $totals['created'] );
		$this->assertSame( 1, $totals['skipped'], 'The draft post has no URL.' );
		$this->assertSame( 1, $totals['errors'] );

		$rows = $this->imported();
		$this->assertSame( '/new-page', $rows['/old-page']['target'] );
		$this->assertSame( 'pass', $rows['/old-page']['query_mode'] );
		$this->assertFalse( $rows['/draft']['enabled'] );
		$this->assertSame( 'exact', $rows['/draft']['query_mode'] );
		$this->assertSame( 'regex', $rows['^/blog/(.*)$']['match_type'] );
		$this->assertSame( 'none', $rows['/gone']['target_type'] );
		$this->assertSame( 'login', $rows['/members']['conditions'][0]['type'] );
		$this->assertSame( 'in', $rows['/members']['conditions'][0]['value'] );
		$this->assertSame( 'https://example.com/elsewhere', $rows['/moved/']['target'] );
		$this->assertSame( 'ignore', $rows['/moved/']['query_mode'] );
		$this->assertSame( 307, $rows['/category/old-category/']['status_code'] );
		$this->assertArrayNotHasKey( '/trashed', $rows );
		$this->assertArrayHasKey( '/missing-page', $this->errors() );
	}

	public function test_siteseo_reads_post_meta_with_its_prefix(): void {
		$this->post(
			array( 'post_name' => 'site-page' ),
			array(
				'_siteseo_redirections_enabled'       => '1',
				'_siteseo_redirections_type'          => '301',
				'_siteseo_redirections_value'         => '/target',
				'_siteseo_redirections_logged_status' => 'only_not_logged_in',
			)
		);
		$this->post(
			array( 'post_name' => 'seopress-page' ),
			array(
				'_seopress_redirections_enabled' => 'yes',
				'_seopress_redirections_type'    => '301',
				'_seopress_redirections_value'   => '/target',
			)
		);
		$source = Importer::source( 'siteseo' );
		$this->assertSame( 1, $source->detect() );
		$this->assertSame( 0, $source->detect_404() );
		$totals = Importer::run_all( $source );
		$this->assertSame( 1, $totals['created'] );
		$rows = $this->imported();
		$this->assertSame( 'out', $rows['/site-page/']['conditions'][0]['value'] );
		$this->assertSame( 'import:siteseo', $rows['/site-page/']['origin'] );
	}

	public function test_slim_seo_reads_the_option_old_permalinks_and_the_404_log(): void {
		$post = $this->post( array( 'post_name' => 'current' ), array() );
		add_post_meta( $post, '_ss_old_permalink', 'previous-slug' );
		update_option( 'slim_seo', array( 'case_sensitive' => 1 ) );
		update_option(
			'ss_redirects',
			array(
				'6a1' => array(
					'from'             => 'old-page',
					'to'               => '/new-page',
					'type'             => 301,
					'condition'        => 'exact-match',
					'enable'           => true,
					'ignoreParameters' => false,
					'note'             => 'Moved',
				),
				'6a2' => array(
					'from'             => 'shop',
					'to'               => '/store',
					'type'             => 302,
					'condition'        => 'start-with',
					'enable'           => true,
					'ignoreParameters' => true,
				),
				'6a3' => array(
					'from'      => '^blog/(\d+)$',
					'to'        => '/news/$1',
					'type'      => 307,
					'condition' => 'regex',
					'enable'    => true,
				),
				'6a4' => array(
					'from'      => 'gone',
					'to'        => '',
					'type'      => 410,
					'condition' => 'exact-match',
					'enable'    => false,
				),
				'6a5' => array(
					'from'      => '(broken',
					'to'        => '/x',
					'type'      => 301,
					'condition' => 'regex',
					'enable'    => true,
				),
			)
		);
		$this->insert(
			'slim_seo_404',
			array(
				array(
					'url'        => 'missing',
					'hit'        => 5,
					'created_at' => '2026-10-01 10:00:00',
					'updated_at' => '2026-10-04 10:00:00',
				),
			)
		);
		$source = Importer::source( 'slim-seo' );
		$this->assertSame( 6, $source->detect() );
		$this->assertSame( 1, $source->detect_404() );

		$first = Importer::run( $source, 'redirects', 0, 4 );
		$this->assertFalse( $first['done'] );
		$second = Importer::run( $source, 'redirects', $first['next'], 4 );
		$this->assertTrue( $second['done'] );
		$this->assertSame( 5, $first['created'] + $second['created'], 'The batches meet between option and meta.' );
		$this->assertSame( 1, $second['skipped'] );
		Importer::run( $source, '404s', 0, 500 );

		$rows = $this->imported();
		$this->assertSame( 'Moved', $rows['/old-page']['note'] );
		$this->assertFalse( $rows['/old-page']['ignore_case'], 'Case-sensitive in the settings.' );
		$this->assertSame( 'exact', $rows['/old-page']['query_mode'] );
		$this->assertSame( 'ignore', $rows['^/shop']['query_mode'] );
		$this->assertSame( 1, $rows['^/shop']['position'] );
		$this->assertTrue( $rows['^/blog/(\d+)$']['ignore_case'] );
		$this->assertFalse( $rows['/gone']['enabled'] );
		$this->assertSame( 410, $rows['/gone']['status_code'] );
		$this->assertSame( 'post', $rows['/previous-slug']['target_type'] );
		$this->assertSame( $post, $rows['/previous-slug']['target_id'] );
		$this->assertSame( 'not_found', $rows['/previous-slug']['conditions'][0]['type'] );
		$this->assertSame( 5, $this->errors()['/missing']['hits'] );
	}
}
