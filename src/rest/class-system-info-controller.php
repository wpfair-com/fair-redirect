<?php
/**
 * `fair-redirect/v1/system-info`: the system information for support (src/system-info.php) as text. Only
 * for administrators (manage_options), like the Settings tab that shows it: it lists other plugins and the
 * settings. A route instead of page data, so only opening the Settings tab pays for the counts.
 *
 * @package Fair\Redirect
 */

namespace Fair\Redirect\Rest;

use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * System information.
 */
class System_Info_Controller extends Controller {

	/**
	 * Administrators only, not every role that may manage redirects.
	 *
	 * @return true|\WP_Error
	 */
	public function permissions_check() {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		return new \WP_Error( 'rest_forbidden', __( 'Only administrators can read the system information.', 'fair-redirect' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Registers the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/system-info',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get' ),
				'permission_callback' => array( $this, 'permissions_check' ),
			)
		);
	}

	/**
	 * The text the Copy button puts on the clipboard.
	 *
	 * @return WP_REST_Response
	 */
	public function get() {
		return rest_ensure_response( array( 'text' => fair_redirect_system_info_text() ) );
	}
}
