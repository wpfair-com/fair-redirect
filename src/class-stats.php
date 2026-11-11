<?php
/**
 * Hit statistics (#11): per redirect and UTC day, with mobile and bot hits counted separately, and the
 * referring host. No IP address, no cookie, nothing that identifies a visitor.
 *
 * @package Fair\Redirect
 */

namespace Fair\Redirect;

defined( 'ABSPATH' ) || exit;

/**
 * Counting, reading and cleanup of statistics.
 */
class Stats {

	/** Referring hosts kept per redirect; more count as "other". */
	const MAX_HOSTS = 100;

	/** User agents of crawlers, monitors and scripts. */
	const BOTS = '#bot|crawl|spider|slurp|scan|curl|wget|python|go-http|java/|libwww|httpclient|headless|phantom|lighthouse|pingdom|uptime|monitor|facebookexternalhit|preview|feed|okhttp|axios|node-fetch#i';

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_action( 'fair_redirect_hit', array( self::class, 'record' ), 10, 2 );
	}

	/**
	 * Device type of a hit: bot, tablet, mobile or desktop.
	 *
	 * @param string $agent  User agent.
	 * @param bool   $mobile wp_is_mobile() of the request.
	 */
	public static function device( string $agent, bool $mobile ): string {
		if ( self::is_bot( $agent ) ) {
			return 'bot';
		}
		if ( preg_match( '/iPad|Tablet|PlayBook|Silk|Kindle|Android(?!.*Mobile)/i', $agent ) ) {
			return 'tablet';
		}
		return $mobile ? 'mobile' : 'desktop';
	}

	/**
	 * Browser family of a user agent; the order matters, because most browsers also name the ones they
	 * are built on (Edge says Chrome and Safari, Chrome says Safari).
	 *
	 * @param string $agent User agent.
	 */
	public static function browser( string $agent ): string {
		$families = array(
			'bot'     => self::BOTS,
			'edge'    => '#Edg(e|A|iOS)?/#',
			'opera'   => '#OPR/|Opera#',
			'samsung' => '#SamsungBrowser/#',
			'firefox' => '#Firefox/|FxiOS/#',
			'chrome'  => '#Chrome/|CriOS/#',
			'safari'  => '#Safari/#',
		);
		foreach ( $families as $family => $pattern ) {
			if ( '' !== $agent && preg_match( $pattern, $agent ) ) {
				return $family;
			}
		}
		return '' === $agent ? 'bot' : 'other';
	}

	/**
	 * Whether a user agent belongs to a bot. An empty agent counts as a bot: browsers always send one.
	 *
	 * @param string $agent User agent.
	 */
	public static function is_bot( string $agent ): bool {
		return '' === trim( $agent ) || (bool) preg_match( self::BOTS, $agent );
	}

	/**
	 * Counts a redirected request: the redirect's counter, the daily row and the referring host.
	 *
	 * @param array<string,mixed> $redirect Redirect.
	 * @param array<string,mixed> $context  Request context (Conditions::context()).
	 */
	public static function record( array $redirect, array $context ): void {
		global $wpdb;
		if ( ! fair_redirect_get_settings()['stats'] ) {
			// Without statistics only a hit limit needs the counter (#61).
			if ( ! empty( $redirect['max_hits'] ) ) {
				Redirect_Store::count_hit( (int) $redirect['id'] );
			}
			return;
		}
		$id     = (int) $redirect['id'];
		$tables = fair_redirect_tables();
		$now    = current_time( 'mysql', true );
		Redirect_Store::count_hit( $id );
		if ( isset( $redirect['rotation_slot'] ) ) {
			Rotation::count( $id, (int) $redirect['rotation_slot'] );
		}
		// Device type, browser and country of the hit, as daily counts in one statement (#65). The user agent
		// is read and dropped; the country comes only from the source chosen in the settings.
		$agent = (string) $context['agent'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, one write per hit.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (redirect_id, day, dimension, value, hits) VALUES (%d, %s, %s, %s, 1), (%d, %s, %s, %s, 1), (%d, %s, %s, %s, 1) ON DUPLICATE KEY UPDATE hits = hits + 1',
				$tables['breakdown'],
				$id,
				gmdate( 'Y-m-d' ),
				'device',
				self::device( $agent, (bool) $context['mobile'] ),
				$id,
				gmdate( 'Y-m-d' ),
				'browser',
				self::browser( $agent ),
				$id,
				gmdate( 'Y-m-d' ),
				'country',
				'' !== (string) ( $context['country'] ?? '' ) ? (string) $context['country'] : 'unknown'
			)
		);
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own tables, one write each.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (redirect_id, day, hits, mobile, bots) VALUES (%d, %s, 1, %d, %d) ON DUPLICATE KEY UPDATE hits = hits + 1, mobile = mobile + VALUES(mobile), bots = bots + VALUES(bots)',
				$tables['stats'],
				$id,
				gmdate( 'Y-m-d' ),
				(int) $context['mobile'],
				(int) self::is_bot( (string) $context['agent'] )
			)
		);
		$host = strtolower( (string) wp_parse_url( (string) $context['referrer'], PHP_URL_HOST ) );
		if ( '' !== $host && ! Path::is_local( (string) $context['referrer'] ) ) {
			$host = substr( $host, 0, 191 );
			// A known host costs one UPDATE. New hosts are kept up to MAX_HOSTS per redirect; beyond that they
			// count as "other", so made-up referrers cannot grow the table.
			$known = (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = hits + 1, last_seen = %s WHERE redirect_id = %d AND host = %s', $tables['referrers'], $now, $id, $host ) );
			if ( ! $known ) {
				$hosts = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE redirect_id = %d', $tables['referrers'], $id ) );
				$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (redirect_id, host, hits, last_seen) VALUES (%d, %s, 1, %s) ON DUPLICATE KEY UPDATE hits = hits + 1, last_seen = VALUES(last_seen)', $tables['referrers'], $id, $hosts >= self::MAX_HOSTS ? 'other' : $host, $now ) );
			}
		}
		// phpcs:enable
	}

	/**
	 * Totals for the Overview.
	 *
	 * @param int $days Days back from today.
	 * @return array{hits: int, mobile: int, bots: int, top: array<int,array<string,mixed>>}
	 */
	public static function summary( int $days = 30 ): array {
		global $wpdb;
		$tables = fair_redirect_tables();
		$since  = gmdate( 'Y-m-d', time() - ( $days - 1 ) * DAY_IN_SECONDS );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own tables, admin only.
		$totals = (array) $wpdb->get_row( $wpdb->prepare( 'SELECT COALESCE(SUM(hits),0) AS hits, COALESCE(SUM(mobile),0) AS mobile, COALESCE(SUM(bots),0) AS bots FROM %i WHERE day >= %s', $tables['stats'], $since ), ARRAY_A );
		$top    = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT s.redirect_id AS id, r.source, SUM(s.hits) AS hits FROM %i s JOIN %i r ON r.id = s.redirect_id WHERE s.day >= %s GROUP BY s.redirect_id, r.source ORDER BY hits DESC LIMIT 5', $tables['stats'], $tables['redirects'], $since ), ARRAY_A );
		$daily  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT day, SUM(hits) AS hits, SUM(mobile) AS mobile, SUM(bots) AS bots FROM %i WHERE day >= %s GROUP BY day ORDER BY day ASC', $tables['stats'], $since ), ARRAY_A );
		$short  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(s.hits),0) FROM %i s JOIN %i r ON r.id = s.redirect_id WHERE s.day >= %s AND r.kind = 'short'", $tables['stats'], $tables['redirects'], $since ) );
		// phpcs:enable
		return array(
			'hits'   => (int) ( $totals['hits'] ?? 0 ),
			'mobile' => (int) ( $totals['mobile'] ?? 0 ),
			'bots'   => (int) ( $totals['bots'] ?? 0 ),
			'short'  => $short,
			'days'   => array_map(
				static fn( $row ) => array(
					'day'    => $row['day'],
					'hits'   => (int) $row['hits'],
					'mobile' => (int) $row['mobile'],
					'bots'   => (int) $row['bots'],
				),
				$daily
			),
			'top'    => array_map(
				static fn( $row ) => array(
					'id'     => (int) $row['id'],
					'source' => $row['source'],
					'hits'   => (int) $row['hits'],
				),
				$top
			),
		);
	}

	/**
	 * Daily hits and top referrers of one redirect.
	 *
	 * @param int $id   Redirect ID.
	 * @param int $days Days back from today.
	 * @return array{days: array<int,array<string,mixed>>, referrers: array<int,array<string,mixed>>, referred: int, breakdown: array<string,array<int,array{value: string, hits: int}>>}
	 */
	public static function for_redirect( int $id, int $days = 30 ): array {
		global $wpdb;
		$tables = fair_redirect_tables();
		$since  = gmdate( 'Y-m-d', time() - ( $days - 1 ) * DAY_IN_SECONDS );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own tables, admin only.
		$rows      = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT day, hits, mobile, bots FROM %i WHERE redirect_id = %d AND day >= %s ORDER BY day ASC', $tables['stats'], $id, $since ), ARRAY_A );
		$referrers = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT host, hits, last_seen FROM %i WHERE redirect_id = %d ORDER BY hits DESC LIMIT 10', $tables['referrers'], $id ), ARRAY_A );
		// Every hit that came with a referring site; the rest of the redirect's hits came directly or without one.
		$referred = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(hits),0) FROM %i WHERE redirect_id = %d', $tables['referrers'], $id ) );
		$parts    = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT dimension, value, SUM(hits) AS hits FROM %i WHERE redirect_id = %d AND day >= %s GROUP BY dimension, value ORDER BY hits DESC', $tables['breakdown'], $id, $since ), ARRAY_A );
		// phpcs:enable
		$breakdown = array(
			'device'  => array(),
			'browser' => array(),
			'country' => array(),
		);
		foreach ( $parts as $part ) {
			$breakdown[ $part['dimension'] ][] = array(
				'value' => $part['value'],
				'hits'  => (int) $part['hits'],
			);
		}
		return array(
			'days'      => array_map(
				static fn( $row ) => array(
					'day'    => $row['day'],
					'hits'   => (int) $row['hits'],
					'mobile' => (int) $row['mobile'],
					'bots'   => (int) $row['bots'],
				),
				$rows
			),
			'referrers' => array_map(
				static fn( $row ) => array(
					'host'      => $row['host'],
					'hits'      => (int) $row['hits'],
					'last_seen' => $row['last_seen'],
				),
				$referrers
			),
			'referred'  => $referred,
			'breakdown' => $breakdown,
		);
	}

	/**
	 * Statistics of the redirects or the short links in a range of days (#141): per day, per link, device type,
	 * browser and country. Referring hosts are kept as totals without a day, so they cover all time.
	 *
	 * @param string $kind  redirect or short.
	 * @param string $from  First day, Y-m-d (UTC).
	 * @param string $to    Last day, Y-m-d (UTC).
	 * @param int[]  $ids   Only these redirects; empty for all of the kind.
	 * @param string $group Only this group; '' for all.
	 * @return array<string,mixed>
	 */
	public static function range( string $kind, string $from, string $to, array $ids = array(), string $group = '' ): array {
		global $wpdb;
		$tables = fair_redirect_tables();
		$ids    = array_values( array_filter( array_map( 'intval', $ids ) ) );
		// The same filter of the redirects for every query; only placeholders, the values come in $args.
		$where = 'r.kind = %s';
		$args  = array( $kind );
		if ( $ids ) {
			$where .= ' AND r.id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
			$args   = array_merge( $args, $ids );
		}
		if ( '' !== $group ) {
			$where .= ' AND r.group_name = %s';
			$args[] = $group;
		}
		$in_range = array_merge( $args, array( $from, $to ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- own tables, admin only; $where holds placeholders only.
		$days = (array) $wpdb->get_results( $wpdb->prepare( "SELECT s.day, SUM(s.hits) AS hits, SUM(s.mobile) AS mobile, SUM(s.bots) AS bots FROM %i s JOIN %i r ON r.id = s.redirect_id WHERE $where AND s.day BETWEEN %s AND %s GROUP BY s.day ORDER BY s.day ASC", array_merge( array( $tables['stats'], $tables['redirects'] ), $in_range ) ), ARRAY_A );
		// Every link with hits, without a limit: the page shows each one and counts them. Numbers only; the
		// page has the names from the list already.
		$links     = (array) $wpdb->get_results( $wpdb->prepare( "SELECT s.redirect_id AS id, SUM(s.hits) AS hits, SUM(s.mobile) AS mobile, SUM(s.bots) AS bots FROM %i s JOIN %i r ON r.id = s.redirect_id WHERE $where AND s.day BETWEEN %s AND %s GROUP BY s.redirect_id ORDER BY hits DESC, s.redirect_id ASC", array_merge( array( $tables['stats'], $tables['redirects'] ), $in_range ) ), ARRAY_A );
		$parts     = (array) $wpdb->get_results( $wpdb->prepare( "SELECT b.dimension, b.value, SUM(b.hits) AS hits FROM %i b JOIN %i r ON r.id = b.redirect_id WHERE $where AND b.day BETWEEN %s AND %s GROUP BY b.dimension, b.value ORDER BY hits DESC", array_merge( array( $tables['breakdown'], $tables['redirects'] ), $in_range ) ), ARRAY_A );
		$referrers = (array) $wpdb->get_results( $wpdb->prepare( "SELECT f.host, SUM(f.hits) AS hits, MAX(f.last_seen) AS last_seen FROM %i f JOIN %i r ON r.id = f.redirect_id WHERE $where GROUP BY f.host ORDER BY hits DESC LIMIT 10", array_merge( array( $tables['referrers'], $tables['redirects'] ), $args ) ), ARRAY_A );
		$referred  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(f.hits),0) FROM %i f JOIN %i r ON r.id = f.redirect_id WHERE $where", array_merge( array( $tables['referrers'], $tables['redirects'] ), $args ) ) );
		$all_time  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(r.hits),0) FROM %i r WHERE $where", array_merge( array( $tables['redirects'] ), $args ) ) );
		// phpcs:enable
		$breakdown = array(
			'device'  => array(),
			'browser' => array(),
			'country' => array(),
		);
		foreach ( $parts as $part ) {
			$breakdown[ $part['dimension'] ][] = array(
				'value' => $part['value'],
				'hits'  => (int) $part['hits'],
			);
		}
		$sum = static fn( string $key ) => array_sum( array_map( 'intval', array_column( $days, $key ) ) );
		return array(
			'from'      => $from,
			'to'        => $to,
			'totals'    => array(
				'hits'   => $sum( 'hits' ),
				'mobile' => $sum( 'mobile' ),
				'bots'   => $sum( 'bots' ),
				'links'  => count( $links ),
			),
			'days'      => array_map(
				static fn( $row ) => array(
					'day'    => $row['day'],
					'hits'   => (int) $row['hits'],
					'mobile' => (int) $row['mobile'],
					'bots'   => (int) $row['bots'],
				),
				$days
			),
			'links'     => array_map(
				static fn( $row ) => array(
					'id'     => (int) $row['id'],
					'hits'   => (int) $row['hits'],
					'mobile' => (int) $row['mobile'],
					'bots'   => (int) $row['bots'],
				),
				$links
			),
			'breakdown' => $breakdown,
			'referrers' => array_map(
				static fn( $row ) => array(
					'host'      => $row['host'],
					'hits'      => (int) $row['hits'],
					'last_seen' => $row['last_seen'],
				),
				$referrers
			),
			// Hits since the start that came with a referring site, and those without one (all time).
			'referred'  => $referred,
			'direct'    => max( 0, $all_time - $referred ),
		);
	}

	/**
	 * Hits per day of the last days for every redirect with hits in them, for the small chart in the lists
	 * (#141). One query over the daily rows; redirects without hits are left out.
	 *
	 * @param int $days Days back from today, today included.
	 * @return array<int,int[]> Redirect ID => hits per day, oldest first.
	 */
	public static function sparks( int $days = 30 ): array {
		global $wpdb;
		$first = time() - ( $days - 1 ) * DAY_IN_SECONDS;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, admin only.
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT redirect_id, day, hits FROM %i WHERE day >= %s AND hits > 0', fair_redirect_tables()['stats'], gmdate( 'Y-m-d', $first ) ), ARRAY_A );
		$index  = array();
		$sparks = array();
		for ( $i = 0; $i < $days; $i++ ) {
			$index[ gmdate( 'Y-m-d', $first + $i * DAY_IN_SECONDS ) ] = $i;
		}
		foreach ( $rows as $row ) {
			$id = (int) $row['redirect_id'];
			if ( ! isset( $index[ $row['day'] ] ) ) {
				continue;
			}
			$sparks[ $id ]                        ??= array_fill( 0, $days, 0 );
			$sparks[ $id ][ $index[ $row['day'] ] ] = (int) $row['hits'];
		}
		return $sparks;
	}

	/**
	 * Removes daily rows and referrers older than the retention.
	 *
	 * @return int Rows removed.
	 */
	public static function cleanup(): int {
		global $wpdb;
		$tables = fair_redirect_tables();
		$days   = (int) fair_redirect_get_settings()['stats_days'];
		$since  = gmdate( 'Y-m-d', time() - $days * DAY_IN_SECONDS );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own tables, daily cron.
		$removed  = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day < %s', $tables['stats'], $since ) );
		$removed += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE last_seen < %s', $tables['referrers'], $since . ' 00:00:00' ) );
		$removed += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day < %s', $tables['breakdown'], $since ) );
		// phpcs:enable
		return $removed;
	}

	/**
	 * Deletes every statistic and resets the counters (danger zone).
	 */
	public static function clear(): void {
		global $wpdb;
		$tables = fair_redirect_tables();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- own tables, on request.
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $tables['stats'] ) );
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $tables['referrers'] ) );
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $tables['breakdown'] ) );
		// Hits per target of rotating short links; the counter of "in turn" only orders the next hits.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE slot < %d', $tables['rotation'], Rotation::TURN ) );
		// Hit limits (#61) read the counter: a used-up limit becomes an end date now, a running one keeps what
		// is left of it, so clearing the statistics never reopens an ended offer.
		$now = current_time( 'mysql', true );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET ends_at = IF(ends_at IS NULL OR ends_at > %s, %s, ends_at), max_hits = 0 WHERE max_hits > 0 AND hits >= max_hits', $tables['redirects'], $now, $now ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET max_hits = max_hits - hits WHERE max_hits > 0 AND hits < max_hits', $tables['redirects'] ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = 0, last_hit = NULL', $tables['redirects'] ) );
		// phpcs:enable
	}
}
