<?php
/**
 * `wpfair-redirect/v1/links` (#89): broken links found in the content, the scan, and the fixes (redirect,
 * ignore, check again).
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Rest;

use Wpfair\Redirect\Error_Log;
use Wpfair\Redirect\Error_Store;
use Wpfair\Redirect\Link_Scan;
use Wpfair\Redirect\Path;
use Wpfair\Redirect\Redirect_Store;
use Wpfair\Redirect\Redirector;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Broken links.
 */
class Links_Controller extends Controller {

	/**
	 * Sets the base.
	 */
	public function __construct() {
		parent::__construct();
		$this->rest_base = 'links';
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
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_items' ),
				'permission_callback' => $permission,
			)
		);
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/scan',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'scan' ),
				'permission_callback' => $permission,
				'args'                => array(
					'start' => array(
						'description' => __( 'Start a new scan instead of continuing the current one.', 'wpfair-redirect' ),
						'type'        => 'boolean',
						'default'     => false,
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
					'action'    => array(
						'type'     => 'string',
						'enum'     => array( 'ignore', 'open', 'recheck', 'redirect' ),
						'required' => true,
					),
					'ids'       => $this->ids_arg(),
					'target'    => array(
						'description' => __( 'Target URL or path for the action redirect.', 'wpfair-redirect' ),
						'type'        => 'string',
						'maxLength'   => 2000,
					),
					'target_id' => array(
						'description' => __( 'Target post ID for the action redirect.', 'wpfair-redirect' ),
						'type'        => 'integer',
						'minimum'     => 0,
					),
					'anyway'    => $this->anyway_arg(),
				),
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
	 * Links with a problem, the numbers of the scan and its state.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		unset( $request );
		$found = array();
		$items = array();
		foreach ( Link_Scan::problems() as $row ) {
			// The SQL of problems() cannot tell the site's own short links, which redirect by design.
			if ( '' === Link_Scan::problem( (int) $row['status'], (bool) $row['internal'], (string) $row['url'] ) ) {
				continue;
			}
			$key = $row['object_type'] . ':' . $row['object_id'];
			if ( ! isset( $found[ $key ] ) ) {
				$found[ $key ] = Link_Scan::found_in( (string) $row['object_type'], (int) $row['object_id'] );
			}
			$items[] = $this->format( $row, $found[ $key ] );
		}
		return rest_ensure_response(
			array(
				'items'   => $items,
				'summary' => Link_Scan::summary(),
				'state'   => $this->state(),
			)
		);
	}

	/**
	 * Starts or continues the scan for at most 15 seconds. Links to other sites follow the setting
	 * check_external, like the weekly scan.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function scan( $request ) {
		if ( $request['start'] || ! Link_Scan::running() ) {
			Link_Scan::start( ! empty( wpfair_redirect_get_settings()['check_external'] ) );
		}
		Link_Scan::step( microtime( true ) + 15 );
		return rest_ensure_response( $this->state() + array( 'remaining' => $this->remaining() ) );
	}

	/**
	 * Changes many links: ignore or open their URLs, check them again, or redirect their internal URLs to
	 * one target. A redirect also closes the 404 log entries of those URLs (Error_Log::resolve_open()).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function batch( $request ) {
		$ids = array_map( 'intval', (array) $request['ids'] );
		switch ( $request['action'] ) {
			case 'ignore':
				return rest_ensure_response( array( 'changed' => Link_Scan::set_ignored( $ids, true ) ) );
			case 'open':
				return rest_ensure_response( array( 'changed' => Link_Scan::set_ignored( $ids, false ) ) );
			case 'recheck':
				$result = Link_Scan::recheck( $ids );
				return rest_ensure_response(
					array(
						'changed'   => $result['checked'],
						'remaining' => $result['remaining'],
					)
				);
		}
		$missing = $this->target_not_found( $request );
		if ( $missing ) {
			return $missing;
		}
		$target_id = (int) $request['target_id'];
		$created   = array();
		$redirect  = array();
		$errors    = array();
		$failed    = null;
		$sources   = array();
		// One cache rebuild and one pass over the 404 log for the whole batch, not one per link (#194).
		Redirect_Store::defer();
		foreach ( Link_Scan::get_many( $ids ) as $link ) {
			if ( ! (int) $link['internal'] ) {
				continue;
			}
			$parts  = Path::split( (string) $link['url'] );
			$source = $parts['path'] . ( '' !== $parts['query'] ? '?' . $parts['query'] : '' );
			if ( isset( $sources[ $source ] ) ) {
				$redirect[] = (int) $link['id'];
				continue;
			}
			$result = Redirect_Store::insert(
				array(
					// Split decodes the path; encoded again, saving decodes it once.
					'source'      => Path::encode( $source ),
					'target_type' => $target_id ? 'post' : 'url',
					'target'      => (string) $request['target'],
					'target_id'   => $target_id,
				)
			);
			if ( is_wp_error( $result ) ) {
				$failed   = $failed ?? $result;
				$errors[] = array(
					'url'     => $link['url'],
					'message' => $result->get_error_message(),
				);
				continue;
			}
			$sources[ $source ] = true;
			$created[]          = $result;
			$redirect[]         = (int) $link['id'];
		}
		Redirect_Store::resume();
		if ( $created ) {
			Error_Log::resolve_open();
		}
		if ( ! $created && $failed ) {
			// The field and the corrected target of a refused target (#104) go along, for the one-click fix.
			return new WP_Error( 'wpfair_redirect_batch_failed', $failed->get_error_message(), array( 'status' => 400 ) + array_intersect_key( (array) $failed->get_error_data(), array_flip( array( 'field', 'index', 'suggestion' ) ) ) );
		}
		// The links now redirect; the list shows that right away.
		Link_Scan::recheck( $redirect );
		return rest_ensure_response(
			array(
				'changed' => count( $created ),
				'created' => $created,
				// The 404 log entries the new redirects closed, so Undo can open them again (#223).
				'fixed'   => Error_Store::fixed_by( $created ),
				'errors'  => $errors,
			)
		);
	}

	/**
	 * Likely targets for the URL of one link, as for a 404 entry.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function suggestions( $request ) {
		$link = Link_Scan::get_many( array( (int) $request['id'] ) )[0] ?? null;
		if ( ! $link ) {
			return new WP_Error( 'rest_not_found', __( 'This link was not found. Scan the links again.', 'wpfair-redirect' ), array( 'status' => 404 ) );
		}
		// The post that holds the broken link is no target for it (#224).
		$exclude = 'post' === $link['object_type'] ? (int) $link['object_id'] : 0;
		return rest_ensure_response( (int) $link['internal'] ? Error_Log::suggest( Path::split( (string) $link['url'] )['path'], 3, $exclude ) : array() );
	}

	/**
	 * State of the scan as the routes return it: dates in ISO 8601.
	 *
	 * @return array<string,mixed>
	 */
	private function state(): array {
		$state = Link_Scan::state();
		unset( $state['cursor'] );
		foreach ( array( 'started', 'finished' ) as $key ) {
			$state[ $key ] = '' === $state[ $key ] ? null : str_replace( ' ', 'T', $state[ $key ] ) . 'Z';
		}
		$state['running'] = Link_Scan::running();
		return $state;
	}

	/**
	 * URLs the running scan still has to check.
	 */
	private function remaining(): int {
		$state = Link_Scan::state();
		return 'check' === $state['phase'] ? Link_Scan::due( $state['started'], $state['external'] ) : 0;
	}

	/**
	 * Link as the route returns it.
	 *
	 * @param array<string,mixed> $row   Row.
	 * @param array<string,mixed> $found Where it was found.
	 * @return array<string,mixed>
	 */
	private function format( array $row, array $found ): array {
		return array(
			'id'           => (int) $row['id'],
			'url'          => (string) $row['url'],
			'internal'     => (bool) $row['internal'],
			// A link into /wp-content (a missing image) cannot be redirected: the Redirector skips it (#105).
			'redirectable' => (bool) $row['internal'] && ! Redirector::is_protected( Path::split( (string) $row['url'] )['path'] ),
			'kind'         => (string) $row['kind'],
			// Link text or image alt, '' when there is none (#166).
			'text'         => (string) ( $row['text'] ?? '' ),
			'status'       => (int) $row['status'],
			'problem'      => Link_Scan::problem( (int) $row['status'], (bool) $row['internal'], (string) $row['url'] ),
			'location'     => (string) $row['location'],
			'checked'      => null === $row['checked'] ? null : str_replace( ' ', 'T', (string) $row['checked'] ) . 'Z',
			'ignored'      => (bool) $row['ignored'],
			'found_in'     => $found,
			// The ACF field or block, '' for the content (#93).
			'field'        => Link_Scan::place_label( (string) $row['object_type'], (int) $row['object_id'], (string) ( $row['place'] ?? '' ) ),
		);
	}
}
