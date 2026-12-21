<?php
/**
 * Install and uninstall: tables and capability on activation; on uninstall the data stays unless
 * "Delete data" is on.
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Redirect_Store;

/**
 * Tests for src/schema.php and uninstall.php.
 */
class Test_Uninstall extends WP_UnitTestCase {

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Table name.
	 */
	private function table_exists( string $table ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads the schema.
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	}

	/**
	 * Runs uninstall.php.
	 */
	private function uninstall(): void {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'wpfair-redirect/wpfair-redirect.php' );
		}
		require dirname( __DIR__, 2 ) . '/uninstall.php';
	}

	public function set_up(): void {
		parent::set_up();
		// DROP and CREATE commit the test transaction; work on real tables and recreate them afterwards.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	public function tear_down(): void {
		delete_option( 'wpfair_redirect_db_version' );
		delete_option( 'wpfair_redirect_settings' );
		wpfair_redirect_activate();
		parent::tear_down();
	}

	public function test_activation_creates_the_tables_and_grants_the_capability(): void {
		wpfair_redirect_activate();
		foreach ( wpfair_redirect_tables() as $table ) {
			$this->assertTrue( $this->table_exists( $table ), $table );
		}
		$this->assertSame( max( array_keys( wpfair_redirect_migrations() ) ), (int) get_option( 'wpfair_redirect_db_version' ) );
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'wpfair_redirect_manage' ) );
	}

	public function test_deactivation_clears_the_events_and_init_plans_them_again(): void {
		update_option(
			'wpfair_redirect_settings',
			array(
				'check_targets' => true,
				'check_links'   => true,
			)
		);
		$hooks = array( 'wpfair_redirect_daily', 'wpfair_redirect_target_check', 'wpfair_redirect_link_scan' );
		do_action( 'init' );
		wp_schedule_single_event( time() + 300, 'wpfair_redirect_target_check_more' );
		wp_schedule_single_event( time() + 300, 'wpfair_redirect_link_scan_more' );
		foreach ( $hooks as $hook ) {
			$this->assertNotFalse( wp_next_scheduled( $hook ), $hook );
		}

		wpfair_redirect_deactivate();
		foreach ( array_merge( $hooks, array( 'wpfair_redirect_target_check_more', 'wpfair_redirect_link_scan_more' ) ) as $hook ) {
			$this->assertFalse( wp_next_scheduled( $hook ), $hook );
		}

		// Reactivation: the next request plans the weekly and daily events again.
		do_action( 'init' );
		foreach ( $hooks as $hook ) {
			$this->assertNotFalse( wp_next_scheduled( $hook ), $hook );
		}
		wpfair_redirect_deactivate();
	}

	public function test_create_tables_is_safe_to_run_twice(): void {
		wpfair_redirect_create_tables();
		wpfair_redirect_create_tables();
		$this->assertTrue( $this->table_exists( Redirect_Store::table() ) );
	}

	public function test_uninstall_removes_tables_options_and_capability(): void {
		global $wpdb;
		wpfair_redirect_activate();
		// A site that never ran migration 10 still has the referrer table it replaced.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- test setup.
		$wpdb->query( $wpdb->prepare( 'CREATE TABLE IF NOT EXISTS %i (id bigint(20) unsigned NOT NULL)', $wpdb->prefix . 'wpfair_redirect_referrers' ) );
		add_option( 'wpfair_redirect_settings', array( 'delete_data' => true ) );
		$this->uninstall();
		foreach ( wpfair_redirect_tables() as $table ) {
			$this->assertFalse( $this->table_exists( $table ), $table );
		}
		$this->assertFalse( $this->table_exists( $GLOBALS['wpdb']->prefix . 'wpfair_redirect_referrers' ), 'The table schema version 10 replaced goes too.' );
		$this->assertFalse( get_option( 'wpfair_redirect_db_version' ) );
		$this->assertSame( 'gone', get_option( 'wpfair_redirect_settings', 'gone' ) );
		$this->assertFalse( get_role( 'administrator' )->has_cap( 'wpfair_redirect_manage' ) );
	}

	/**
	 * Each site follows its own setting, with its own tables and roles (wpfair-com/boilerplate#197). Runs only
	 * in a multisite run (WP_MULTISITE=1); CI runs single site.
	 */
	public function test_on_multisite_each_site_follows_its_own_delete_data(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Single site run.' );
		}
		$other = self::factory()->blog->create();
		try {
			wpfair_redirect_activate();
			update_option( 'wpfair_redirect_settings', array( 'delete_data' => false ) );
			switch_to_blog( $other );
			wpfair_redirect_activate();
			update_option( 'wpfair_redirect_settings', array( 'delete_data' => true ) );
			$this->assertTrue( $this->table_exists( Redirect_Store::table() ) );
			restore_current_blog();

			// The main site keeps its data, the other site asked for deletion.
			$this->uninstall();
			$this->assertTrue( $this->table_exists( Redirect_Store::table() ) );
			$this->assertTrue( get_role( 'administrator' )->has_cap( 'wpfair_redirect_manage' ) );
			$this->assertFalse( get_option( 'wpfair_redirect_settings' )['delete_data'] );

			switch_to_blog( $other );
			foreach ( wpfair_redirect_tables() as $table ) {
				$this->assertFalse( $this->table_exists( $table ), $table );
			}
			$this->assertFalse( get_role( 'administrator' )->has_cap( 'wpfair_redirect_manage' ) );
			$this->assertFalse( get_option( 'wpfair_redirect_db_version' ) );
			$this->assertSame( 'not stored', get_option( 'wpfair_redirect_settings', 'not stored' ) );
		} finally {
			restore_current_blog();
			wp_delete_site( $other );
			// CREATE and DROP committed the site; without a commit the rollback brings back its row without tables.
			self::commit_transaction();
		}
	}

	public function test_a_site_that_never_saved_settings_keeps_its_redirects(): void {
		wpfair_redirect_activate();
		delete_option( 'wpfair_redirect_settings' );
		$this->uninstall();
		$this->assertTrue( $this->table_exists( Redirect_Store::table() ) );
	}

	public function test_without_delete_redirects_tables_and_settings_stay(): void {
		wpfair_redirect_activate();
		update_option( 'wpfair_redirect_settings', array( 'delete_data' => false ) );
		$this->uninstall();
		// Every listed table but the trace and the found links stays.
		foreach ( array_diff_key( wpfair_redirect_tables(), array_flip( array( 'trace', 'links' ) ) ) as $table ) {
			$this->assertTrue( $this->table_exists( $table ), $table );
		}
		$this->assertFalse( wpfair_redirect_get_settings()['delete_data'] );
		// The capability goes only with the data (#97).
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'wpfair_redirect_manage' ) );
		// A reinstall gives the capability, the trace and the found links back although the schema version is
		// still stored.
		$this->assertFalse( $this->table_exists( wpfair_redirect_tables()['trace'] ) );
		$this->assertFalse( $this->table_exists( wpfair_redirect_tables()['links'] ) );
		wpfair_redirect_activate();
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'wpfair_redirect_manage' ) );
		$this->assertTrue( $this->table_exists( wpfair_redirect_tables()['trace'] ) );
		$this->assertTrue( $this->table_exists( wpfair_redirect_tables()['links'] ) );
	}
}
