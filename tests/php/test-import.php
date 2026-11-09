<?php
/**
 * Import framework and export: dry run, batches, duplicates, undo, file rows, server formats, and the
 * reference sources Redirection (tables), Safe Redirect Manager (post type) and Simple 301 Redirects
 * (option).
 *
 * @package Fair\Redirect
 */

use Fair\Redirect\Error_Store;
use Fair\Redirect\Import\Exporter;
use Fair\Redirect\Import\Importer;
use Fair\Redirect\Import\Source;
use Fair\Redirect\Redirect_Store;

/**
 * Tests for src/import/.
 */
class Test_Import extends WP_UnitTestCase {

	/** Fixture tables of other plugins: name without prefix => CREATE TABLE with {table}. */
	const TABLES = array(
		'redirection_items'  => "CREATE TABLE {table} (id int unsigned NOT NULL AUTO_INCREMENT, url mediumtext NOT NULL, match_url varchar(2000), match_data text, regex int unsigned NOT NULL DEFAULT 0, position int unsigned NOT NULL DEFAULT 0, last_count int unsigned NOT NULL DEFAULT 0, last_access datetime, group_id int NOT NULL DEFAULT 0, status varchar(10) NOT NULL DEFAULT 'enabled', action_type varchar(20) NOT NULL, action_code int unsigned NOT NULL, action_data mediumtext, match_type varchar(20) NOT NULL, title text, PRIMARY KEY (id))",
		'redirection_groups' => "CREATE TABLE {table} (id int unsigned NOT NULL AUTO_INCREMENT, name varchar(50) NOT NULL, tracking int NOT NULL DEFAULT 1, module_id int unsigned NOT NULL DEFAULT 0, status varchar(10) NOT NULL DEFAULT 'enabled', position int unsigned NOT NULL DEFAULT 0, PRIMARY KEY (id))",
		'redirection_404'    => 'CREATE TABLE {table} (id int unsigned NOT NULL AUTO_INCREMENT, created datetime NOT NULL, url mediumtext NOT NULL, referrer varchar(255), PRIMARY KEY (id))',
	);

	/**
	 * Creates the fixture tables once, outside the per-test transaction: CREATE TABLE would commit it, and
	 * SHOW TABLES does not list the temporary tables the test suite would make instead.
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
	 * Redirection's tables with a few rows.
	 */
	private function redirection_fixture(): void {
		global $wpdb;
		$items  = $wpdb->prefix . 'redirection_items';
		$groups = $wpdb->prefix . 'redirection_groups';
		$log    = $wpdb->prefix . 'redirection_404';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery -- test fixture.
		$wpdb->insert(
			$groups,
			array(
				'name'      => 'Redirections',
				'module_id' => 1,
			)
		);
		$wordpress = $wpdb->insert_id;
		$wpdb->insert(
			$groups,
			array(
				'name'      => 'Apache',
				'module_id' => 2,
			)
		);
		$apache = $wpdb->insert_id;
		// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- fixture in Redirection's format.
		$rows = array(
			array( '/old', 0, 'url', 'url', 301, '/new', null, 1, 'Plain' ),
			array( '^/product/(\d+)$', 1, 'url', 'url', 302, '/shop/$1', null, 1, '' ),
			array( '/gone', 0, 'error', 'url', 410, '', null, 1, '' ),
			array( '/error-404', 0, 'error', 'url', 404, '', null, 1, '' ),
			array( '/pass', 0, 'pass', 'url', 0, '/elsewhere', null, 1, '' ),
			array(
				'/members',
				0,
				'url',
				'login',
				301,
				serialize(
					array(
						'logged_in'  => '/dashboard',
						'logged_out' => '/login',
					)
				),
				null,
				1,
				'',
			),
			array( '/case', 0, 'url', 'url', 301, '/x', '{"source":{"flag_case":false,"flag_query":"pass"}}', 1, '' ),
			array( '/apache', 0, 'url', 'url', 301, '/x', null, 2, '' ),
		);
		// phpcs:enable WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		foreach ( $rows as $row ) {
			$wpdb->insert(
				$items,
				array(
					'url'         => $row[0],
					'regex'       => $row[1],
					'action_type' => $row[2],
					'match_type'  => $row[3],
					'action_code' => $row[4],
					'action_data' => $row[5],
					'match_data'  => $row[6],
					'group_id'    => 2 === $row[7] ? $apache : $wordpress,
					'title'       => $row[8],
				)
			);
		}
		foreach ( array( '/missing', '/missing', '/other' ) as $url ) {
			$wpdb->insert(
				$log,
				array(
					'created' => '2026-10-01 10:00:00',
					'url'     => $url,
				)
			);
		}
		// phpcs:enable
		update_option(
			'redirection_options',
			array(
				'flag_case'     => true,
				'flag_trailing' => true,
				'flag_query'    => 'exact',
			)
		);
	}

	public function test_sources_are_registered_with_unique_ids(): void {
		$sources = Importer::sources();
		$this->assertArrayHasKey( 'redirection', $sources );
		$this->assertArrayHasKey( 'safe-redirect-manager', $sources );
		$this->assertArrayHasKey( 'simple-301-redirects', $sources );
		foreach ( $sources as $id => $source ) {
			$this->assertMatchesRegularExpression( '/^[a-z0-9-]+$/', $id );
			$this->assertSame( $id, $source->id() );
		}
	}

	public function test_nothing_is_detected_on_a_clean_site(): void {
		$this->assertSame( array(), Importer::detect() );
	}

	public function test_redirection_dry_run_counts_without_writing(): void {
		$this->redirection_fixture();
		$source = Importer::source( 'redirection' );
		$this->assertSame( 8, $source->detect() );
		$this->assertSame( 2, $source->detect_404() );
		$result = Importer::run( $source, 'redirects', 0, 500, true );
		$this->assertSame( 0, Redirect_Store::count() );
		$this->assertSame( 8, $result['processed'] );
		$this->assertSame( 7, $result['created'], 'Six rows, the login row becomes two redirects.' );
		$this->assertSame( 2, $result['skipped'] );
		$this->assertTrue( $result['done'] );
	}

	public function test_redirection_import_maps_types_flags_and_conditions(): void {
		$this->redirection_fixture();
		$totals = Importer::run_all( Importer::source( 'redirection' ) );
		$this->assertSame( 7, $totals['created'] );
		$this->assertSame( 2, $totals['errors'] );
		$rows = array();
		foreach ( Redirect_Store::query() as $row ) {
			$rows[ $row['source'] . ( $row['conditions'] ? '+c' : '' ) ] = $row;
		}
		$this->assertSame( 'regex', $rows['^/product/(\d+)$']['match_type'] );
		$this->assertSame( 302, $rows['^/product/(\d+)$']['status_code'] );
		$this->assertSame( 410, $rows['/gone']['status_code'] );
		$this->assertSame( 'Plain', $rows['/old']['note'] );
		$this->assertSame( 'Redirections', $rows['/old']['group_name'] );
		$this->assertSame( 'login', $rows['/members+c']['conditions'][0]['type'] );
		$this->assertSame( '/login', $rows['/members']['target'] );
		$this->assertFalse( $rows['/case']['ignore_case'] );
		$this->assertSame( 'pass', $rows['/case']['query_mode'] );
		$this->assertFalse( $rows['/apache']['enabled'], 'Rules of an Apache group never ran in PHP.' );
		$this->assertSame( 'import:redirection', $rows['/old']['origin'] );
		$this->assertSame( 2, Error_Store::count() );
	}

	public function test_a_redirection_role_rule_for_a_missing_role_is_skipped_with_a_reason(): void {
		global $wpdb;
		$this->redirection_fixture();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- test fixture in Redirection's format.
		foreach ( array(
			'/staff' => 'editor',
			'/club'  => 'customer',
		) as $url => $role ) {
			$wpdb->insert(
				$wpdb->prefix . 'redirection_items',
				array(
					'url'         => $url,
					'regex'       => 0,
					'action_type' => 'url',
					'match_type'  => 'role',
					'action_code' => 301,
					'action_data' => serialize(
						array(
							'role'        => $role,
							'url_from'    => '/inside',
							'url_notfrom' => '',
						)
					),
					'group_id'    => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE module_id = 1', $wpdb->prefix . 'redirection_groups' ) ),
				)
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		$totals  = Importer::run_all( Importer::source( 'redirection' ) );
		$sources = array_column( Redirect_Store::query(), 'conditions', 'source' );
		$this->assertSame( 'editor', $sources['/staff'][0]['value'] );
		$this->assertArrayNotHasKey( '/club', $sources, 'Never imported as an administrator-only redirect.' );
		$this->assertNotEmpty( array_filter( array_keys( $totals['reasons'] ), static fn( $reason ) => str_contains( $reason, 'customer' ) ) );
	}

	public function test_a_second_import_finds_everything_present_and_undo_removes_exactly_the_import(): void {
		$this->redirection_fixture();
		Redirect_Store::insert(
			array(
				'source' => '/manual',
				'target' => '/x',
			)
		);
		$source = Importer::source( 'redirection' );
		Importer::run_all( $source );
		$again = Importer::run_all( $source );
		$this->assertSame( 0, $again['created'] );
		$this->assertSame( 7, $again['exists'] );
		$this->assertSame( 7, Importer::undo( 'import:redirection' ) );
		$this->assertSame( array( '/manual' ), array_column( Redirect_Store::query(), 'source' ) );
	}

	public function test_batches_continue_where_the_last_one_stopped(): void {
		$this->redirection_fixture();
		$source = Importer::source( 'redirection' );
		$first  = Importer::run( $source, 'redirects', 0, 3 );
		$this->assertSame( 3, $first['next'] );
		$this->assertFalse( $first['done'] );
		$second = Importer::run( $source, 'redirects', $first['next'], 10 );
		$this->assertTrue( $second['done'] );
		$this->assertSame( 7, Redirect_Store::count() );
	}

	public function test_safe_redirect_manager_from_posts(): void {
		$add = static function ( array $meta, string $status = 'publish' ): int {
			$id = self::factory()->post->create(
				array(
					'post_type'   => 'redirect_rule',
					'post_status' => $status,
				)
			);
			foreach ( $meta as $key => $value ) {
				update_post_meta( $id, $key, $value );
			}
			return $id;
		};
		$add(
			array(
				'_redirect_rule_from'        => '/old/*',
				'_redirect_rule_to'          => '/new/*',
				'_redirect_rule_status_code' => '301',
			)
		);
		$add(
			array(
				'_redirect_rule_from'        => '/draft',
				'_redirect_rule_to'          => '/x?a=1&#038;b=2',
				'_redirect_rule_status_code' => '307',
			),
			'draft'
		);
		$add(
			array(
				'_redirect_rule_from'        => '/forbidden',
				'_redirect_rule_status_code' => '403',
			)
		);
		$source = Importer::source( 'safe-redirect-manager' );
		$this->assertSame( 3, $source->detect() );
		$totals = Importer::run_all( $source );
		$this->assertSame( 2, $totals['created'] );
		$rows = array_column( Redirect_Store::query(), null, 'source' );
		$this->assertSame( 'wildcard', $rows['/old/*']['match_type'] );
		$this->assertFalse( $rows['/draft']['enabled'] );
		$this->assertSame( '/x?a=1&b=2', $rows['/draft']['target'] );
	}

	public function test_simple_301_redirects_from_the_option(): void {
		update_option(
			'301_redirects',
			array(
				'/old-page' => '/new-page',
				'old/'      => 'https://example.com/elsewhere',
				'/blog/*'   => '/news/*',
			)
		);
		$source = Importer::source( 'simple-301-redirects' );
		$this->assertSame( 3, $source->detect() );
		$dry = Importer::run( $source, 'redirects', 0, 500, true );
		$this->assertSame( 2, $dry['created'] );
		$this->assertSame( 1, $dry['skipped'], 'Wildcards are off by default.' );
		update_option( '301_redirects_wildcard', 'true' );
		Importer::run_all( $source );
		$rows = array_column( Redirect_Store::query(), null, 'source' );
		$this->assertSame( '/old/', $rows['/old/']['source'] );
		$this->assertFalse( $rows['/old-page']['ignore_case'] );
		$this->assertSame( 'wildcard', $rows['/blog/*']['match_type'] );
	}

	public function test_file_rows_round_trip_through_csv_columns_and_json(): void {
		$post = self::factory()->post->create();
		Redirect_Store::insert(
			array(
				'source'     => '/a',
				'target'     => '/b',
				'group_name' => 'Group',
				'note'       => '=HYPERLINK("x")',
				'conditions' => array(
					array(
						'type'  => 'device',
						'value' => 'mobile',
					),
				),
			)
		);
		Redirect_Store::insert(
			array(
				'source'      => '/to-post',
				'target_type' => 'post',
				'target_id'   => $post,
			)
		);
		$json = json_decode( Exporter::export( 'json' )['content'], true );
		$csv  = Exporter::export( 'csv' )['content'];
		$this->assertStringContainsString( "\"'=HYPERLINK", $csv, 'Formula cells are neutralised.' );

		Redirect_Store::delete( array_column( Redirect_Store::query(), 'id' ) );
		$result = Importer::items( Importer::file_items( $json['redirects'] ), 'import-file', 0, 10, false, 2 );
		$this->assertSame( 2, $result['created'] );
		$rows = array_column( Redirect_Store::query(), null, 'source' );
		$this->assertSame( 'Group', $rows['/a']['group_name'] );
		$this->assertSame( 'mobile', $rows['/a']['conditions'][0]['value'] );
		$this->assertSame( 'url', $rows['/to-post']['target_type'], 'A post of another site becomes its URL.' );
	}

	public function test_importing_a_404_log_twice_does_not_count_hits_twice(): void {
		$entry = array(
			'url'  => '/twice',
			'hits' => 10,
		);
		Error_Store::merge( $entry );
		Error_Store::merge( $entry );
		$this->assertSame( 10, Error_Store::query()[0]['hits'] );
		Error_Store::record( '/twice' );
		Error_Store::merge( $entry );
		$this->assertSame( 11, Error_Store::query()[0]['hits'], 'Local hits stay.' );
	}

	public function test_csv_records_keep_line_breaks_inside_quotes(): void {
		Redirect_Store::insert(
			array(
				'source' => '/note',
				'target' => '/x',
				'note'   => "line one\nline two",
			)
		);
		$records = Importer::csv_records( "\xEF\xBB\xBF" . Exporter::export( 'csv' )['content'] );
		$this->assertCount( 2, $records );
		$header = array_flip( $records[0] );
		$this->assertSame( "line one\nline two", $records[1][ $header['note'] ] );
	}

	public function test_the_dry_run_lists_every_item_and_the_chosen_ones_import(): void {
		update_option(
			'301_redirects',
			array(
				'/a'    => '/b',
				'/c'    => '/d',
				'/same' => '/same',
			)
		);
		$source = Importer::source( 'simple-301-redirects' );
		$dry    = Importer::run( $source, 'redirects', 0, 500, true );
		$this->assertSame( array( 'new', 'new', 'skipped' ), array_column( $dry['items'], 'status' ) );
		$this->assertNull( $dry['items'][2]['item'], 'Skipped items cannot be chosen.' );
		$this->assertSame( 0, Redirect_Store::count() );

		// Only the second one is chosen; it comes in with the source's origin, so undo removes it.
		$result = Importer::items( array( $dry['items'][1]['item'] ), 'import:simple-301-redirects', 0, 1, false, 1 );
		$this->assertSame( 1, $result['created'] );
		$this->assertSame( array( '/c' ), array_column( Redirect_Store::query(), 'source' ) );
		$this->assertSame( 1, Importer::undo( 'import:simple-301-redirects' ) );
	}

	public function test_chosen_items_go_through_validation_and_the_capability(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the REST test pattern of WordPress core.
		do_action( 'rest_api_init', $wp_rest_server );
		fair_redirect_grant_capability();
		$request = new WP_REST_Request( 'POST', '/fair-redirect/v1/import/simple-301-redirects/items' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'items' => array(
						array(
							'source' => '/ok',
							'target' => '/x',
						),
						array(
							'source'     => '/(bad',
							'match_type' => 'regex',
							'target'     => '/x',
						),
					),
				)
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, rest_do_request( $request )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$data = rest_do_request( $request )->get_data();
		$this->assertSame( 1, $data['created'] );
		$this->assertSame( 1, $data['skipped'] );
		$this->assertSame( 'import:simple-301-redirects', Redirect_Store::query()[0]['origin'] );
	}

	public function test_the_dry_run_does_not_show_titles_of_private_posts(): void {
		$private = self::factory()->post->create(
			array(
				'post_status' => 'private',
				'post_title'  => 'Secret plans',
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$dry = Importer::items(
			array(
				array(
					'source'      => '/peek',
					'target_type' => 'post',
					'target_id'   => $private,
				),
			),
			'import-file',
			0,
			1,
			true,
			1
		);
		$this->assertStringNotContainsString( 'Secret', (string) wp_json_encode( $dry ) );
	}

	public function test_a_plugin_that_still_redirects_after_the_import_is_named_with_how_to_turn_it_off(): void {
		update_option( '301_redirects', array( '/still' => '/new' ) );
		update_option( 'active_plugins', array( 'simple-301-redirects/wp-simple-301-redirects.php' ) );
		$source = Importer::source( 'simple-301-redirects' );
		$this->assertTrue( $source->active() );
		$this->assertSame( array(), Importer::still_active(), 'Nothing imported yet.' );
		Importer::run_all( $source );
		$still = Importer::still_active();
		$this->assertSame( 'simple-301-redirects', $still[0]['id'] );
		$this->assertSame( 1, $still[0]['redirects'] );
		$this->assertStringContainsString( 'Deactivate Simple 301 Redirects', $still[0]['turn_off'] );
		$this->assertSame( admin_url( 'plugins.php' ), $still[0]['turn_off_url'] );
		update_option( 'active_plugins', array() );
		$this->assertSame( array(), Importer::still_active(), 'Deactivated: nothing redirects anymore.' );
		// Suites stay on; only their redirects go off. Rank Math redirects before Fair Redirect.
		$rank_math = Importer::source( 'rank-math' );
		$this->assertStringContainsString( 'module Redirections', $rank_math->turn_off() );
		update_option( 'active_plugins', array( 'seo-by-rank-math/rank-math.php' ) );
		update_option( 'rank_math_modules', array( 'redirections', '404-monitor' ) );
		$this->assertTrue( $rank_math->active() );
		update_option( 'rank_math_modules', array( '404-monitor' ) );
		$this->assertFalse( $rank_math->active(), 'Module off: Rank Math keeps its data but redirects nothing.' );
		$this->assertStringContainsString( 'in the settings of SEOPress', Importer::source( 'seopress' )->turn_off() );
	}

	public function test_a_closed_warning_stays_closed_until_the_next_import(): void {
		update_option( '301_redirects', array( '/closed' => '/new' ) );
		update_option( 'active_plugins', array( 'simple-301-redirects/wp-simple-301-redirects.php' ) );
		$source = Importer::source( 'simple-301-redirects' );
		Importer::run_all( $source );
		$this->assertCount( 1, Importer::still_active() );
		Importer::dismiss( 'simple-301-redirects' );
		$this->assertSame( array(), Importer::still_active() );
		update_option(
			'301_redirects',
			array(
				'/closed' => '/new',
				'/later'  => '/new',
			)
		);
		Importer::run_all( $source );
		$this->assertCount( 1, Importer::still_active(), 'A new import opens it again.' );
		update_option( 'active_plugins', array() );
	}
}
