<?php
/**
 * The plugin on a network: deleting a site and deactivating network-wide (wpfair-com/boilerplate#194). Runs only
 * in a multisite run (WP_MULTISITE=1); CI runs single site, docs/DEVELOPMENT.md, Tests, says how to run it.
 *
 * @package Wpfair\Redirect
 */

/**
 * Tests for the multisite hooks of src/schema.php and src/plugin.php.
 */
class Test_Multisite extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Single site run.' );
		}
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Table name with prefix.
	 */
	private function table_exists( string $table ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- checks the table.
		return null !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	public function test_deleting_a_site_drops_its_tables_and_keeps_the_other_sites(): void {
		global $wpdb;
		// Real tables, as on a site: the suite would make them temporary ones, which SHOW TABLES does not see.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$main_tables = wpfair_redirect_tables();
		$site        = self::factory()->blog->create();
		try {
			switch_to_blog( $site );
			wpfair_redirect_maybe_migrate();
			$tables = wpfair_redirect_tables();
			// A site that never ran migration 10 still has the referrer table it replaced.
			$old = $wpdb->prefix . 'wpfair_redirect_referrers';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- test setup.
			$wpdb->query( $wpdb->prepare( 'CREATE TABLE IF NOT EXISTS %i (id bigint(20) unsigned NOT NULL)', $old ) );
			$this->assertNotSame( $main_tables, $tables );
			foreach ( $tables as $table ) {
				$this->assertTrue( $this->table_exists( $table ), $table );
			}
			restore_current_blog();

			wp_delete_site( $site );
			foreach ( array_merge( $tables, array( $old ) ) as $table ) {
				$this->assertFalse( $this->table_exists( $table ), $table );
			}
			foreach ( $main_tables as $table ) {
				$this->assertTrue( $this->table_exists( $table ), $table );
			}
		} finally {
			restore_current_blog();
			if ( get_site( $site ) ) {
				wp_delete_site( $site );
			}
			// CREATE and DROP committed the site; without a commit the rollback brings back its row without tables.
			self::commit_transaction();
		}
	}

	public function test_network_deactivation_clears_the_cron_events_of_every_site(): void {
		$site       = self::factory()->blog->create();
		$deactivate = 'deactivate_' . plugin_basename( WPFAIR_REDIRECT_FILE );
		$schedule   = static fn() => wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'wpfair_redirect_daily' );
		$scheduled  = static function ( int $site_id ): bool {
			switch_to_blog( $site_id );
			$next = wp_next_scheduled( 'wpfair_redirect_daily' );
			restore_current_blog();
			return false !== $next;
		};
		try {
			wpfair_redirect_each_site( true, $schedule );
			$this->assertTrue( $scheduled( $site ) );

			// Deactivated on this site only: the other site keeps its event.
			do_action( $deactivate, false );
			$this->assertFalse( $scheduled( get_current_blog_id() ) );
			$this->assertTrue( $scheduled( $site ) );

			wpfair_redirect_each_site( true, $schedule );
			do_action( $deactivate, true );
			$this->assertFalse( $scheduled( get_current_blog_id() ) );
			$this->assertFalse( $scheduled( $site ) );
		} finally {
			wp_delete_site( $site );
		}
	}

	public function test_network_deactivation_leaves_the_sites_of_another_network(): void {
		$network = self::factory()->network->create( array( 'domain' => 'other.example.org' ) );
		$site    = self::factory()->blog->create(
			array(
				'domain'     => 'site.other.example.org',
				'network_id' => $network,
			)
		);
		try {
			switch_to_blog( $site );
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'wpfair_redirect_daily' );
			restore_current_blog();

			do_action( 'deactivate_' . plugin_basename( WPFAIR_REDIRECT_FILE ), true );

			switch_to_blog( $site );
			$this->assertNotFalse( wp_next_scheduled( 'wpfair_redirect_daily' ) );
		} finally {
			restore_current_blog();
			wp_delete_site( $site );
		}
	}
}
