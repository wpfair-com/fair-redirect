<?php
/**
 * `wpfair-redirect/v1/redirects` (#6): list, create, get, update, delete, batch, and the statistics of one
 * redirect. Validation lives in Redirect_Store, so REST, WP-CLI and the importers refuse the same input.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Rest;

use Wpfair\Redirect\Conditions;
use Wpfair\Redirect\Health;
use Wpfair\Redirect\Matcher;
use Wpfair\Redirect\Path;
use Wpfair\Redirect\Redirect_Store;
use Wpfair\Redirect\Rotation;
use Wpfair\Redirect\Stats;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Redirects and short links.
 */
class Redirects_Controller extends Controller {

	/**
	 * Sets the base.
	 */
	public function __construct() {
		parent::__construct();
		$this->rest_base = 'redirects';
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
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => $permission,
					'args'                => $this->get_endpoint_args_for_item_schema( WP_REST_Server::CREATABLE ),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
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
					'action' => array(
						'type'     => 'string',
						'enum'     => array( 'enable', 'disable', 'delete', 'group', 'status_code' ),
						'required' => true,
					),
					'ids'    => $this->ids_arg(),
					'value'  => array(
						'description' => __( 'New group or status code.', 'wpfair-redirect' ),
						'type'        => array( 'string', 'integer' ),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => $permission,
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => $permission,
					'args'                => $this->get_endpoint_args_for_item_schema( WP_REST_Server::EDITABLE ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => $permission,
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>\d+)/stats',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_stats' ),
				'permission_callback' => $permission,
				'args'                => array(
					'days' => array(
						'type'    => 'integer',
						'default' => 30,
						'minimum' => 1,
						'maximum' => 365,
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/conditions',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => static fn() => rest_ensure_response( Conditions::types() ),
				'permission_callback' => $permission,
			)
		);
	}

	/**
	 * Lists redirects; totals in X-WP-Total and X-WP-TotalPages like core routes.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$args  = array(
			'search'      => (string) $request['search'],
			'kind'        => (string) $request['kind'],
			'origin'      => (string) $request['origin'],
			'match_type'  => (string) $request['match_type'],
			'group_name'  => (string) $request['group'],
			'status_code' => (int) $request['status_code'],
			'enabled'     => $request['enabled'],
			'orderby'     => (string) $request['orderby'],
			'order'       => (string) $request['order'],
			'page'        => (int) $request['page'],
			'per_page'    => (int) $request['per_page'],
		);
		$total = Redirect_Store::count( $args );
		$rows  = Redirect_Store::query( $args );
		// The small 30-day chart of the lists (#141): one query for the rows of this page, only while statistics are on.
		$sparks   = wpfair_redirect_get_settings()['stats'] ? Stats::sparks( array_column( $rows, 'id' ) ) : array();
		$response = rest_ensure_response(
			array_map(
				fn( array $row ) => $this->prepare_response_for_collection( $this->prepare_item_for_response( $row + array( 'spark' => $sparks[ (int) $row['id'] ] ?? array() ), $request ) ),
				$rows
			)
		);
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) (int) ceil( $total / max( 1, $args['per_page'] ) ) );
		return $response;
	}

	/**
	 * One redirect.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$row = Redirect_Store::get( (int) $request['id'] );
		return $row ? $this->prepare_item_for_response( $row, $request ) : $this->not_found();
	}

	/**
	 * Creates a redirect and answers 201 with it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$id = Redirect_Store::insert( $this->input( $request ) );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$row      = Redirect_Store::get( $id );
		$response = $this->with_warning( $this->prepare_item_for_response( $row, $request ), $row );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * Changes a redirect.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$before = Redirect_Store::get( (int) $request['id'] );
		$result = Redirect_Store::update( (int) $request['id'], $this->input( $request ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$row = Redirect_Store::get( (int) $request['id'] );
		return $this->with_warning( $this->prepare_item_for_response( $row, $request ), $row, $before );
	}

	/**
	 * Deletes a redirect and answers with what was deleted.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$row = Redirect_Store::get( (int) $request['id'] );
		if ( ! $row ) {
			return $this->not_found();
		}
		if ( ! Redirect_Store::delete( array( $row['id'] ) ) ) {
			return new WP_Error( 'wpfair_redirect_delete_failed', __( 'The redirect was not deleted. Try again; if it fails again, check the database connection.', 'wpfair-redirect' ), array( 'status' => 500 ) );
		}
		return rest_ensure_response(
			array(
				'deleted'  => true,
				'previous' => $this->prepare_item_for_response( $row, $request )->get_data(),
			)
		);
	}

	/**
	 * Changes many redirects at once.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function batch( $request ) {
		$ids   = array_map( 'intval', (array) $request['ids'] );
		$value = $request['value'];
		switch ( $request['action'] ) {
			case 'enable':
			case 'disable':
				$count = Redirect_Store::set( $ids, 'enabled', 'enable' === $request['action'] ? 1 : 0 );
				break;
			case 'group':
				$count = Redirect_Store::set( $ids, 'group_name', sanitize_text_field( (string) $value ) );
				break;
			case 'status_code':
				if ( ! in_array( (int) $value, Redirect_Store::CODES, true ) || in_array( (int) $value, Redirect_Store::NO_TARGET, true ) ) {
					return new WP_Error( 'rest_invalid_param', __( 'Choose 301, 302, 303, 307 or 308. For 410 or 451, edit the redirects one by one.', 'wpfair-redirect' ), array( 'status' => 400 ) );
				}
				$count = Redirect_Store::set( $ids, 'status_code', (int) $value );
				break;
			default:
				$count = Redirect_Store::delete( $ids );
		}
		return rest_ensure_response( array( 'changed' => $count ) );
	}

	/**
	 * Statistics of one redirect.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_stats( $request ) {
		$row = Redirect_Store::get( (int) $request['id'] );
		if ( ! $row ) {
			return $this->not_found();
		}
		// Hits per target of a rotating short link (#64), since the rotation was set up.
		return rest_ensure_response( Stats::for_redirect( (int) $request['id'], (int) $request['days'] ) + array( 'targets' => $row['rotation'] ? Rotation::hits( $row ) : array() ) );
	}

	/**
	 * Adds `target_warning` to the answer when the target, the URL for after the end or a further target
	 * of a rotation is a path of this site that does not exist (Health::target_warning(), #104). On an
	 * update only what changed is asked: an untouched target was saved like that on purpose.
	 *
	 * @param WP_REST_Response         $response Answer.
	 * @param array<string,mixed>      $row      Saved row.
	 * @param array<string,mixed>|null $before   Row before an update, null for a new one.
	 */
	private function with_warning( WP_REST_Response $response, array $row, ?array $before = null ): WP_REST_Response {
		$targets = array();
		if ( 'url' === $row['target_type'] && ( ! $before || $before['target'] !== $row['target'] || 'url' !== $before['target_type'] ) ) {
			$targets[] = $row['target'];
		}
		if ( ! $before || $before['fallback'] !== $row['fallback'] ) {
			$targets[] = $row['fallback'];
		}
		$old = array_column( (array) ( $before['rotation']['targets'] ?? array() ), 'url' );
		foreach ( array_column( (array) ( $row['rotation']['targets'] ?? array() ), 'url' ) as $url ) {
			if ( ! in_array( $url, $old, true ) ) {
				$targets[] = $url;
			}
		}
		foreach ( $targets as $target ) {
			$warning = Health::target_warning( (string) $target );
			if ( '' !== $warning ) {
				$data                   = $response->get_data();
				$data['target_warning'] = $warning;
				$response->set_data( $data );
				break;
			}
		}
		return $response;
	}

	/**
	 * The writable fields that were sent.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string,mixed>
	 */
	private function input( WP_REST_Request $request ): array {
		$data = array();
		foreach ( $this->get_item_schema()['properties'] as $key => $property ) {
			if ( empty( $property['readonly'] ) && $request->has_param( $key ) ) {
				$data[ $key ] = $request[ $key ];
			}
		}
		return $data;
	}

	/**
	 * Row as the route returns it, with the resolved target URL for the list.
	 *
	 * @param array<string,mixed> $item    Row.
	 * @param WP_REST_Request     $request Request.
	 * @return WP_REST_Response
	 */
	public function prepare_item_for_response( $item, $request ) {
		// Pattern targets keep their placeholders ($1, *); posts and terms show their current URL.
		if ( 'none' === $item['target_type'] ) {
			$item['target_url'] = '';
		} elseif ( 'url' === $item['target_type'] ) {
			$item['target_url'] = Path::absolute( $item['target'] );
		} else {
			$item['target_url'] = Matcher::target( $item );
		}
		// The URL to open to try the redirect: exact sources only, a pattern has no single URL. Each path
		// segment encoded, so umlauts, spaces and a literal % reach the server as the source means them.
		$item['source_url'] = '';
		if ( 'exact' === $item['match_type'] ) {
			$stored             = Path::stored( (string) $item['source'] );
			$item['source_url'] = home_url( implode( '/', array_map( 'rawurlencode', explode( '/', $stored['path'] ) ) ) ) . ( '' !== $stored['query'] ? '?' . $stored['query'] : '' );
		}
		// The title of a private or draft post only for users who may read it.
		$item['target_title'] = '';
		if ( 'post' === $item['target_type'] && current_user_can( 'read_post', $item['target_id'] ) ) {
			$item['target_title'] = get_the_title( $item['target_id'] );
		} elseif ( 'term' === $item['target_type'] ) {
			$term                 = get_term( $item['target_id'] );
			$item['target_title'] = $term && ! is_wp_error( $term ) ? $term->name : '';
		}
		foreach ( array( 'starts_at', 'ends_at', 'last_hit', 'target_checked', 'created_at', 'updated_at' ) as $key ) {
			$item[ $key ] = $item[ $key ] ? str_replace( ' ', 'T', $item[ $key ] ) . 'Z' : null;
		}
		return rest_ensure_response( $this->filter_response_by_context( $item, $request['context'] ?? 'view' ) );
	}

	/**
	 * Schema of a redirect. Input is checked against it before a callback runs; the store checks the rest.
	 *
	 * @return array<string,mixed>
	 */
	public function get_item_schema(): array {
		if ( $this->schema ) {
			return $this->add_additional_fields_schema( $this->schema );
		}
		$ctx  = array( 'view', 'edit' );
		$text = static fn( string $description, int $max = 2000 ) => array(
			'description' => $description,
			'type'        => 'string',
			'maxLength'   => $max,
			'context'     => $ctx,
		);
		$bool = static fn( string $description ) => array(
			'description' => $description,
			'type'        => 'boolean',
			'context'     => $ctx,
		);
		$read = static fn( string $description, $type = 'string' ) => array(
			'description' => $description,
			'type'        => $type,
			'context'     => $ctx,
			'readonly'    => true,
		);
		$date = static fn( string $description ) => array(
			'description' => $description,
			'type'        => array( 'string', 'null' ),
			'format'      => 'date-time',
			'context'     => $ctx,
		);

		$this->schema = array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'wpfair-redirect',
			'type'       => 'object',
			'properties' => array(
				'id'             => $read( __( 'Unique ID of the redirect.', 'wpfair-redirect' ), 'integer' ),
				'source'         => array( 'required' => true ) + $text( __( 'Path, wildcard pattern or regular expression that is redirected; for a short link its name.', 'wpfair-redirect' ) ),
				'match_type'     => array(
					'description' => __( 'How the source is compared.', 'wpfair-redirect' ),
					'type'        => 'string',
					'enum'        => Redirect_Store::MATCH_TYPES,
					'context'     => $ctx,
				),
				'ignore_case'    => $bool( __( 'Compare without case.', 'wpfair-redirect' ) ),
				'ignore_slash'   => $bool( __( 'Compare without trailing slash.', 'wpfair-redirect' ) ),
				'query_mode'     => array(
					'description' => __( 'What happens with the query string.', 'wpfair-redirect' ),
					'type'        => 'string',
					'enum'        => Redirect_Store::QUERY_MODES,
					'context'     => $ctx,
				),
				'target_type'    => array(
					'description' => __( 'Kind of target.', 'wpfair-redirect' ),
					'type'        => 'string',
					'enum'        => Redirect_Store::TARGETS,
					'context'     => $ctx,
				),
				'target'         => $text( __( 'Target URL or path.', 'wpfair-redirect' ) ),
				'target_id'      => array(
					'description' => __( 'Target post or term ID.', 'wpfair-redirect' ),
					'type'        => 'integer',
					'minimum'     => 0,
					'context'     => $ctx,
				),
				'target_url'     => $read( __( 'Resolved target URL.', 'wpfair-redirect' ) ),
				'source_url'     => $read( __( 'URL of an exact source on this site, to try the redirect; empty for patterns.', 'wpfair-redirect' ) ),
				'target_title'   => $read( __( 'Title of the target post or term.', 'wpfair-redirect' ) ),
				'status_code'    => array(
					'description' => __( 'HTTP status code.', 'wpfair-redirect' ),
					'type'        => 'integer',
					'enum'        => Redirect_Store::CODES,
					'context'     => $ctx,
				),
				'conditions'     => array(
					'description' => __( 'Conditions that must all pass.', 'wpfair-redirect' ),
					'type'        => 'array',
					'maxItems'    => Conditions::MAX,
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'type'     => array( 'type' => 'string' ),
							'operator' => array( 'type' => 'string' ),
							'value'    => array( 'type' => 'string' ),
						),
					),
					'context'     => $ctx,
				),
				'group_name'     => $text( __( 'Group.', 'wpfair-redirect' ), 100 ),
				'note'           => $text( __( 'Note.', 'wpfair-redirect' ), 500 ),
				'enabled'        => $bool( __( 'Whether the redirect is active.', 'wpfair-redirect' ) ),
				'position'       => array(
					'description' => __( 'Order among pattern redirects; lower runs first.', 'wpfair-redirect' ),
					'type'        => 'integer',
					'context'     => $ctx,
				),
				'starts_at'      => $date( __( 'Active from, UTC.', 'wpfair-redirect' ) ),
				'ends_at'        => $date( __( 'Active until, UTC.', 'wpfair-redirect' ) ),
				'max_hits'       => array(
					'description' => __( 'Hits after which the redirect ends; 0 for no limit.', 'wpfair-redirect' ),
					'type'        => 'integer',
					'minimum'     => 0,
					'maximum'     => Redirect_Store::MAX_HITS,
					'context'     => $ctx,
				),
				'rotation'       => array(
					'description' => __( 'Further targets of a short link, chosen at random by weight or in turn; null for one target.', 'wpfair-redirect' ),
					'type'        => array( 'object', 'null' ),
					'properties'  => array(
						'mode'    => array(
							'type' => 'string',
							'enum' => array( 'random', 'turn' ),
						),
						'weight'  => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => Rotation::MAX_WEIGHT,
						),
						'targets' => array(
							'type'     => 'array',
							'maxItems' => Rotation::MAX_TARGETS,
							'items'    => array(
								'type'       => 'object',
								'properties' => array(
									'url'    => array(
										'type'      => 'string',
										'maxLength' => 2000,
									),
									'weight' => array(
										'type'    => 'integer',
										'minimum' => 1,
										'maximum' => Rotation::MAX_WEIGHT,
									),
								),
							),
						),
					),
					'context'     => $ctx,
				),
				'fallback'       => $text( __( 'Where visitors go after the end (end date or hit limit); empty for nowhere.', 'wpfair-redirect' ), 2000 ),
				'hits'           => $read( __( 'Number of hits.', 'wpfair-redirect' ), 'integer' ),
				'spark'          => $read( __( 'Hits per day of the last 30 days, oldest first; only in the list, empty without hits.', 'wpfair-redirect' ), 'array' ) + array( 'items' => array( 'type' => 'integer' ) ),
				'last_hit'       => $read( __( 'Last hit, UTC.', 'wpfair-redirect' ), array( 'string', 'null' ) ),
				'target_status'  => $read( __( 'Answer of the external target at the last check: HTTP status, 1 for no answer, 2 for not checked, 0 for never checked.', 'wpfair-redirect' ), 'integer' ),
				'target_checked' => $read( __( 'When the target was last checked, UTC.', 'wpfair-redirect' ), array( 'string', 'null' ) ),
				'origin'         => $text( __( 'Where the redirect came from: manual, auto or import:<source>.', 'wpfair-redirect' ), 60 ),
				'kind'           => array(
					'description' => __( 'Redirect or short link.', 'wpfair-redirect' ),
					'type'        => 'string',
					'enum'        => Redirect_Store::KINDS,
					'context'     => $ctx,
				),
				'nofollow'       => $bool( __( 'Send X-Robots-Tag: noindex, nofollow.', 'wpfair-redirect' ) ),
				'created_by'     => $read( __( 'User who created the redirect.', 'wpfair-redirect' ), 'integer' ),
				'created_at'     => $read( __( 'Created, UTC.', 'wpfair-redirect' ) ),
				'updated_at'     => $read( __( 'Last changed, UTC.', 'wpfair-redirect' ) ),
			),
		);
		return $this->add_additional_fields_schema( $this->schema );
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
		$string = static fn( array $values = array() ) => array_filter(
			array(
				'type' => 'string',
				'enum' => $values ? array_merge( array( '' ), $values ) : null,
			)
		);
		return $params + array(
			'kind'        => $string( Redirect_Store::KINDS ),
			'origin'      => $string(),
			'match_type'  => $string( Redirect_Store::MATCH_TYPES ),
			'group'       => $string(),
			'status_code' => array( 'type' => 'integer' ),
			'enabled'     => array( 'type' => 'boolean' ),
			'orderby'     => $string( array( 'id', 'source', 'hits', 'last_hit', 'created_at', 'updated_at', 'position', 'status_code' ) ),
			'order'       => $string( array( 'asc', 'desc' ) ),
		);
	}

	/**
	 * Error for an unknown ID.
	 */
	private function not_found(): WP_Error {
		return new WP_Error( 'rest_not_found', __( 'This redirect does not exist. It may have been deleted already.', 'wpfair-redirect' ), array( 'status' => 404 ) );
	}
}
