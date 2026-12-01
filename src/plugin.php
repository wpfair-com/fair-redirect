<?php
/**
 * Loads the plugin's classes and registers their hooks.
 *
 * @package Fair\Redirect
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
require_once __DIR__ . '/import/class-history.php';
require_once __DIR__ . '/import/class-exporter.php';
require_once __DIR__ . '/class-onboarding.php';
require_once __DIR__ . '/rest/class-controller.php';
require_once __DIR__ . '/rest/class-redirects-controller.php';
require_once __DIR__ . '/rest/class-errors-controller.php';
require_once __DIR__ . '/rest/class-tools-controller.php';
require_once __DIR__ . '/rest/class-import-controller.php';
require_once __DIR__ . '/rest/class-trace-controller.php';
require_once __DIR__ . '/rest/class-links-controller.php';

Fair\Redirect\Redirector::init();
Fair\Redirect\Stats::init();
Fair\Redirect\Error_Log::init();
Fair\Redirect\Health::init();
Fair\Redirect\Target_Check::init();
Fair\Redirect\Link_Scan::init();
Fair\Redirect\Editor_Links::init();
Fair\Redirect\Trace::init();
Fair\Redirect\Auto_Redirects::init();
Fair\Redirect\Onboarding::init();

// Daily cleanup of the 404 log and the statistics. The cron option is autoloaded, so the check is free.
add_action(
	'init',
	static function () {
		if ( ! wp_next_scheduled( 'fair_redirect_daily' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'fair_redirect_daily' );
		}
	}
);

/**
 * Deactivation stops the scheduled events, on every site of the current network when the plugin is
 * deactivated for the whole network; after a reactivation the `init` hooks plan them again.
 *
 * @param bool $network_wide Whether the plugin is deactivated for the whole network.
 */
function fair_redirect_deactivate( bool $network_wide = false ): void {
	fair_redirect_each_site(
		$network_wide,
		static function (): void {
			foreach ( array( 'fair_redirect_daily', 'fair_redirect_target_check', 'fair_redirect_target_check_more', 'fair_redirect_link_scan', 'fair_redirect_link_scan_more' ) as $hook ) {
				wp_clear_scheduled_hook( $hook );
			}
		}
	);
}

add_action(
	'rest_api_init',
	static function () {
		( new Fair\Redirect\Rest\Redirects_Controller() )->register_routes();
		( new Fair\Redirect\Rest\Errors_Controller() )->register_routes();
		( new Fair\Redirect\Rest\Tools_Controller() )->register_routes();
		( new Fair\Redirect\Rest\Import_Controller() )->register_routes();
		( new Fair\Redirect\Rest\Trace_Controller() )->register_routes();
		( new Fair\Redirect\Rest\Links_Controller() )->register_routes();
	}
);

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once __DIR__ . '/class-cli.php';
	WP_CLI::add_command( 'fair-redirect', Fair\Redirect\CLI::class );
}
