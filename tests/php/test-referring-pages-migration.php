<?php
/**
 * Referring pages per day (#155): migration 10 moves the referring hosts of earlier versions.
 *
 * @package Wpfair\Redirect
 */

/**
 * Migration 10 works on real tables: DROP commits the test transaction, so this class cleans up itself.
 */
class Test_Referring_Pages_Migration extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	public function tear_down(): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removes what the test made.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'wpfair_redirect_referrers' ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE redirect_id IN (901, 902)', wpfair_redirect_tables()['pages'] ) );
		// phpcs:enable
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- keeps the clean-up, the DROP above ended the transaction.
		$wpdb->query( 'COMMIT' );
		parent::tear_down();
	}

	public function test_the_hosts_of_earlier_versions_move_to_their_last_day_and_their_table_goes(): void {
		global $wpdb;
		$old = $wpdb->prefix . 'wpfair_redirect_referrers';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the table of version 9.
		$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i (redirect_id bigint(20) unsigned NOT NULL, host varchar(191) NOT NULL DEFAULT \'\', hits int(10) unsigned NOT NULL DEFAULT 0, last_seen datetime NOT NULL, PRIMARY KEY (redirect_id,host))', $old ) );
		$wpdb->query( $wpdb->prepare( "INSERT INTO %i VALUES (901, 'instagram.com', 40, '2026-11-01 10:00:00'), (902, 'other', 3, '2026-10-20 08:00:00')", $old ) );
		wpfair_redirect_migrations()[10]();
		wpfair_redirect_migrations()[10]();
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $old ) ) );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT redirect_id, day, host, path, hits FROM %i WHERE redirect_id IN (901, 902) ORDER BY redirect_id', wpfair_redirect_tables()['pages'] ), ARRAY_A );
		// phpcs:enable
		$this->assertSame(
			array(
				array(
					'redirect_id' => '901',
					'day'         => '2026-11-01',
					'host'        => 'instagram.com',
					'path'        => '',
					'hits'        => '40',
				),
				array(
					'redirect_id' => '902',
					'day'         => '2026-10-20',
					'host'        => 'other',
					'path'        => '',
					'hits'        => '3',
				),
			),
			$rows,
			'Run twice: nothing counted twice.'
		);
	}
}
