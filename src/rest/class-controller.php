<?php
/**
 * Base of the plugin's REST controllers: namespace and the capability check every route shares.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Rest;

use Wpfair\Redirect\Health;
use Wpfair\Redirect\Redirect_Store;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Shared parts of the controllers under `wpfair-redirect/v1`.
 */
abstract class Controller extends WP_REST_Controller {

	/**
	 * Sets the namespace.
	 */
	public function __construct() {
		$this->namespace = 'wpfair-redirect/v1';
	}

	/**
	 * Every route needs the plugin's capability. Fails closed: no user, no access.
	 *
	 * @return true|WP_Error
	 */
	public function permissions_check() {
		if ( current_user_can( 'wpfair_redirect_manage' ) ) {
			return true;
		}
		return new WP_Error(
			'rest_forbidden',
			__( 'You are not allowed to manage redirects.', 'wpfair-redirect' ),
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
			'description' => __( 'IDs of the rows to change.', 'wpfair-redirect' ),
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
			'description' => __( 'Create the redirects even when the target is a path of this site that does not exist.', 'wpfair-redirect' ),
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
			'wpfair_redirect_target_not_found',
			sprintf(
				/* translators: %s: path of this site, such as /new-page */
				__( '%s does not exist on this site, so visitors would land on an error page. Pick a post or page in the list, or create the redirect anyway.', 'wpfair-redirect' ),
				$path
			),
			array( 'status' => 409 )
		);
	}
}
