<?php
/**
 * Keeps the redirects, the 404 log, the statistics and the settings when the plugin is deleted, so a
 * reinstall finds them, unless the setting "Delete data when the plugin is deleted" is on. What only
 * matters while the plugin runs is removed every time. On multisite every site is handled.
 *
 * A plugin lists here every option, transient and cron event it adds (docs/ARCHITECTURE.md, Data); its tables
 * come from wpfair_redirect_tables() in src/schema.php.
 *
 * @package Wpfair\Redirect
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// WordPress does not load the plugin for uninstall; the list of tables lives here.
require_once __DIR__ . '/src/schema.php';

// Cleans the current site. A closure, not a function: tests run this file more than once.
$wpfair_redirect_uninstall_site = static function (): void {
	global $wpdb;
	wp_clear_scheduled_hook( 'wpfair_redirect_daily' );
	wp_clear_scheduled_hook( 'wpfair_redirect_target_check' );
	wp_clear_scheduled_hook( 'wpfair_redirect_target_check_more' );
	wp_clear_scheduled_hook( 'wpfair_redirect_link_scan' );
	wp_clear_scheduled_hook( 'wpfair_redirect_link_scan_more' );
	delete_option( 'wpfair_redirect_patterns' );
	delete_option( 'wpfair_redirect_stale' );
	delete_option( 'wpfair_redirect_onboarding' );
	delete_option( 'wpfair_redirect_dismissed' );
	delete_option( 'wpfair_redirect_db_version_lock' );
	delete_transient( 'wpfair_redirect_health' );
	delete_transient( 'wpfair_redirect_404_full' );
	delete_option( 'wpfair_redirect_trace' );
	delete_option( 'wpfair_redirect_link_scan' );
	delete_option( 'wpfair_redirect_link_check' );
	delete_option( 'wpfair_redirect_link_check_lock' );
	delete_transient( 'wpfair_redirect_link_hosts' );

	// The trace is diagnostic data and the found links are found again by the next scan: never kept.
	$tables = wpfair_redirect_tables();
	$always = array_intersect_key( $tables, array_flip( array( 'trace', 'links' ) ) );
	foreach ( $always as $table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removes the plugin's own table on uninstall.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
	}

	$settings = get_option( 'wpfair_redirect_settings', array() );
	if ( ! is_array( $settings ) || empty( $settings['delete_data'] ) ) {
		return;
	}
	// Every other table of the list, and the referrer table that schema version 10 replaced (#155): a site that
	// never ran that migration still has it.
	foreach ( array_merge( array_diff_key( $tables, $always ), array( $wpdb->prefix . 'wpfair_redirect_referrers' ) ) as $table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removes the plugin's own tables on uninstall.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
	}
	delete_option( 'wpfair_redirect_db_version' );
	delete_option( 'wpfair_redirect_settings' );
	// The capability goes with the data (security.md); kept, a reinstall finds the roles as they were.
	foreach ( wp_roles()->role_objects as $role ) {
		$role->remove_cap( 'wpfair_redirect_manage' );
	}
};

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $wpfair_redirect_site ) {
		switch_to_blog( (int) $wpfair_redirect_site );
		$wpfair_redirect_uninstall_site();
		restore_current_blog();
	}
} else {
	$wpfair_redirect_uninstall_site();
}
