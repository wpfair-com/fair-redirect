<?php
/**
 * Base of the plugin's REST controllers: namespace and the capability check every route shares.
 *
 * @package Fair\Redirect
 */

namespace Fair\Redirect\Rest;

use WP_Error;
use WP_REST_Controller;

defined( 'ABSPATH' ) || exit;

/**
 * Shared parts of the controllers under `fair-redirect/v1`.
 */
abstract class Controller extends WP_REST_Controller {

	/**
	 * Sets the namespace.
	 */
	public function __construct() {
		$this->namespace = 'fair-redirect/v1';
	}

	/**
	 * Every route needs the plugin's capability. Fails closed: no user, no access.
	 *
	 * @return true|WP_Error
	 */
	public function permissions_check() {
		if ( current_user_can( 'fair_redirect_manage' ) ) {
			return true;
		}
		return new WP_Error(
			'rest_forbidden',
			__( 'You are not allowed to manage redirects.', 'fair-redirect' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * List of positive integer IDs, as used by batch routes.
	 *
	 * @return array<string,mixed>
	 */
	protected function ids_arg(): array {
		return array(
			'description' => __( 'IDs of the rows to change.', 'fair-redirect' ),
			'type'        => 'array',
			'items'       => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'minItems'    => 1,
			'maxItems'    => 5000,
			'required'    => true,
		);
	}
}
