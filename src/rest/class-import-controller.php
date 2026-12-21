<?php
/**
 * `wpfair-redirect/v1/import/…` and `export` (#16, #17): detected sources, dry run and import in batches,
 * undo, rows from a file, and the export formats.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Rest;

use Wpfair\Redirect\Import\Exporter;
use Wpfair\Redirect\Import\Importer;
use Wpfair\Redirect\Redirect_Store;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Import and export.
 */
class Import_Controller extends Controller {

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$permission = array( $this, 'permissions_check' );
		$batch      = array(
			'offset'  => array(
				'type'    => 'integer',
				'minimum' => 0,
				'default' => 0,
			),
			'limit'   => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 1000,
				'default' => Importer::BATCH,
			),
			'dry_run' => array(
				'type'    => 'boolean',
				'default' => false,
			),
		);
		register_rest_route(
			$this->namespace,
			'/import/sources',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => static fn( WP_REST_Request $request ) => rest_ensure_response( Importer::detect( (bool) $request['all'] ) ),
				'permission_callback' => $permission,
				'args'                => array(
					'all' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		// Marks the rows of one file import (#112): the first batch that imports gets it, the next ones send it.
		$run = array(
			'description' => __( 'The file import the rows belong to, as the first batch answered it.', 'wpfair-redirect' ),
			'type'        => 'string',
			'pattern'     => Importer::RUN_PATTERN,
		);
		register_rest_route(
			$this->namespace,
			'/import/file',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					// The latest file imports that still have rows, for Undo after a reload (#183).
					'callback'            => static fn() => rest_ensure_response( array( 'runs' => Redirect_Store::file_runs( 5 ) ) ),
					'permission_callback' => $permission,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'file' ),
					'permission_callback' => $permission,
					'args'                => $batch + array(
						'rows' => array(
							'description' => __( 'Redirects with the columns of the CSV export.', 'wpfair-redirect' ),
							'type'        => 'array',
							'items'       => array( 'type' => 'object' ),
							'maxItems'    => 1000,
							'required'    => true,
						),
						'run'  => $run,
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					// One file import, by the run its first batch answered with; without a run the rows of file
					// imports from before runs existed.
					'callback'            => static fn( WP_REST_Request $request ) => rest_ensure_response( array( 'deleted' => Importer::undo( Importer::file_origin( (string) $request['run'] ) ) ) ),
					'permission_callback' => $permission,
					'args'                => array( 'run' => $run ),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/import/(?P<source>[a-z0-9-]+)/dismiss',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'dismiss' ),
				'permission_callback' => $permission,
			)
		);
		register_rest_route(
			$this->namespace,
			'/import/(?P<source>[a-z0-9-]+)/items',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'import_items' ),
				'permission_callback' => $permission,
				'args'                => array(
					'items' => array(
						'description' => __( 'The items of the dry run the user chose.', 'wpfair-redirect' ),
						'type'        => 'array',
						'items'       => array( 'type' => 'object' ),
						'maxItems'    => 1000,
						'required'    => true,
					),
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/import/(?P<source>[a-z0-9-]+)',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'import' ),
					'permission_callback' => $permission,
					'args'                => $batch + array(
						'phase' => array(
							'type'    => 'string',
							'enum'    => array( 'redirects', '404s' ),
							'default' => 'redirects',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'undo' ),
					'permission_callback' => $permission,
				),
			)
		);
		register_rest_route(
			$this->namespace,
			'/export',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => static fn( WP_REST_Request $request ) => rest_ensure_response( Exporter::export( (string) $request['format'], (array) $request['ids'] ) ),
				'permission_callback' => $permission,
				'args'                => array(
					'format' => array(
						'type'     => 'string',
						'enum'     => Exporter::FORMATS,
						'required' => true,
					),
					'ids'    => array(
						'description' => __( 'Redirects to export; all when empty.', 'wpfair-redirect' ),
						'type'        => 'array',
						'items'       => array( 'type' => 'integer' ),
						'default'     => array(),
					),
				),
			)
		);
	}

	/**
	 * One batch of a source.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function import( $request ) {
		$source = Importer::source( (string) $request['source'] );
		if ( ! $source ) {
			return $this->unknown();
		}
		return rest_ensure_response( Importer::run( $source, (string) $request['phase'], (int) $request['offset'], (int) $request['limit'], (bool) $request['dry_run'] ) );
	}

	/**
	 * Closes the warning that a source still redirects; the user turned it off where we cannot see it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function dismiss( WP_REST_Request $request ) {
		$source = Importer::source( (string) $request['source'] );
		if ( ! $source ) {
			return new WP_Error( 'wpfair_redirect_source', __( 'This import source does not exist.', 'wpfair-redirect' ), array( 'status' => 404 ) );
		}
		Importer::dismiss( $source->id() );
		return rest_ensure_response( Importer::still_active() );
	}

	/**
	 * Imports the items the user chose from the dry run. They are validated like every redirect and
	 * marked with the source's origin, so "Undo import" removes them too.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function import_items( $request ) {
		$source = Importer::source( (string) $request['source'] );
		if ( ! $source ) {
			return $this->unknown();
		}
		$items = array_values( array_filter( (array) $request['items'], 'is_array' ) );
		return rest_ensure_response( Importer::items( $items, 'import:' . $source->id(), 0, max( 1, count( $items ) ), false, count( $items ) ) );
	}

	/**
	 * Undoes the import of a source.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function undo( $request ) {
		$source = Importer::source( (string) $request['source'] );
		if ( ! $source ) {
			return $this->unknown();
		}
		return rest_ensure_response( array( 'deleted' => Importer::undo( 'import:' . $source->id() ) ) );
	}

	/**
	 * Rows from a file, checked or imported.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function file( $request ) {
		$rows  = (array) $request['rows'];
		$items = Importer::file_items( $rows );
		$run   = (string) $request['run'];
		if ( '' === $run && ! $request['dry_run'] ) {
			$run = Importer::new_run();
		}
		$result = Importer::items( $items, Importer::file_origin( $run ), (int) $request['offset'], max( 1, count( $rows ) ), (bool) $request['dry_run'], count( $rows ) );
		return rest_ensure_response( $result + ( '' !== $run ? array( 'run' => $run ) : array() ) );
	}

	/**
	 * Error for an unknown source.
	 */
	private function unknown(): WP_Error {
		return new WP_Error( 'rest_not_found', __( 'This import source is not known. Reload the page and choose a source from the list.', 'wpfair-redirect' ), array( 'status' => 404 ) );
	}
}
