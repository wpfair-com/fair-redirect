<?php
/**
 * Runs imports (#16, #17): the registry of sources, detection, dry run and import in batches, undo, and
 * rows from a file. Every write goes through Redirect_Store, so imported redirects are validated like
 * manual ones; what already exists (same source and match type) is counted and left alone.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import;

use Wpfair\Redirect\Error_Log;
use Wpfair\Redirect\Error_Store;
use Wpfair\Redirect\Redirect_Store;
use Wpfair\Redirect\Stats;

defined( 'ABSPATH' ) || exit;

/**
 * Import runner.
 */
class Importer {

	/** Rows per batch unless the caller asks for fewer. */
	const BATCH = 500;

	/**
	 * Every known source, keyed by ID.
	 *
	 * @return array<string,Source>
	 */
	public static function sources(): array {
		$sources = array();
		foreach ( glob( __DIR__ . '/sources/class-*.php' ) as $file ) {
			require_once $file;
		}
		foreach ( get_declared_classes() as $class ) {
			if ( is_subclass_of( $class, Source::class ) && ! ( new \ReflectionClass( $class ) )->isAbstract() ) {
				$source                   = new $class();
				$sources[ $source->id() ] = $source;
			}
		}
		/**
		 * Import sources; add an instance of a Wpfair\Redirect\Import\Source subclass to support another plugin.
		 *
		 * @param array<string,Source> $sources Sources keyed by ID.
		 */
		$sources = (array) apply_filters( 'wpfair_redirect_import_sources', $sources );
		ksort( $sources );
		return array_filter( $sources, static fn( $source ) => $source instanceof Source );
	}

	/**
	 * One source.
	 *
	 * @param string $id Source ID.
	 */
	public static function source( string $id ): ?Source {
		return self::sources()[ $id ] ?? null;
	}

	/**
	 * Sources that have data, with their counts.
	 *
	 * @param bool $all Also list sources without data.
	 * @return array<int,array<string,mixed>>
	 */
	public static function detect( bool $all = false ): array {
		$found = array();
		foreach ( self::sources() as $id => $source ) {
			$redirects = $source->detect();
			$errors    = $source->detect_404();
			if ( ! $all && ! $redirects && ! $errors ) {
				continue;
			}
			$found[] = array(
				'id'           => $id,
				'label'        => $source->label(),
				'redirects'    => $redirects,
				'errors'       => $errors,
				'imported'     => Redirect_Store::count( array( 'origin' => 'import:' . $id ) ),
				'drops_data'   => $source->drops_data(),
				'notes'        => $source->notes(),
				'active'       => $source->active(),
				'turn_off'     => $source->turn_off(),
				'turn_off_url' => $source->turn_off_url(),
			);
		}
		return $found;
	}

	/** Option with the sources whose warning the user closed: they turned the redirects off themselves. */
	const DISMISSED = 'wpfair_redirect_dismissed';

	/**
	 * Sources whose warning was closed.
	 *
	 * @return string[]
	 */
	public static function dismissed(): array {
		return array_values( array_filter( (array) get_option( self::DISMISSED, array() ), 'is_string' ) );
	}

	/**
	 * Closes the warning of a source: users turned its redirects off where wpfair Redirect cannot see it.
	 *
	 * @param string $id Source ID.
	 */
	public static function dismiss( string $id ): void {
		update_option( self::DISMISSED, array_values( array_unique( array_merge( self::dismissed(), array( $id ) ) ) ), false );
	}

	/**
	 * Opens the warning of a source again.
	 *
	 * @param string $id Source ID.
	 */
	private static function undismiss( string $id ): void {
		if ( in_array( $id, self::dismissed(), true ) ) {
			update_option( self::DISMISSED, array_values( array_diff( self::dismissed(), array( $id ) ) ), false );
		}
	}

	/**
	 * Plugins whose redirects were imported and that still redirect: active, with redirects left. Shown on
	 * the Overview until they are turned off, because they may answer before wpfair Redirect.
	 *
	 * @return array<int,array{id: string, label: string, redirects: int, imported: int, turn_off: string, turn_off_url: string}>
	 */
	public static function still_active(): array {
		$found = array();
		foreach ( self::sources() as $id => $source ) {
			$imported = Redirect_Store::count( array( 'origin' => 'import:' . $id ) );
			if ( ! $imported || in_array( $id, self::dismissed(), true ) || ! $source->active() ) {
				continue;
			}
			$redirects = $source->detect();
			if ( ! $redirects ) {
				continue;
			}
			$found[] = array(
				'id'           => $id,
				'label'        => $source->label(),
				'redirects'    => $redirects,
				'imported'     => $imported,
				'turn_off'     => $source->turn_off(),
				'turn_off_url' => $source->turn_off_url(),
			);
		}
		return $found;
	}

	/**
	 * One batch of an import or a dry run.
	 *
	 * @param Source $source  Source.
	 * @param string $phase   redirects or 404s.
	 * @param int    $offset  Items already processed.
	 * @param int    $limit   Items in this batch.
	 * @param bool   $dry_run Count only, write nothing.
	 * @return array<string,mixed>|\WP_Error A failed read or write of the click history (#207).
	 */
	public static function run( Source $source, string $phase, int $offset, int $limit = self::BATCH, bool $dry_run = false ) {
		$limit = max( 1, min( 1000, $limit ) );
		if ( '404s' === $phase ) {
			$items = $source->read_404( $offset, $limit );
			if ( ! $dry_run ) {
				foreach ( $items as $entry ) {
					Error_Store::merge( $entry );
				}
			}
			return self::result( count( $items ), count( $items ), 0, array(), $offset, $limit, $source->detect_404() );
		}
		return self::items( $source->read( $offset, $limit ), 'import:' . $source->id(), $offset, $limit, $dry_run, $source->detect() );
	}

	/**
	 * Writes the click history of one redirect just created (#207), inside the transaction of its insert.
	 *
	 * @param Source              $source Source.
	 * @param int                 $id     Redirect ID.
	 * @param array<string,mixed> $item   The item it was created from.
	 * @return int|\WP_Error Hits added to the daily statistics; a failed read or write.
	 */
	private static function history( Source $source, int $id, array $item ) {
		$links = $source->history_links( array( $id => $item ) );
		if ( is_wp_error( $links ) || ! isset( $links[ $id ] ) ) {
			return is_wp_error( $links ) ? $links : 0;
		}
		$history = $source->history( $links[ $id ] );
		if ( is_wp_error( $history ) ) {
			return $history;
		}
		$hits = Stats::import( $id, $history );
		return false === $hits ? self::history_failed() : $hits;
	}

	/**
	 * Runs a transaction statement; WordPress has no API for transactions. On tables without them (MyISAM)
	 * they do nothing, and a request lost in between can leave a redirect without its history.
	 *
	 * @param string $statement START TRANSACTION, COMMIT or ROLLBACK.
	 */
	private static function transaction( string $statement ): bool {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control, no data.
		switch ( $statement ) {
			case 'START TRANSACTION':
				$done = $wpdb->query( 'START TRANSACTION' );
				break;
			case 'COMMIT':
				$done = $wpdb->query( 'COMMIT' );
				break;
			default:
				$done = $wpdb->query( 'ROLLBACK' );
		}
		// phpcs:enable
		return false !== $done;
	}

	/**
	 * The error of a click history that could not be saved.
	 */
	private static function history_failed(): \WP_Error {
		return new \WP_Error( 'wpfair_redirect_history', __( 'The click history of a link could not be saved, so the link was not imported. Start the import again; links imported before stay.', 'wpfair-redirect' ), array( 'status' => 500 ) );
	}

	/**
	 * Imports or checks a list of items.
	 *
	 * @param array<int,array<string,mixed>> $items   Items in the stored form, skip items, or `many` groups.
	 * @param string                         $origin  Origin of the new rows.
	 * @param int                            $offset  Offset of the batch.
	 * @param int                            $limit   Size of the batch.
	 * @param bool                           $dry_run Count only.
	 * @param int                            $total   Items in the whole source.
	 * @return array<string,mixed>|\WP_Error A failed read or write of the click history (#207); links
	 *                                    created before it in the batch stay, with their history.
	 */
	public static function items( array $items, string $origin, int $offset, int $limit, bool $dry_run, int $total ) {
		$source = str_starts_with( $origin, 'import:' ) ? self::source( substr( $origin, 7 ) ) : null;
		if ( $dry_run || ! $source ) {
			return self::import_items( $items, $origin, $offset, $limit, $dry_run, $total );
		}
		// One import of a source at a time (#207): two overlapping requests would both pass the duplicate
		// check and create the same redirect, with its history, twice.
		$lock = self::lock( $source );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			return self::import_items( $items, $origin, $offset, $limit, $dry_run, $total );
		} finally {
			self::unlock( $lock );
		}
	}

	/**
	 * Takes the database lock of a source's import; waits up to 5 seconds for another request to finish.
	 *
	 * @param Source $source Source.
	 * @return string|\WP_Error The lock's name; the error when another import holds it.
	 */
	private static function lock( Source $source ) {
		global $wpdb;
		// One name per site and source, at most the 64 characters MySQL allows.
		$name = substr( $wpdb->prefix . 'wpfair_redirect_import_' . get_current_blog_id() . '_' . $source->id(), 0, 64 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, no data.
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 5 ) ) ) {
			return new \WP_Error(
				'wpfair_redirect_import_running',
				sprintf(
					/* translators: %s: plugin name */
					__( 'Another import from %s is running. Try again in a moment.', 'wpfair-redirect' ),
					$source->label()
				),
				array( 'status' => 409 )
			);
		}
		return $name;
	}

	/**
	 * Releases the lock of an import.
	 *
	 * @param string $name The lock's name.
	 */
	private static function unlock( string $name ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, no data.
	}

	/**
	 * Whether the tables an import writes roll back (InnoDB). Read once per request; tests set it.
	 *
	 * @var bool|null
	 */
	public static ?bool $transactional = null;

	/**
	 * Whether a failed history can be rolled back with its redirect: every table it writes is InnoDB. Where
	 * it is not (MyISAM), a failed history deletes the redirect it was written for instead (#207).
	 */
	private static function transactional(): bool {
		global $wpdb;
		if ( null === self::$transactional ) {
			$tables = wpfair_redirect_tables();
			$names  = array( $tables['redirects'], $tables['stats'], $tables['pages'], $tables['breakdown'] );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- once per request, before an import with history.
			$engines             = $wpdb->get_col( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s, %s, %s)', $names[0], $names[1], $names[2], $names[3] ) );
			self::$transactional = '' === $wpdb->last_error && 4 === count( $engines ) && 4 === count( array_filter( $engines, static fn( $engine ) => 'innodb' === strtolower( (string) $engine ) ) );
		}
		return self::$transactional;
	}

	/**
	 * Imports or checks a list of items; items() takes the lock first.
	 *
	 * @param array<int,array<string,mixed>> $items   Items.
	 * @param string                         $origin  Origin of the new rows.
	 * @param int                            $offset  Offset of the batch.
	 * @param int                            $limit   Size of the batch.
	 * @param bool                           $dry_run Count only.
	 * @param int                            $total   Items in the whole source.
	 * @return array<string,mixed>|\WP_Error
	 */
	private static function import_items( array $items, string $origin, int $offset, int $limit, bool $dry_run, int $total ) {
		if ( ! $dry_run && str_starts_with( $origin, 'import:' ) ) {
			// A new import of a source brings its warning back, if the plugin still redirects.
			self::undismiss( substr( $origin, 7 ) );
		}
		// One row of the other plugin can become several redirects (`many`), e.g. one per condition target.
		$rows = count( $items );
		$flat = array();
		foreach ( $items as $item ) {
			foreach ( isset( $item['many'] ) ? (array) $item['many'] : array( $item ) as $one ) {
				$flat[] = $one;
			}
		}
		$items     = $flat;
		$preview   = array();
		$created   = 0;
		$exists    = 0;
		$skipped   = array();
		$seen      = array();
		$new_items = array();
		// The statistics of the other plugin come along with the redirects created here (#207).
		$source  = str_starts_with( $origin, 'import:' ) ? self::source( substr( $origin, 7 ) ) : null;
		$history = ! $dry_run && $source ? $source->keeps_history() : false;
		if ( is_wp_error( $history ) ) {
			return $history;
		}
		$hits = 0;
		if ( ! $dry_run ) {
			Redirect_Store::defer();
		}
		foreach ( $items as $item ) {
			if ( isset( $item['skip'] ) ) {
				$skipped[] = self::skipped( $item, (string) $item['skip'] );
				$preview[] = self::preview( $item, null, 'skipped', (string) $item['skip'] );
				continue;
			}
			$item['origin'] = $origin;
			$base           = Redirect_Store::defaults();
			if ( 'short' === ( $item['kind'] ?? '' ) ) {
				$settings            = wpfair_redirect_get_settings();
				$base['status_code'] = $settings['short_code'];
				$base['nofollow']    = $settings['short_nofollow'];
			}
			$row   = Redirect_Store::prepare( $item, $base );
			$valid = Redirect_Store::validate( $row );
			// Two items of the same batch with the same source: the second one exists once the first is in.
			$key = Redirect_Store::source_hash( $row ) . '|' . $row['match_type'] . '|' . wp_json_encode( $row['conditions'] ) . '|' . $row['source'];
			if ( true === $valid && isset( $seen[ $key ] ) ) {
				++$exists;
				$preview[] = self::preview( $item, $row, 'exists', '' );
				continue;
			}
			if ( true !== $valid ) {
				if ( 'wpfair_redirect_duplicate' === $valid->get_error_code() ) {
					++$exists;
					$preview[] = self::preview( $item, $row, 'exists', '' );
				} else {
					$skipped[] = self::skipped( $item, $valid->get_error_message() );
					$preview[] = self::preview( $item, $row, 'skipped', $valid->get_error_message() );
				}
				continue;
			}
			$seen[ $key ] = true;
			if ( $dry_run ) {
				++$created;
				$new_items[ count( $preview ) ] = $item;
				$preview[]                      = self::preview( $item, $row, 'new', '' );
				continue;
			}
			// With a click log, each redirect and its history are stored in one transaction: a failed read or
			// write, or a lost request, keeps neither, and the next import brings both (#207).
			// The stale mark before the transaction: a rollback must not take it along (#220).
			Redirect_Store::mark_writes();
			if ( $history && ! self::transaction( 'START TRANSACTION' ) ) {
				Redirect_Store::resume();
				return self::history_failed();
			}
			$id = Redirect_Store::insert( $item );
			if ( $history && is_int( $id ) ) {
				$added = self::history( $source, $id, $item );
				if ( is_wp_error( $added ) ) {
					self::transaction( 'ROLLBACK' );
					if ( ! self::transactional() ) {
						// Nothing rolls back on these tables: the redirect goes with what was written of its history,
						// so it is really not imported and the next import brings both.
						Redirect_Store::delete( array( $id ) );
					}
					Redirect_Store::resume();
					return $added;
				}
				$hits += $added;
			}
			if ( $history && ! self::transaction( 'COMMIT' ) ) {
				self::transaction( 'ROLLBACK' );
				Redirect_Store::resume();
				return self::history_failed();
			}
			if ( is_int( $id ) ) {
				++$created;
			} else {
				$skipped[] = self::skipped( $item, $id->get_error_message() );
			}
		}
		if ( ! $dry_run ) {
			Redirect_Store::resume();
			if ( $created ) {
				Error_Log::resolve_open();
			}
		}
		$result         = self::result( $rows, $created, $exists, $skipped, $offset, $limit, $total );
		$result['hits'] = $hits;
		if ( $dry_run ) {
			// Hits each new item brings along, so the dialog can count them for the items the user chooses.
			$hits = $source && $new_items ? $source->hits( $new_items ) : array();
			if ( is_wp_error( $hits ) ) {
				return $hits;
			}
			foreach ( $hits as $index => $count ) {
				$preview[ $index ]['hits'] = $count;
			}
			// The dry run lists every item, so users can see and choose what comes in.
			$result['items'] = $preview;
			$result['hits']  = array_sum( $hits );
		}
		return $result;
	}

	/**
	 * A skipped item for the result: its source, why, and for a CSV file the row it came from (#183).
	 *
	 * @param array<string,mixed> $item   Item.
	 * @param string              $reason Why it is skipped.
	 * @return array<string,mixed>
	 */
	private static function skipped( array $item, string $reason ): array {
		return array(
			'source' => (string) ( $item['source'] ?? '' ),
			'reason' => $reason,
		) + ( ! empty( $item['row'] ) ? array( 'row' => (int) $item['row'] ) : array() );
	}

	/**
	 * One line of the dry run: what the redirect will look like here, its status, and the item itself,
	 * which the browser sends back for the items the user chose.
	 *
	 * @param array<string,mixed>      $item   Item as the source read it.
	 * @param array<string,mixed>|null $row    Prepared row, null for items the source skipped.
	 * @param string                   $status new, exists or skipped.
	 * @param string                   $reason Why it is skipped.
	 * @return array<string,mixed>
	 */
	private static function preview( array $item, ?array $row, string $status, string $reason ): array {
		$target = '';
		if ( $row ) {
			if ( 'post' === $row['target_type'] ) {
				// Titles of private or draft posts only for users who may read them.
				$target = current_user_can( 'read_post', (int) $row['target_id'] ) ? (string) get_the_title( (int) $row['target_id'] ) : '#' . (int) $row['target_id'];
			} elseif ( 'term' === $row['target_type'] ) {
				$term   = get_term( (int) $row['target_id'] );
				$target = $term && ! is_wp_error( $term ) ? $term->name : '';
			} else {
				$target = (string) $row['target'];
			}
		}
		return array(
			'source'     => $row ? (string) $row['source'] : (string) ( $item['source'] ?? '' ),
			'target'     => $target,
			'code'       => $row ? (int) $row['status_code'] : 0,
			'match_type' => $row ? (string) $row['match_type'] : '',
			'kind'       => $row ? (string) $row['kind'] : 'redirect',
			'status'     => $status,
			'reason'     => $reason,
			'item'       => 'new' === $status ? array_diff_key( $item, array( 'origin' => true ) ) : null,
		);
	}

	/**
	 * Result of a batch.
	 *
	 * @param int                            $processed Items read.
	 * @param int                            $created   Imported (or importable in a dry run).
	 * @param int                            $exists    Already present.
	 * @param array<int,array<string,mixed>> $skipped   Skipped items with reasons.
	 * @param int                            $offset    Offset of the batch.
	 * @param int                            $limit     Size of the batch.
	 * @param int                            $total     Items in the source.
	 * @return array<string,mixed>
	 */
	private static function result( int $processed, int $created, int $exists, array $skipped, int $offset, int $limit, int $total ): array {
		$reasons = array();
		foreach ( $skipped as $skip ) {
			$reasons[ $skip['reason'] ] = ( $reasons[ $skip['reason'] ] ?? 0 ) + 1;
		}
		return array(
			'processed' => $processed,
			'created'   => $created,
			'exists'    => $exists,
			'skipped'   => count( $skipped ),
			'reasons'   => $reasons,
			'examples'  => array_slice( $skipped, 0, 20 ),
			'next'      => $offset + $processed,
			'done'      => $processed < $limit,
			'total'     => $total,
		);
	}

	/**
	 * Runs every batch of a source; for WP-CLI and the onboarding notice.
	 *
	 * @param Source $source  Source.
	 * @param bool   $dry_run Count only.
	 * @return array{created: int, exists: int, skipped: int, errors: int, hits: int, reasons: array<string,int>, error?: string}
	 */
	public static function run_all( Source $source, bool $dry_run = false ): array {
		$totals = array(
			'created' => 0,
			'exists'  => 0,
			'skipped' => 0,
			'errors'  => 0,
			'hits'    => 0,
			'reasons' => array(),
		);
		foreach ( array( 'redirects', '404s' ) as $phase ) {
			$offset = 0;
			do {
				$batch = self::run( $source, $phase, $offset, self::BATCH, $dry_run );
				if ( is_wp_error( $batch ) ) {
					$totals['error'] = $batch->get_error_message();
					return $totals;
				}
				$offset = $batch['next'];
				if ( '404s' === $phase ) {
					$totals['errors'] += $batch['created'];
					continue;
				}
				$totals['created'] += $batch['created'];
				$totals['exists']  += $batch['exists'];
				$totals['skipped'] += $batch['skipped'];
				$totals['hits']    += $batch['hits'] ?? 0;
				foreach ( $batch['reasons'] as $reason => $count ) {
					$totals['reasons'][ $reason ] = ( $totals['reasons'][ $reason ] ?? 0 ) + $count;
				}
			} while ( ! $batch['done'] );
		}
		return $totals;
	}

	/**
	 * A file import run (#112): the UTC time it started and four random characters, so Undo removes the
	 * rows of this one file and the Redirects list can name when it came in.
	 */
	const RUN_PATTERN = '^[0-9]{14}-[a-z0-9]{4}$';

	/**
	 * A new file import run.
	 */
	public static function new_run(): string {
		return gmdate( 'YmdHis' ) . '-' . strtolower( wp_generate_password( 4, false ) );
	}

	/**
	 * Origin of the rows of a file import: `import-file:<run>`, or `import-file` without a run (WP-CLI and
	 * imports from before runs existed).
	 *
	 * @param string $run Run.
	 */
	public static function file_origin( string $run ): string {
		return preg_match( '/' . self::RUN_PATTERN . '/', $run ) ? 'import-file:' . $run : 'import-file';
	}

	/**
	 * Undoes an import: deletes exactly the rows it created.
	 *
	 * @param string $origin `import:<source>`, `import-file:<run>` or `import-file`.
	 * @return int Rows deleted.
	 */
	public static function undo( string $origin ): int {
		return Redirect_Store::delete_origin( $origin );
	}

	/**
	 * Rows from a file (CSV mapped in the browser, or our JSON export) in the stored form.
	 *
	 * @param array<int,array<string,mixed>> $rows Rows with the column names of the export.
	 * @return array<int,array<string,mixed>>
	 */
	public static function file_items( array $rows ): array {
		$items = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			// The row of the CSV file in a spreadsheet, which the browser counts (header = row 1), for skipped rows.
			$item = isset( $row['_row'] ) && absint( $row['_row'] ) > 0 ? array( 'row' => absint( $row['_row'] ) ) : array();
			foreach ( array( 'source', 'target', 'match_type', 'query_mode', 'group_name', 'note', 'kind', 'starts_at', 'ends_at', 'fallback', 'target_type' ) as $key ) {
				if ( isset( $row[ $key ] ) && '' !== $row[ $key ] ) {
					$item[ $key ] = (string) $row[ $key ];
				}
			}
			foreach ( array( 'status_code', 'target_id', 'position', 'max_hits' ) as $key ) {
				if ( isset( $row[ $key ] ) && '' !== $row[ $key ] ) {
					$item[ $key ] = (int) $row[ $key ];
				}
			}
			foreach ( array( 'ignore_case', 'ignore_slash', 'enabled', 'nofollow' ) as $key ) {
				if ( isset( $row[ $key ] ) && '' !== $row[ $key ] ) {
					$item[ $key ] = rest_sanitize_boolean( $row[ $key ] );
				}
			}
			if ( isset( $row['rotation'] ) && '' !== $row['rotation'] && 'null' !== $row['rotation'] ) {
				$rotation = is_string( $row['rotation'] ) ? json_decode( $row['rotation'], true ) : $row['rotation'];
				// Broken JSON stays broken, so the short link is refused instead of losing its targets.
				$item['rotation'] = is_array( $rotation ) ? $rotation : 'unreadable';
			}
			if ( isset( $row['conditions'] ) ) {
				$raw        = $row['conditions'];
				$conditions = is_string( $raw ) && '' !== trim( $raw ) ? json_decode( $raw, true ) : $raw;
				if ( is_array( $conditions ) ) {
					$item['conditions'] = $conditions;
				} elseif ( in_array( $raw, array( null, '' ), true ) ) {
					$item['conditions'] = array();
				} else {
					// Broken JSON stays broken, so the redirect is refused instead of losing its conditions.
					$item['conditions'] = array( 'unreadable' );
				}
			}
			// The hits of an export start at 0 here; a hit limit keeps only what was left of it, and a used-up one
			// ends at once, so a restore does not reopen an ended offer.
			if ( ! empty( $item['max_hits'] ) && isset( $row['hits'] ) && '' !== $row['hits'] ) {
				$left = $item['max_hits'] - max( 0, (int) $row['hits'] );
				if ( $left > 0 ) {
					$item['max_hits'] = $left;
				} else {
					$item['max_hits'] = 0;
					$ended            = isset( $item['ends_at'] ) ? strtotime( $item['ends_at'] ) : false;
					$item['ends_at']  = false !== $ended && $ended < time() ? $item['ends_at'] : current_time( 'mysql', true );
				}
			}
			// A post target from another site has no meaning here; keep its URL instead.
			if ( isset( $item['target_type'] ) && in_array( $item['target_type'], array( 'post', 'term' ), true ) && ! empty( $row['target_url'] ) ) {
				$item['target_type'] = 'url';
				$item['target']      = (string) $row['target_url'];
			}
			$items[] = $item;
		}
		return $items;
	}

	/**
	 * CSV records of a text; quoted fields may span lines (a note with a line break). A byte order mark
	 * and empty lines are dropped.
	 *
	 * @param string $text CSV text.
	 * @return array<int,array<int,string>>
	 */
	public static function csv_records( string $text ): array {
		$text = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $text );
		// A stream in memory, not a file: fgetcsv() is the parser that understands quoted line breaks.
		$stream = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- memory stream for fgetcsv(), no file.
		fwrite( $stream, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- see above.
		rewind( $stream );
		$records = array();
		while ( false !== ( $cells = fgetcsv( $stream, 0, ',', '"', '' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- the usual fgetcsv() loop.
			if ( array( null ) !== $cells ) {
				$records[] = array_map( 'strval', $cells );
			}
		}
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- see above.
		return $records;
	}
}
