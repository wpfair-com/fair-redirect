<?php
/**
 * Loads the plugin's classes and registers their hooks.
 *
 * @package Fair\Redirect
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-path.php';
require_once __DIR__ . '/class-conditions.php';
require_once __DIR__ . '/class-redirect-store.php';
require_once __DIR__ . '/class-matcher.php';
require_once __DIR__ . '/class-stats.php';
require_once __DIR__ . '/class-redirector.php';
require_once __DIR__ . '/rest/class-controller.php';
require_once __DIR__ . '/rest/class-redirects-controller.php';

Fair\Redirect\Redirector::init();
Fair\Redirect\Stats::init();

add_action(
	'rest_api_init',
	static function () {
		( new Fair\Redirect\Rest\Redirects_Controller() )->register_routes();
	}
);
