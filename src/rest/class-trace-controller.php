<?php
/**
 * `fair-redirect/v1/trace`: start, stop and read the redirect trace, and clear its log. Only for users
 * who may manage redirects; nothing of the trace is reachable any other way.
 *
 * @package Fair\Redirect
 */

namespace Fair\Redirect\Rest;

use Fair\Redirect\Trace;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Redirect trace.
 */
class Trace_Controller extends Controller {

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$permission = array( $this, 'permissions_check' );
		register_rest_route(
			$this->namespace,
			'/trace',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'status' ),
					'permission_callback' => $permission,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'start' ),
					'permission_callback' => $permission,
					'args'                => array(
						'minutes' => array(
							'description' => __( 'How long the trace runs.', 'fair-redirect' ),
							'type'        => 'integer',
							'enum'        => Trace::DURATIONS,
							'default'     => 30,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'stop' ),
					'permission_callback' => $permission,
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/trace/log',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'clear' ),
				'permission_callback' => $permission,
			)
		);
	}

	/**
	 * State and entries.
	 *
	 * @return WP_REST_Response
	 */
	public function status() {
		$state = Trace::state();
		return rest_ensure_response(
			array(
				'active'  => null !== $state,
				'until'   => $state ? gmdate( 'Y-m-d\TH:i:s\Z', $state['until'] ) : null,
				'started' => $state ? gmdate( 'Y-m-d\TH:i:s\Z', $state['started'] ) : null,
				'now'     => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'entries' => Trace::with_names( Trace::entries() ),
			)
		);
	}

	/**
	 * Starts the trace.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function start( $request ) {
		Trace::start( (int) $request['minutes'] );
		return $this->status();
	}

	/**
	 * Stops the trace.
	 *
	 * @return WP_REST_Response
	 */
	public function stop() {
		Trace::stop();
		return $this->status();
	}

	/**
	 * Deletes the log.
	 *
	 * @return WP_REST_Response
	 */
	public function clear() {
		Trace::clear();
		return $this->status();
	}
}
