<?php
/**
 * Base of the plugin's REST controllers: namespace and the capability check every route shares.
 *
 * @package Fair\Redirect
 */

namespace Fair\Redirect\Rest;

use Fair\Redirect\Health;
use Fair\Redirect\Redirect_Store;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;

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

	/**
	 * The `anyway` argument of a batch redirect from the 404 and Broken links drawer (#181).
	 *
	 * @return array<string,mixed>
	 */
	protected function anyway_arg(): array {
		return array(
			'description' => __( 'Create the redirects even when the target is a path of this site that does not exist.', 'fair-redirect' ),
			'type'        => 'boolean',
			'default'     => false,
		);
	}

	/**
	 * Asked before a batch redirect saves anything (#181): a target that is a path of this site that does
	 * not exist goes back to the drawer, which offers to create the redirects anyway. A target the store
	 * refuses (#104) is left to the store, which says what is wrong with it.
	 *
	 * @param WP_REST_Request $request Request with target, target_id and anyway.
	 */
	protected function target_not_found( WP_REST_Request $request ): ?WP_Error {
		$target = (string) $request['target'];
		if ( $request['target_id'] || $request['anyway'] || Redirect_Store::target_problem( $target ) ) {
			return null;
		}
		$path = Health::missing_path( Redirect_Store::clean_target( $target ) );
		return '' === $path ? null : new WP_Error(
			'fair_redirect_target_not_found',
			sprintf(
				/* translators: %s: path of this site, such as /new-page */
				__( '%s does not exist on this site, so visitors would land on an error page. Pick a post or page in the list, or create the redirect anyway.', 'fair-redirect' ),
				$path
			),
			array( 'status' => 409 )
		);
	}
}
