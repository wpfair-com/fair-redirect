<?php
/**
 * `wpfair-redirect/v1/test`, `health`, `health/<id>/shorten` and `overview` (#11, #14): the URL tester, the
 * health check with its one fix, and the numbers of the Overview tab.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Rest;

use Wpfair\Redirect\Error_Store;
use Wpfair\Redirect\Health;
use Wpfair\Redirect\Link_Scan;
use Wpfair\Redirect\Target_Check;
use Wpfair\Redirect\Import\Importer;
use Wpfair\Redirect\Redirect_Store;
use Wpfair\Redirect\Rotation;
use Wpfair\Redirect\Stats;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Tester, health check and overview.
 */
class Tools_Controller extends Controller {

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$permission = array( $this, 'permissions_check' );
		register_rest_route(
			$this->namespace,
			'/test',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'test' ),
				'permission_callback' => $permission,
				'args'                => array(
					'url'       => array(
						'description' => __( 'URL or path of this site to test.', 'wpfair-redirect' ),
						'type'        => 'string',
						'required'    => true,
						'maxLength'   => 2000,
					),
					'logged_in' => array( 'type' => 'boolean' ),
					'mobile'    => array( 'type' => 'boolean' ),
					'language'  => array( 'type' => 'string' ),
					'referrer'  => array( 'type' => 'string' ),
					'country'   => array(
						'description' => __( 'Two-letter country code the visitor comes from.', 'wpfair-redirect' ),
						'type'        => 'string',
						'pattern'     => '^[A-Za-z]{2}$',
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/health',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => static fn( WP_REST_Request $request ) => rest_ensure_response( Health::cached( (bool) $request['fresh'] ) ),
				'permission_callback' => $permission,
				'args'                => array(
					'fresh' => array(
						'description' => __( 'Run the check again instead of returning the stored result.', 'wpfair-redirect' ),
						'type'        => 'boolean',
						'default'     => false,
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/health/targets',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => static function ( WP_REST_Request $request ) {
					// The server's clock decides, never the browser's: the first batch starts the check and
					// returns its start, the next batches send it back.
					$since = $request['since'] ? gmdate( 'Y-m-d H:i:s', (int) strtotime( (string) $request['since'] ) ) : current_time( 'mysql', true );
					return rest_ensure_response( Target_Check::run( $since ) + array( 'since' => str_replace( ' ', 'T', $since ) . 'Z' ) );
				},
				'permission_callback' => $permission,
				'args'                => array(
					'since' => array(
						'description' => __( 'Start of this check as the first batch returned it, UTC; empty for a new check.', 'wpfair-redirect' ),
						'type'        => 'string',
						'format'      => 'date-time',
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/health/(?P<id>\d+)/shorten',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'shorten' ),
				'permission_callback' => $permission,
			)
		);
		register_rest_route(
			$this->namespace,
			'/stats',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'stats' ),
					'permission_callback' => $permission,
					'args'                => array(
						'kind'  => array(
							'description' => __( 'redirect or short: the two parts of the statistics page.', 'wpfair-redirect' ),
							'type'        => 'string',
							'enum'        => array( 'redirect', 'short' ),
							'default'     => 'short',
						),
						'from'  => array(
							'description' => __( 'First day, YYYY-MM-DD (UTC); 30 days before to by default.', 'wpfair-redirect' ),
							'type'        => 'string',
							'pattern'     => '^\\d{4}-\\d{2}-\\d{2}$',
						),
						'to'    => array(
							'description' => __( 'Last day, YYYY-MM-DD (UTC); today by default.', 'wpfair-redirect' ),
							'type'        => 'string',
							'pattern'     => '^\\d{4}-\\d{2}-\\d{2}$',
						),
						'ids'   => array(
							'description' => __( 'Only these redirects or short links.', 'wpfair-redirect' ),
							'type'        => 'array',
							'items'       => array( 'type' => 'integer' ),
							'default'     => array(),
						),
						'group' => array(
							'description' => __( 'Only this group.', 'wpfair-redirect' ),
							'type'        => 'string',
							'default'     => '',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => static function ( WP_REST_Request $request ) {
						// A bare DELETE, from a script with a wrong path, must not wipe every statistic (#115).
						if ( true !== $request['all'] ) {
							return new WP_Error(
								'wpfair_redirect_clear_needs_all',
								__( 'Nothing was deleted. To delete every statistic, send all=true.', 'wpfair-redirect' ),
								array( 'status' => 400 )
							);
						}
						Stats::clear();
						return rest_ensure_response( array( 'deleted' => true ) );
					},
					'permission_callback' => $permission,
					'args'                => array(
						'all' => array(
							'description' => __( 'Set to true to delete every statistic. Without it, nothing is deleted.', 'wpfair-redirect' ),
							'type'        => 'boolean',
							'default'     => false,
						),
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/overview',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'overview' ),
				'permission_callback' => $permission,
			)
		);
	}

	/**
	 * Traces a URL.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function test( $request ) {
		$context = array();
		foreach ( array( 'logged_in', 'mobile' ) as $key ) {
			if ( null !== $request[ $key ] ) {
				$context[ $key ] = (bool) $request[ $key ];
			}
		}
		foreach ( array( 'language', 'referrer' ) as $key ) {
			if ( $request[ $key ] ) {
				$context[ $key ] = strtolower( (string) $request[ $key ] );
			}
		}
		// `XX` means unknown, as in Conditions::country().
		if ( $request['country'] && 'XX' !== strtoupper( (string) $request['country'] ) ) {
			$context['country'] = strtoupper( (string) $request['country'] );
		}
		return rest_ensure_response( Health::trace( (string) $request['url'], $context, true ) );
	}

	/**
	 * The statistics page (#141): redirects or short links in a range of days, all or the chosen ones.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function stats( $request ) {
		$to    = (string) ( $request['to'] ?? '' );
		$to    = '' !== $to ? $to : gmdate( 'Y-m-d' );
		$from  = (string) ( $request['from'] ?? '' );
		$from  = '' !== $from ? $from : gmdate( 'Y-m-d', (int) strtotime( $to . ' UTC' ) - 29 * DAY_IN_SECONDS );
		$first = strtotime( $from . ' UTC' );
		$last  = strtotime( $to . ' UTC' );
		// A day that does not exist (2026-02-30) or a range backwards, or longer than ten years.
		if ( false === $first || false === $last || gmdate( 'Y-m-d', $first ) !== $from || gmdate( 'Y-m-d', $last ) !== $to || $first > $last || $last - $first > 3660 * DAY_IN_SECONDS ) {
			return new WP_Error(
				'wpfair_redirect_stats_range',
				__( 'The date range is not valid. Choose a start day before the end day.', 'wpfair-redirect' ),
				array( 'status' => 400 )
			);
		}
		$ids      = array_map( 'intval', (array) $request['ids'] );
		$settings = wpfair_redirect_get_settings();
		$data     = Stats::range( (string) $request['kind'], $from, $to, $ids, (string) $request['group'] );
		// One rotating short link: its clicks per target (#64), counted since it rotates, without days.
		$data['targets'] = array();
		if ( 1 === count( $ids ) ) {
			$row = Redirect_Store::get( $ids[0] );
			if ( $row && $row['rotation'] ) {
				$data['targets'] = Rotation::hits( $row );
			}
		}
		$data['enabled'] = (bool) $settings['stats'];
		// Days the daily rows are kept: before that the chart has nothing to show.
		$data['retention'] = (int) $settings['stats_days'];
		return rest_ensure_response( $data );
	}

	/**
	 * Fixes a chain.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function shorten( $request ) {
		$result = Health::shorten( (int) $request['id'] );
		return is_wp_error( $result ) ? $result : rest_ensure_response( array( 'fixed' => true ) );
	}

	/**
	 * Numbers of the Overview tab.
	 *
	 * @return WP_REST_Response
	 */
	public function overview() {
		return rest_ensure_response(
			array(
				'redirects'    => Redirect_Store::count( array( 'kind' => 'redirect' ) ),
				'short'        => Redirect_Store::count( array( 'kind' => 'short' ) ),
				'disabled'     => Redirect_Store::count( array( 'enabled' => false ) ),
				'errors'       => Error_Store::counts(),
				'stats'        => Stats::summary( 30 ),
				// Broken links (#117): open ones, and whether a scan ever ran.
				'links'        => array(
					'open'    => Link_Scan::open_count(),
					'scanned' => 'idle' !== Link_Scan::state()['phase'],
				),
				// Plugins whose redirects were imported and still redirect, perhaps before wpfair Redirect.
				'still_active' => Importer::still_active(),
				'settings'     => array(
					'stats'       => (bool) wpfair_redirect_get_settings()['stats'],
					'log_404'     => (bool) wpfair_redirect_get_settings()['log_404'],
					'check_links' => (bool) wpfair_redirect_get_settings()['check_links'],
				),
			)
		);
	}
}
