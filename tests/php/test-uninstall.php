<?php
/**
 * Install and uninstall: tables and capability on activation; on uninstall the data stays unless
 * "Delete redirects" is on.
 *
 * @package Fair\Redirect
 */

use Fair\Redirect\Redirect_Store;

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
			define( 'WP_UNINSTALL_PLUGIN', 'fair-redirect/fair-redirect.php' );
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
		delete_option( 'fair_redirect_db_version' );
		delete_option( 'fair_redirect_settings' );
		fair_redirect_activate();
		parent::tear_down();
	}

	public function test_activation_creates_the_tables_and_grants_the_capability(): void {
		fair_redirect_activate();
		foreach ( fair_redirect_tables() as $table ) {
			$this->assertTrue( $this->table_exists( $table ), $table );
		}
		$this->assertSame( max( array_keys( fair_redirect_migrations() ) ), (int) get_option( 'fair_redirect_db_version' ) );
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'fair_redirect_manage' ) );
	}

	public function test_create_tables_is_safe_to_run_twice(): void {
		fair_redirect_create_tables();
		fair_redirect_create_tables();
		$this->assertTrue( $this->table_exists( Redirect_Store::table() ) );
	}

	public function test_uninstall_removes_tables_options_and_capability(): void {
		fair_redirect_activate();
		add_option( 'fair_redirect_settings', array( 'delete_data' => true ) );
		$this->uninstall();
		foreach ( fair_redirect_tables() as $table ) {
			$this->assertFalse( $this->table_exists( $table ), $table );
		}
		$this->assertFalse( get_option( 'fair_redirect_db_version' ) );
		$this->assertSame( 'gone', get_option( 'fair_redirect_settings', 'gone' ) );
		$this->assertFalse( get_role( 'administrator' )->has_cap( 'fair_redirect_manage' ) );
	}

	public function test_a_site_that_never_saved_settings_keeps_its_redirects(): void {
		fair_redirect_activate();
		delete_option( 'fair_redirect_settings' );
		$this->uninstall();
		$this->assertTrue( $this->table_exists( Redirect_Store::table() ) );
	}

	public function test_without_delete_redirects_tables_and_settings_stay(): void {
		fair_redirect_activate();
		update_option( 'fair_redirect_settings', array( 'delete_data' => false ) );
		$this->uninstall();
		$this->assertTrue( $this->table_exists( Redirect_Store::table() ) );
		$this->assertFalse( fair_redirect_get_settings()['delete_data'] );
		// A reinstall gives the capability, the trace and the found links back although the schema version is
		// still stored.
		$this->assertFalse( $this->table_exists( fair_redirect_tables()['trace'] ) );
		$this->assertFalse( $this->table_exists( fair_redirect_tables()['links'] ) );
		fair_redirect_activate();
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'fair_redirect_manage' ) );
		$this->assertTrue( $this->table_exists( fair_redirect_tables()['trace'] ) );
		$this->assertTrue( $this->table_exists( fair_redirect_tables()['links'] ) );
	}
}
