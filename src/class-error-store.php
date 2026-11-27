<?php
/**
 * All SQL of the 404 log (#12): one row per URL with a hit counter, so a scan cannot fill the database.
 *
 * @package Fair\Redirect
 */

namespace Fair\Redirect;

defined( 'ABSPATH' ) || exit;

/**
 * 404 log rows.
 */
class Error_Store {

	const STATUSES = array( 'open', 'ignored', 'fixed' );

	/**
	 * Transient set for a minute when the log is full (#195): new URLs are then turned away without counting
	 * the rows. Rows go only through delete(), clear() and cleanup(), which remove it.
	 */
	const FULL = 'fair_redirect_404_full';

	/**
	 * Name of the table.
	 */
	public static function table(): string {
		return fair_redirect_tables()['errors'];
	}

	/**
	 * Counts a 404 for a URL: a new row or one more hit on the existing one. A URL marked fixed that fails
	 * again is open again.
	 *
	 * @param string $url      Path with query.
	 * @param string $referrer Referrer to keep, '' for none.
	 * @param string $agent    User agent to keep, '' for none.
	 */
	public static function record( string $url, string $referrer = '', string $agent = '' ): void {
		global $wpdb;
		$url   = substr( $url, 0, 500 );
		$now   = current_time( 'mysql', true );
		$table = self::table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, one or two writes per 404.
		// A URL already in the log counts up; a fixed one that fails again is open again.
		$count_up = static fn() => (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET hits = hits + 1, last_seen = %s, referrer = IF(%s = '', referrer, %s), agent = IF(%s = '', agent, %s),
				status = IF(status = 'fixed', 'open', status) WHERE url_hash = %s",
				$table,
				$now,
				$referrer,
				substr( $referrer, 0, 500 ),
				$agent,
				substr( $agent, 0, 255 ),
				md5( $url )
			)
		);
		if ( $count_up() || get_transient( self::FULL ) ) {
			return;
		}
		// A new URL only while the log is below its limit (with 10 % room until the daily cleanup), checked
		// in the same statement, so a scan of new URLs cannot grow the table.
		$added = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO %i (url, url_hash, hits, first_seen, last_seen, referrer, agent, status)
				SELECT %s, %s, 1, %s, %s, %s, %s, 'open' FROM DUAL WHERE (SELECT COUNT(*) FROM %i AS t) < %d",
				$table,
				$url,
				md5( $url ),
				$now,
				$now,
				substr( $referrer, 0, 500 ),
				substr( $agent, 0, 255 ),
				$table,
				(int) ( fair_redirect_get_settings()['log_max'] * 1.1 )
			)
		);
		// A refused statement (a URL that is no valid text for the table) says nothing about the limit.
		if ( false === $added ) {
			return;
		}
		// IGNORE skipped the row because a parallel request added the same URL a moment ago: count this request
		// there. With a full log nothing matches, and nothing is written.
		if ( ! $added && ! $count_up() ) {
			set_transient( self::FULL, 1, MINUTE_IN_SECONDS );
		}
		// phpcs:enable
	}

	/**
	 * Adds an imported entry, or its hits to the existing row for the URL. The imported hits are kept
	 * apart, so the same import a second time (or a retry) does not count them again.
	 *
	 * @param array{url: string, hits?: int, first_seen?: string, last_seen?: string, referrer?: string} $entry Entry.
	 */
	public static function merge( array $entry ): void {
		global $wpdb;
		$url   = substr( (string) $entry['url'], 0, 2000 );
		$now   = current_time( 'mysql', true );
		$first = $entry['first_seen'] ?? $now;
		$last  = $entry['last_seen'] ?? $first;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, import.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (url, url_hash, hits, imported_hits, first_seen, last_seen, referrer, agent, status) VALUES (%s, %s, %d, %d, %s, %s, %s, '', 'open')
				ON DUPLICATE KEY UPDATE hits = hits - imported_hits + GREATEST(imported_hits, VALUES(imported_hits)), imported_hits = GREATEST(imported_hits, VALUES(imported_hits)),
				first_seen = LEAST(first_seen, VALUES(first_seen)), last_seen = GREATEST(last_seen, VALUES(last_seen))",
				self::table(),
				$url,
				md5( $url ),
				max( 1, (int) ( $entry['hits'] ?? 1 ) ),
				max( 1, (int) ( $entry['hits'] ?? 1 ) ),
				$first,
				$last,
				substr( (string) ( $entry['referrer'] ?? '' ), 0, 2000 )
			)
		);
	}

	/**
	 * Rows for a list.
	 *
	 * @param array<string,mixed> $args search, status, orderby (hits, last_seen, first_seen, url), order, page, per_page (0 = all).
	 * @return array<int,array<string,mixed>>
	 */
	public static function query( array $args = array() ): array {
		global $wpdb;
		list( $where, $values ) = self::where( $args );
		$orderby                = in_array( $args['orderby'] ?? '', array( 'hits', 'last_seen', 'first_seen', 'url' ), true ) ? $args['orderby'] : 'last_seen';
		$order                  = 'asc' === strtolower( (string) ( $args['order'] ?? 'desc' ) ) ? 'ASC' : 'DESC';
		$per_page               = (int) ( $args['per_page'] ?? 0 );
		$limit                  = $per_page > 0 ? $wpdb->prepare( ' LIMIT %d OFFSET %d', $per_page, max( 0, ( (int) ( $args['page'] ?? 1 ) - 1 ) * $per_page ) ) : '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- own table; $where holds placeholders only, $order is ASC or DESC, $limit is prepared.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE $where ORDER BY %i $order, id $order", array_merge( array( self::table() ), $values, array( $orderby ) ) ) . $limit, ARRAY_A );
		return array_map( array( self::class, 'from_db' ), (array) $rows );
	}

	/**
	 * Number of rows for a list.
	 *
	 * @param array<string,mixed> $args As query().
	 */
	public static function count( array $args = array() ): int {
		global $wpdb;
		list( $where, $values ) = self::where( $args );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table; $where holds placeholders only.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE $where", array_merge( array( self::table() ), $values ) ) );
	}

	/**
	 * WHERE clause with placeholders and its values.
	 *
	 * @param array<string,mixed> $args Filters.
	 * @return array{0: string, 1: array<int,mixed>}
	 */
	private static function where( array $args ): array {
		global $wpdb;
		$where  = array( '1=1' );
		$values = array();
		if ( ! empty( $args['status'] ) && in_array( $args['status'], self::STATUSES, true ) ) {
			$where[]  = 'status = %s';
			$values[] = $args['status'];
		}
		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$where[]  = '(url LIKE %s OR referrer LIKE %s)';
			$values[] = $like;
			$values[] = $like;
		}
		return array( implode( ' AND ', $where ), $values );
	}

	/**
	 * One row.
	 *
	 * @param int $id Row ID.
	 * @return array<string,mixed>|null
	 */
	public static function get( int $id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A );
		return $row ? self::from_db( $row ) : null;
	}

	/**
	 * Several rows by ID.
	 *
	 * @param int[] $ids Row IDs.
	 * @return array<int,array<string,mixed>>
	 */
	public static function get_many( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- own table; the IN list is one %d per ID.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( self::table() ), $ids ) ), ARRAY_A );
		return array_map( array( self::class, 'from_db' ), (array) $rows );
	}

	/**
	 * Sets the status of rows, and the redirect that fixed them.
	 *
	 * @param int[]  $ids         Row IDs.
	 * @param string $status      open, ignored or fixed.
	 * @param int    $redirect_id Redirect that fixed them.
	 * @return int Rows changed.
	 */
	public static function set_status( array $ids, string $status, int $redirect_id = 0 ): int {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( ! $ids || ! in_array( $status, self::STATUSES, true ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- own table; the IN list is one %d per ID.
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s, redirect_id = %d WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( self::table(), $status, $redirect_id ), $ids ) ) );
	}

	/**
	 * Deletes rows.
	 *
	 * @param int[] $ids Row IDs.
	 * @return int Rows deleted.
	 */
	public static function delete( array $ids ): int {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( ! $ids ) {
			return 0;
		}
		delete_transient( self::FULL );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- own table; the IN list is one %d per ID.
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( self::table() ), $ids ) ) );
	}

	/**
	 * Empties the log, or only the rows with one status.
	 *
	 * @param string $status '' for all.
	 * @return int Rows deleted.
	 */
	public static function clear( string $status = '' ): int {
		global $wpdb;
		delete_transient( self::FULL );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, on request.
		if ( in_array( $status, self::STATUSES, true ) ) {
			return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE status = %s', self::table(), $status ) );
		}
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::table() ) );
		// phpcs:enable
	}

	/**
	 * Removes rows older than the retention and the oldest rows above the row limit.
	 *
	 * @param int $days     Keep rows seen within this many days.
	 * @param int $max_rows Keep at most this many rows.
	 * @return int Rows removed.
	 */
	public static function cleanup( int $days, int $max_rows ): int {
		global $wpdb;
		$table = self::table();
		delete_transient( self::FULL );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, daily cron.
		$removed = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE last_seen < %s', $table, gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
		$cutoff  = $wpdb->get_row( $wpdb->prepare( 'SELECT id, last_seen FROM %i ORDER BY last_seen DESC, id DESC LIMIT 1 OFFSET %d', $table, $max_rows ), ARRAY_A );
		if ( $cutoff ) {
			$removed += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE last_seen < %s OR (last_seen = %s AND id <= %d)', $table, $cutoff['last_seen'], $cutoff['last_seen'], $cutoff['id'] ) );
		}
		// phpcs:enable
		return $removed;
	}

	/**
	 * Open rows, newest first; for marking rows fixed when a redirect is created.
	 *
	 * @param int $limit Rows at most.
	 * @return array<int,array<string,mixed>>
	 */
	public static function open( int $limit = 2000 ): array {
		return self::query(
			array(
				'status'   => 'open',
				'per_page' => $limit,
			)
		);
	}

	/**
	 * Counts per status.
	 *
	 * @return array{open: int, ignored: int, fixed: int}
	 */
	public static function counts(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, admin only.
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i GROUP BY status', self::table() ), ARRAY_A );
		$counts = array_fill_keys( self::STATUSES, 0 );
		foreach ( $rows as $row ) {
			$counts[ $row['status'] ] = (int) $row['n'];
		}
		return $counts;
	}

	/**
	 * Stored row → typed array.
	 *
	 * @param array<string,mixed> $row Database row.
	 * @return array<string,mixed>
	 */
	public static function from_db( array $row ): array {
		foreach ( array( 'id', 'hits', 'redirect_id' ) as $key ) {
			$row[ $key ] = (int) $row[ $key ];
		}
		unset( $row['url_hash'], $row['imported_hits'] );
		return $row;
	}
}
