<?php
/**
 * `wpfair-redirect/v1/404s` (#12, #13): list, delete, batch (ignore, reopen, delete, redirect to one
 * target), clear, and suggestions per entry.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Rest;

use Wpfair\Redirect\Error_Log;
use Wpfair\Redirect\Error_Store;
use Wpfair\Redirect\Path;
use Wpfair\Redirect\Redirect_Store;
use Wpfair\Redirect\Redirector;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * 404 log.
 */
class Errors_Controller extends Controller {

	/**
	 * Sets the base.
	 */
	public function __construct() {
		parent::__construct();
		$this->rest_base = '404s';
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$permission = array( $this, 'permissions_check' );
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => $permission,
					'args'                => $this->get_collection_params(),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'clear' ),
					'permission_callback' => $permission,
					'args'                => array(
						'all'    => array(
							'description' => __( 'Set to true to delete every entry. Without it or a status, nothing is deleted.', 'wpfair-redirect' ),
							'type'        => 'boolean',
							'default'     => false,
						),
						'status' => array(
							'type' => 'string',
							'enum' => array_merge( array( '' ), Error_Store::STATUSES ),
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/batch',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'batch' ),
				'permission_callback' => $permission,
				'args'                => array(
					'action'      => array(
						'type'     => 'string',
						'enum'     => array( 'ignore', 'open', 'delete', 'redirect' ),
						'required' => true,
					),
					'ids'         => $this->ids_arg(),
					'target'      => array(
						'description' => __( 'Target URL or path for the action redirect.', 'wpfair-redirect' ),
						'type'        => 'string',
						'maxLength'   => 2000,
					),
					'target_id'   => array(
						'description' => __( 'Target post ID for the action redirect.', 'wpfair-redirect' ),
						'type'        => 'integer',
						'minimum'     => 0,
					),
					'status_code' => array(
						'type' => 'integer',
						'enum' => Redirect_Store::CODES,
					),
					'anyway'      => $this->anyway_arg(),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_item' ),
				'permission_callback' => $permission,
			)
		);
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>\d+)/suggestions',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'suggestions' ),
				'permission_callback' => $permission,
			)
		);
	}

	/**
	 * Lists entries.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$args     = array(
			'search'   => (string) $request['search'],
			'status'   => (string) $request['status'],
			'orderby'  => (string) $request['orderby'],
			'order'    => (string) $request['order'],
			'page'     => (int) $request['page'],
			'per_page' => (int) $request['per_page'],
		);
		$total    = Error_Store::count( $args );
		$rows     = array_map( array( $this, 'format' ), Error_Store::query( $args ) );
		$response = rest_ensure_response( $rows );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) (int) ceil( $total / max( 1, $args['per_page'] ) ) );
		return $response;
	}

	/**
	 * Deletes one entry.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		if ( ! Error_Store::get( (int) $request['id'] ) ) {
			return $this->not_found();
		}
		Error_Store::delete( array( (int) $request['id'] ) );
		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * Empties the log or the entries with one status.
	 *
	 * Needs `all` or a status: WordPress drops the trailing slash of `404s/`, so a delete of one entry
	 * with an empty ID would otherwise land here and clear the whole log (#115).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function clear( $request ) {
		$status = (string) $request['status'];
		if ( '' === $status && true !== $request['all'] ) {
			return new WP_Error(
				'wpfair_redirect_clear_needs_all',
				__( 'Nothing was deleted. To clear the whole 404 log, send all=true.', 'wpfair-redirect' ),
				array( 'status' => 400 )
			);
		}
		return rest_ensure_response( array( 'deleted' => Error_Store::clear( $status ) ) );
	}

	/**
	 * Changes many entries; "redirect" creates one redirect per entry to the same target.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function batch( $request ) {
		$ids = array_map( 'intval', (array) $request['ids'] );
		switch ( $request['action'] ) {
			case 'ignore':
				return rest_ensure_response( array( 'changed' => Error_Store::set_status( $ids, 'ignored' ) ) );
			case 'open':
				return rest_ensure_response( array( 'changed' => Error_Store::set_status( $ids, 'open' ) ) );
			case 'delete':
				return rest_ensure_response( array( 'changed' => Error_Store::delete( $ids ) ) );
		}
		$missing = $this->target_not_found( $request );
		if ( $missing ) {
			return $missing;
		}
		$target_id = (int) $request['target_id'];
		$created   = array();
		$fixed     = array();
		$errors    = array();
		$failed    = null;
		// One cache rebuild and one pass over the 404 log for the whole batch, not one per entry (#194).
		Redirect_Store::defer();
		foreach ( Error_Store::get_many( $ids ) as $entry ) {
			$result = Redirect_Store::insert(
				array_filter(
					array(
						// The log stores decoded paths; encoded again, saving decodes them once (the query stays as is).
						'source'      => Path::encode( $entry['url'] ),
						'target_type' => $target_id ? 'post' : 'url',
						'target'      => (string) $request['target'],
						'target_id'   => $target_id,
						'status_code' => $request['status_code'] ? (int) $request['status_code'] : null,
					),
					static fn( $value ) => null !== $value
				)
			);
			if ( is_wp_error( $result ) ) {
				$failed   = $failed ?? $result;
				$errors[] = array(
					'url'     => $entry['url'],
					'message' => $result->get_error_message(),
				);
				continue;
			}
			Error_Store::set_status( array( $entry['id'] ), 'fixed', $result );
			$created[] = $result;
			$fixed[]   = $entry['id'];
		}
		Redirect_Store::resume();
		if ( $created ) {
			Error_Log::resolve_open();
		}
		if ( ! $created && $failed ) {
			// The field and the corrected target of a refused target (#104) go along, for the one-click fix.
			return new WP_Error( 'wpfair_redirect_batch_failed', $failed->get_error_message(), array( 'status' => 400 ) + array_intersect_key( (array) $failed->get_error_data(), array_flip( array( 'field', 'index', 'suggestion' ) ) ) );
		}
		return rest_ensure_response(
			array(
				'changed' => count( $created ),
				'created' => $created,
				'fixed'   => $fixed,
				'errors'  => $errors,
			)
		);
	}

	/**
	 * Likely targets for one entry.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function suggestions( $request ) {
		$entry = Error_Store::get( (int) $request['id'] );
		return $entry ? rest_ensure_response( Error_Log::suggest( $entry['url'] ) ) : $this->not_found();
	}

	/**
	 * Entry as the route returns it: dates in ISO 8601.
	 *
	 * @param array<string,mixed> $row Entry.
	 * @return array<string,mixed>
	 */
	public function format( array $row ): array {
		foreach ( array( 'first_seen', 'last_seen' ) as $key ) {
			$row[ $key ] = str_replace( ' ', 'T', $row[ $key ] ) . 'Z';
		}
		$row['full_url'] = home_url( $row['url'] );
		// Imported 404s can hold paths the Redirector never redirects (#105); the list offers no Redirect then.
		$row['redirectable'] = ! Redirector::is_protected( Path::stored( $row['url'] )['path'] );
		return $row;
	}

	/**
	 * Query parameters of the list.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function get_collection_params(): array {
		$params                        = parent::get_collection_params();
		$params['per_page']['maximum'] = 1000;
		$params['per_page']['default'] = 100;
		unset( $params['context'] );
		return $params + array(
			'status'  => array(
				'type' => 'string',
				'enum' => array_merge( array( '' ), Error_Store::STATUSES ),
			),
			'orderby' => array(
				'type' => 'string',
				'enum' => array( '', 'hits', 'last_seen', 'first_seen', 'url' ),
			),
			'order'   => array(
				'type' => 'string',
				'enum' => array( '', 'asc', 'desc' ),
			),
		);
	}

	/**
	 * Error for an unknown ID.
	 */
	private function not_found(): WP_Error {
		return new WP_Error( 'rest_not_found', __( 'This entry does not exist. It may have been deleted already.', 'wpfair-redirect' ), array( 'status' => 404 ) );
	}
}
