<?php
/**
 * The click history of imported redirects (#207): a queue of the redirects an import created whose other
 * plugin keeps a click log, worked off in steps of at most $chunk grouped rows. Each step writes its rows and
 * moves the queue in one transaction, so a request that dies or a failed write leaves the queue where it
 * was, and the next run goes on without counting anything twice. The queue lives in one option that is not
 * autoloaded; uninstall removes it.
 *
 * @package Fair\Redirect
 */

namespace Fair\Redirect\Import;

use Fair\Redirect\Stats;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Queue and steps of the history import.
 */
class History {

	/** Option with the queue: redirect ID => source, link, part and offset. */
	const OPTION = 'fair_redirect_import_history';

	/**
	 * Grouped rows of the other plugin's log read per step; bounds the memory of a step. Tests lower it.
	 *
	 * @var int
	 */
	public static int $chunk = 5000;

	/** The parts of a history in their order. */
	const PARTS = array( 'visits', 'referrers', 'total' );

	/**
	 * The queue.
	 *
	 * @return array<int,array{source: string, link: int, part: string, offset: int}>
	 */
	public static function queue(): array {
		$queue = get_option( self::OPTION, array() );
		return is_array( $queue ) ? $queue : array();
	}

	/**
	 * Adds the redirects an import just created. Called inside the transaction of their insert.
	 *
	 * @param string         $source Source ID.
	 * @param array<int,int> $links  Redirect ID => the other plugin's ID of the link.
	 * @return bool Whether the queue was stored.
	 */
	public static function add( string $source, array $links ): bool {
		if ( ! $links ) {
			return true;
		}
		$queue = self::queue();
		foreach ( $links as $id => $link ) {
			$queue[ (int) $id ] = array(
				'source' => $source,
				'link'   => (int) $link,
				'part'   => self::PARTS[0],
				'offset' => 0,
			);
		}
		return self::store( $queue );
	}

	/**
	 * Redirects of a source whose history is not complete yet.
	 *
	 * @param string $source Source ID.
	 */
	public static function pending( string $source ): int {
		return count( array_filter( self::queue(), static fn( array $entry ): bool => $entry['source'] === $source ) );
	}

	/**
	 * Drops the queue of a source, e.g. when its import is undone.
	 *
	 * @param string $source Source ID.
	 */
	public static function forget( string $source ): void {
		$queue = self::queue();
		$left  = array_filter( $queue, static fn( array $entry ): bool => $entry['source'] !== $source );
		if ( count( $left ) !== count( $queue ) ) {
			self::store( $left );
		}
	}

	/**
	 * Works off the queue of a source until it is empty or the time is up; one step at least.
	 *
	 * @param Source $source  Source.
	 * @param float  $seconds Time for this run.
	 * @return array{steps: int, completed: int, pending: int, hits: int, done: bool}|WP_Error A failed write, with nothing of its step kept.
	 */
	public static function run( Source $source, float $seconds = 5.0 ) {
		$start     = microtime( true );
		$steps     = 0;
		$completed = 0;
		$hits      = 0;
		do {
			$queue = array_filter( self::queue(), static fn( array $entry ): bool => $entry['source'] === $source->id() );
			if ( ! $queue ) {
				break;
			}
			$id   = (int) array_key_first( $queue );
			$step = self::step( $source, $id, $queue[ $id ] );
			if ( is_wp_error( $step ) ) {
				return $step;
			}
			++$steps;
			$hits      += $step['hits'];
			$completed += $step['completed'] ? 1 : 0;
		} while ( microtime( true ) - $start < $seconds );
		$pending = self::pending( $source->id() );
		return array(
			'steps'     => $steps,
			'completed' => $completed,
			'pending'   => $pending,
			'hits'      => $hits,
			'done'      => 0 === $pending,
		);
	}

	/**
	 * One step of one redirect: up to $chunk rows of one part, written together with the moved queue.
	 *
	 * @param Source                                                      $source Source.
	 * @param int                                                         $id     Redirect ID.
	 * @param array{source: string, link: int, part: string, offset: int} $entry  Its queue entry.
	 * @return array{hits: int, completed: bool}|WP_Error
	 */
	private static function step( Source $source, int $id, array $entry ) {
		global $wpdb;
		$part   = in_array( $entry['part'], self::PARTS, true ) ? $entry['part'] : 'total';
		$offset = max( 0, (int) $entry['offset'] );
		$rows   = 'total' === $part ? array() : $source->history( (int) $entry['link'], $part, $offset, self::$chunk );
		$next   = $entry;
		if ( 'total' !== $part && count( $rows ) >= self::$chunk ) {
			$next['offset'] = $offset + count( $rows );
		} else {
			$index          = (int) array_search( $part, self::PARTS, true );
			$next['part']   = self::PARTS[ $index + 1 ] ?? '';
			$next['offset'] = 0;
		}
		$queue = self::queue();
		if ( '' === $next['part'] ) {
			unset( $queue[ $id ] );
		} else {
			$queue[ $id ] = $next;
		}
		// The redirect may be gone (deleted or undone meanwhile): its entry goes, nothing is written.
		$exists = (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE id = %d', fair_redirect_tables()['redirects'], $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, once per step.
		if ( ! $exists ) {
			unset( $queue[ $id ] );
			return self::store( $queue ) ? array(
				'hits'      => 0,
				'completed' => true,
			) : self::failed();
		}
		self::begin();
		$hits = 0;
		$ok   = true;
		if ( 'visits' === $part ) {
			$ok   = Stats::add_visits( $id, $rows );
			$hits = (int) array_sum( array_column( $rows, 'hits' ) );
		} elseif ( 'referrers' === $part ) {
			$ok = Stats::add_referrers( $id, $rows );
		} else {
			$total = $source->history_total( (int) $entry['link'] );
			$ok    = Stats::add_total( $id, $total['hits'], $total['last'] );
		}
		if ( ! $ok || ! self::store( $queue ) ) {
			self::rollback();
			return self::failed();
		}
		self::commit();
		return array(
			'hits'      => $hits,
			'completed' => '' === $next['part'],
		);
	}

	/**
	 * Stores the queue; true when it is stored or unchanged.
	 *
	 * @param array<int,array<string,mixed>> $queue Queue.
	 */
	private static function store( array $queue ): bool {
		if ( ! $queue ) {
			delete_option( self::OPTION );
			return false === get_option( self::OPTION, false );
		}
		return update_option( self::OPTION, $queue, false ) || self::queue() === $queue;
	}

	/**
	 * Starts a transaction. WordPress has no API for transactions; the step must write all or nothing.
	 */
	public static function begin(): void {
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control, no data.
	}

	/**
	 * Commits the transaction.
	 */
	public static function commit(): void {
		global $wpdb;
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control, no data.
	}

	/**
	 * Rolls the transaction back; the cached queue is dropped, since the stored one stays as it was.
	 */
	public static function rollback(): void {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control, no data.
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * The error of a failed step.
	 */
	private static function failed(): WP_Error {
		return new WP_Error( 'fair_redirect_history', __( 'The statistics of the imported links could not be saved. Start the import again; it goes on where it stopped and counts nothing twice.', 'fair-redirect' ), array( 'status' => 500 ) );
	}
}
