<?php
/**
 * Loads the plugin's classes and registers their hooks.
 *
 * @package Wpfair\Redirect
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-path.php';
require_once __DIR__ . '/class-conditions.php';
require_once __DIR__ . '/class-list-query.php';
require_once __DIR__ . '/class-redirect-store.php';
require_once __DIR__ . '/class-matcher.php';
require_once __DIR__ . '/class-rotation.php';
require_once __DIR__ . '/class-stats.php';
require_once __DIR__ . '/class-redirector.php';
require_once __DIR__ . '/class-error-store.php';
require_once __DIR__ . '/class-error-log.php';
require_once __DIR__ . '/class-health.php';
require_once __DIR__ . '/class-target-check.php';
require_once __DIR__ . '/class-link-scan.php';
require_once __DIR__ . '/class-editor-links.php';
require_once __DIR__ . '/class-trace.php';
require_once __DIR__ . '/class-auto-redirects.php';
require_once __DIR__ . '/import/class-source.php';
require_once __DIR__ . '/import/class-importer.php';
require_once __DIR__ . '/import/class-exporter.php';
require_once __DIR__ . '/class-onboarding.php';
require_once __DIR__ . '/rest/class-controller.php';
require_once __DIR__ . '/rest/class-redirects-controller.php';
require_once __DIR__ . '/rest/class-errors-controller.php';
require_once __DIR__ . '/rest/class-tools-controller.php';
require_once __DIR__ . '/rest/class-import-controller.php';
require_once __DIR__ . '/rest/class-trace-controller.php';
require_once __DIR__ . '/rest/class-links-controller.php';

Wpfair\Redirect\Redirector::init();
Wpfair\Redirect\Stats::init();
Wpfair\Redirect\Error_Log::init();
Wpfair\Redirect\Health::init();
Wpfair\Redirect\Target_Check::init();
Wpfair\Redirect\Link_Scan::init();
Wpfair\Redirect\Editor_Links::init();
Wpfair\Redirect\Trace::init();
Wpfair\Redirect\Auto_Redirects::init();
Wpfair\Redirect\Onboarding::init();

// Daily cleanup of the 404 log and the statistics. The cron option is autoloaded, so the check is free.
add_action(
	'init',
	static function () {
		if ( ! wp_next_scheduled( 'wpfair_redirect_daily' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'wpfair_redirect_daily' );
		}
	}
);

/**
 * Deactivation stops the scheduled events, on every site of the current network when the plugin is
 * deactivated for the whole network; after a reactivation the `init` hooks plan them again.
 *
 * @param bool $network_wide Whether the plugin is deactivated for the whole network.
 */
function wpfair_redirect_deactivate( bool $network_wide = false ): void {
	wpfair_redirect_each_site(
		$network_wide,
		static function (): void {
			foreach ( array( 'wpfair_redirect_daily', 'wpfair_redirect_target_check', 'wpfair_redirect_target_check_more', 'wpfair_redirect_link_scan', 'wpfair_redirect_link_scan_more' ) as $hook ) {
				wp_clear_scheduled_hook( $hook );
			}
		}
	);
}

add_action(
	'rest_api_init',
	static function () {
		( new Wpfair\Redirect\Rest\Redirects_Controller() )->register_routes();
		( new Wpfair\Redirect\Rest\Errors_Controller() )->register_routes();
		( new Wpfair\Redirect\Rest\Tools_Controller() )->register_routes();
		( new Wpfair\Redirect\Rest\Import_Controller() )->register_routes();
		( new Wpfair\Redirect\Rest\Trace_Controller() )->register_routes();
		( new Wpfair\Redirect\Rest\Links_Controller() )->register_routes();
	}
);

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once __DIR__ . '/class-cli.php';
	WP_CLI::add_command( 'wpfair-redirect', Wpfair\Redirect\CLI::class );
}
