<?php
/**
 * Hit statistics (#11): per redirect and UTC day, with mobile and bot hits counted separately, and the
 * referring host. No IP address, no cookie, nothing that identifies a visitor.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect;

defined( 'ABSPATH' ) || exit;

/**
 * Counting, reading and cleanup of statistics.
 */
class Stats {

	/**
	 * Referring pages kept per redirect (#155); more count as "other", so made-up referrers cannot grow the
	 * table.
	 */
	const MAX_PAGES = 200;

	/** User agents of crawlers, monitors and scripts. */
	const BOTS = '#bot|crawl|spider|slurp|scan|curl|wget|python|go-http|java/|libwww|httpclient|headless|phantom|lighthouse|pingdom|uptime|monitor|facebookexternalhit|preview|feed|okhttp|axios|node-fetch#i';

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_action( 'wpfair_redirect_hit', array( self::class, 'record' ), 10, 2 );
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
		if ( ! wpfair_redirect_get_settings()['stats'] ) {
			// Without statistics only a hit limit needs the counter (#61).
			if ( ! empty( $redirect['max_hits'] ) ) {
				Redirect_Store::count_hit( (int) $redirect['id'] );
			}
			return;
		}
		$id     = (int) $redirect['id'];
		$tables = wpfair_redirect_tables();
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
		$page = self::referring_page( (string) $context['referrer'] );
		if ( $page ) {
			$day  = gmdate( 'Y-m-d' );
			$hash = md5( $page['host'] . $page['path'] );
			// A page counted today costs one UPDATE. A new one is kept up to MAX_PAGES pages per redirect; beyond
			// that it counts as "other".
			$known = (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = hits + 1 WHERE redirect_id = %d AND day = %s AND page_hash = %s', $tables['pages'], $id, $day, $hash ) );
			if ( ! $known ) {
				// The limit is checked in the insert itself, one statement: a page already counted on another
				// day, or one more page while the redirect has fewer than MAX_PAGES. Parallel first hits of new
				// pages can add a few more, like the row limit of the 404 log; the table stays bounded.
				$added = (int) $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (redirect_id, day, host, path, page_hash, hits) SELECT %d, %s, %s, %s, %s, 1 FROM DUAL WHERE EXISTS (SELECT 1 FROM %i WHERE redirect_id = %d AND page_hash = %s) OR (SELECT COUNT(DISTINCT page_hash) FROM %i WHERE redirect_id = %d) < %d ON DUPLICATE KEY UPDATE hits = hits + 1', $tables['pages'], $id, $day, $page['host'], $page['path'], $hash, $tables['pages'], $id, $hash, $tables['pages'], $id, self::MAX_PAGES ) );
				if ( ! $added ) {
					$wpdb->query( $wpdb->prepare( "INSERT INTO %i (redirect_id, day, host, path, page_hash, hits) VALUES (%d, %s, 'other', '', %s, 1) ON DUPLICATE KEY UPDATE hits = hits + 1", $tables['pages'], $id, $day, md5( 'other' ) ) );
				}
			}
		}
		// phpcs:enable
	}

	/**
	 * The page a visitor came from (#155): host and path, without the query string, the fragment and a user
	 * in the URL, at most 500 characters. Pages of this site count too: a short link placed on many pages of
	 * the site shows which one brings the clicks; only the admin and the login do not. A path segment that
	 * looks like a token is replaced (see token()). Null for no referrer or something that is not a web
	 * address.
	 *
	 * @param string $referrer Referer header.
	 * @return array{host: string, path: string}|null
	 */
	public static function referring_page( string $referrer ): ?array {
		$parts = wp_parse_url( $referrer );
		$host  = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( '' === $host || ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) ) {
			return null;
		}
		$path = (string) ( $parts['path'] ?? '' );
		// The admin and the login of this site (wherever WordPress lives) are not pages a visitor came from.
		if ( Path::is_local( $referrer ) ) {
			$admin = untrailingslashit( (string) wp_parse_url( admin_url(), PHP_URL_PATH ) );
			$login = (string) wp_parse_url( wp_login_url(), PHP_URL_PATH );
			if ( str_starts_with( $path . '/', $admin . '/' ) || $path === $login ) {
				return null;
			}
		}
		$segments = array_map( static fn( string $segment ) => self::token( $segment ) ? '***' : $segment, explode( '/', $path ) );
		$path     = implode( '/', $segments );
		return array(
			'host' => substr( $host, 0, 191 ),
			'path' => substr( '' === $path ? '/' : $path, 0, 500 ),
		);
	}

	/**
	 * Whether a path segment looks like a secret (a reset or access token, a UUID) rather than a page name.
	 * Random strings switch between letters and digits, and between lower and upper case, again and again;
	 * page names hardly do (blackfriday2026, iphone15-pro-max, Casual-Apfelkuchen, 東京都). Decoded, a
	 * segment of 8 or more characters is one when it holds + / or = (base64), has a run of 12 or more
	 * digits, is a UUID or 16 or more hex characters, or when one of its parts between - _ . ~ switches between letter and digit 4 or more times or
	 * from lower to upper case 4 or more times. A word that starts with a capital is no switch.
	 *
	 * @param string $segment Path segment as sent, possibly percent-encoded.
	 */
	private static function token( string $segment ): bool {
		$decoded = rawurldecode( $segment );
		if ( strlen( $decoded ) < 8 ) {
			return false;
		}
		if ( preg_match( '#[+/=]#', $decoded ) || preg_match( '/\d{12,}/', $decoded ) ) {
			return true;
		}
		// A UUID, or 16 or more hex characters with letters and digits (a hash, an ID): secrets in many links,
		// such as cancellation links.
		if ( preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $decoded ) || ( preg_match( '/^[0-9a-f]{16,}$/i', $decoded ) && preg_match( '/\d/', $decoded ) && preg_match( '/[a-f]/i', $decoded ) ) ) {
			return true;
		}
		if ( ! preg_match( '/^[A-Za-z0-9._~-]+$/', $decoded ) ) {
			return false;
		}
		// Counted per part between separators: a word that starts with a capital is no switch, and short
		// codes in a slug (b2b-vs-b2c, 4x4) do not add up.
		foreach ( preg_split( '/[._~-]+/', $decoded ) as $part ) {
			$chars = str_split( (string) $part );
			$kinds = 0;
			$ups   = 0;
			for ( $i = 1, $n = count( $chars ); $i < $n; $i++ ) {
				if ( ctype_digit( $chars[ $i ] ) !== ctype_digit( $chars[ $i - 1 ] ) ) {
					++$kinds;
				}
				if ( ctype_upper( $chars[ $i ] ) && ctype_lower( $chars[ $i - 1 ] ) ) {
					++$ups;
				}
			}
			if ( $kinds >= 4 || $ups >= 4 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Totals for the Overview.
	 *
	 * @param int $days Days back from today.
	 * @return array{hits: int, mobile: int, bots: int, top: array<int,array<string,mixed>>}
	 */
	public static function summary( int $days = 30 ): array {
		global $wpdb;
		$tables = wpfair_redirect_tables();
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
		$tables = wpfair_redirect_tables();
		$since  = gmdate( 'Y-m-d', time() - ( $days - 1 ) * DAY_IN_SECONDS );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own tables, admin only.
		$rows      = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT day, hits, mobile, bots FROM %i WHERE redirect_id = %d AND day >= %s ORDER BY day ASC', $tables['stats'], $id, $since ), ARRAY_A );
		$referrers = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT host, SUM(hits) AS hits, MAX(day) AS last_seen FROM %i WHERE redirect_id = %d AND day >= %s GROUP BY host ORDER BY hits DESC LIMIT 10', $tables['pages'], $id, $since ), ARRAY_A );
		// Every hit of the window that came with a referring site; the rest came directly or without one.
		$referred = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(hits),0) FROM %i WHERE redirect_id = %d AND day >= %s', $tables['pages'], $id, $since ) );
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
	 * browser, country, referring site and page (#155).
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
		$tables = wpfair_redirect_tables();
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
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own tables, admin only; $where holds placeholders only.
		$days = (array) $wpdb->get_results( $wpdb->prepare( "SELECT s.day, SUM(s.hits) AS hits, SUM(s.mobile) AS mobile, SUM(s.bots) AS bots FROM %i s JOIN %i r ON r.id = s.redirect_id WHERE $where AND s.day BETWEEN %s AND %s GROUP BY s.day ORDER BY s.day ASC", array_merge( array( $tables['stats'], $tables['redirects'] ), $in_range ) ), ARRAY_A );
		// Every link with hits, without a limit: the page shows each one and counts them. Numbers only; the
		// page has the names from the list already.
		$links = (array) $wpdb->get_results( $wpdb->prepare( "SELECT s.redirect_id AS id, SUM(s.hits) AS hits, SUM(s.mobile) AS mobile, SUM(s.bots) AS bots FROM %i s JOIN %i r ON r.id = s.redirect_id WHERE $where AND s.day BETWEEN %s AND %s GROUP BY s.redirect_id ORDER BY hits DESC, s.redirect_id ASC", array_merge( array( $tables['stats'], $tables['redirects'] ), $in_range ) ), ARRAY_A );
		$parts = (array) $wpdb->get_results( $wpdb->prepare( "SELECT b.dimension, b.value, SUM(b.hits) AS hits FROM %i b JOIN %i r ON r.id = b.redirect_id WHERE $where AND b.day BETWEEN %s AND %s GROUP BY b.dimension, b.value ORDER BY hits DESC", array_merge( array( $tables['breakdown'], $tables['redirects'] ), $in_range ) ), ARRAY_A );
		// Referring pages of the range (#155): the 500 with most hits, and every site with its sum.
		$pages = (array) $wpdb->get_results( $wpdb->prepare( "SELECT p.host, p.path, SUM(p.hits) AS hits FROM %i p JOIN %i r ON r.id = p.redirect_id WHERE $where AND p.day BETWEEN %s AND %s GROUP BY p.page_hash, p.host, p.path ORDER BY hits DESC LIMIT 500", array_merge( array( $tables['pages'], $tables['redirects'] ), $in_range ) ), ARRAY_A );
		$sites = (array) $wpdb->get_results( $wpdb->prepare( "SELECT p.host, SUM(p.hits) AS hits FROM %i p JOIN %i r ON r.id = p.redirect_id WHERE $where AND p.day BETWEEN %s AND %s GROUP BY p.host ORDER BY hits DESC", array_merge( array( $tables['pages'], $tables['redirects'] ), $in_range ) ), ARRAY_A );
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
			'sites'     => array_map(
				static fn( $row ) => array(
					'host' => $row['host'],
					'hits' => (int) $row['hits'],
				),
				$sites
			),
			'pages'     => array_map(
				static fn( $row ) => array(
					'host' => $row['host'],
					'path' => $row['path'],
					'hits' => (int) $row['hits'],
				),
				$pages
			),
			// Hits of the range without a referring site: typed in, bookmarked, from an app or a site that
			// sends none.
			'direct'    => max( 0, $sum( 'hits' ) - array_sum( array_map( 'intval', array_column( $sites, 'hits' ) ) ) ),
		);
	}

	/**
	 * Hits per day of the last days for the given redirects, for the small chart in the lists (#141). One
	 * query over the daily rows of the redirects of one page of the list (#195); redirects without hits are
	 * left out.
	 *
	 * @param int[] $ids  Redirect IDs.
	 * @param int   $days Days back from today, today included.
	 * @return array<int,int[]> Redirect ID => hits per day, oldest first.
	 */
	public static function sparks( array $ids, int $days = 30 ): array {
		global $wpdb;
		$ids = array_map( 'intval', $ids );
		if ( ! $ids ) {
			return array();
		}
		$first = time() - ( $days - 1 ) * DAY_IN_SECONDS;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table, admin only; the IN list holds placeholders only.
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT redirect_id, day, hits FROM %i WHERE redirect_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND day >= %s AND hits > 0', array_merge( array( wpfair_redirect_tables()['stats'] ), $ids, array( gmdate( 'Y-m-d', $first ) ) ) ), ARRAY_A );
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
	 * The first day the retention keeps; older daily rows are removed by cleanup().
	 */
	public static function since(): string {
		return gmdate( 'Y-m-d', time() - (int) wpfair_redirect_get_settings()['stats_days'] * DAY_IN_SECONDS );
	}

	/**
	 * Whether a user agent reads as mobile, as wp_is_mobile() decides it for the current request; for user
	 * agents another plugin stored (#207).
	 *
	 * @param string $agent User agent.
	 */
	public static function is_mobile( string $agent ): bool {
		foreach ( array( 'Mobile', 'Android', 'Silk/', 'Kindle', 'BlackBerry', 'Opera Mini', 'Opera Mobi' ) as $needle ) {
			if ( str_contains( $agent, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Adds the click history another plugin kept to a redirect an import just created (#207), in the rows a
	 * live hit fills: hits, mobile and bots per day, device type, browser and country, and the referring pages
	 * with the same masking and limit. The source reads bounded, grouped counts: every day, every country,
	 * the busiest user agents and referrers; clicks beyond those are counted per day as an unknown device
	 * (bots by the other plugin's flag) and an "other" page. User agents and referrers are read and dropped.
	 * The other plugin's total goes onto the counter, a hit limit grows by the same, so it keeps what it had
	 * left, and the last hit is the later of both. Runs inside the import's transaction; false on a failed
	 * write.
	 *
	 * @param int                 $id      Redirect ID.
	 * @param array<string,mixed> $history days (day => hits, robots, referred), agents (day, agent, robot,
	 *                                     hits), countries (day, country, hits), referrers (day, referrer,
	 *                                     hits), total, last.
	 * @return int|false Hits added to the daily rows.
	 */
	public static function import( int $id, array $history ) {
		$tables    = wpfair_redirect_tables();
		$daily     = array();
		$breakdown = array();
		$covered   = array();
		$add       = static function ( string $day, string $dimension, string $value, int $hits ) use ( &$breakdown ): void {
			$key               = $day . '|' . $dimension . '|' . $value;
			$breakdown[ $key ] = ( $breakdown[ $key ] ?? 0 ) + $hits;
		};
		foreach ( $history['days'] as $day => $counts ) {
			$daily[ $day ]   = array( (int) $counts['hits'], 0, (int) $counts['robots'] );
			$covered[ $day ] = array( 0, 0, 0 );
		}
		foreach ( $history['agents'] as $row ) {
			$day = (string) $row['day'];
			if ( ! isset( $daily[ $day ] ) ) {
				continue;
			}
			$hits              = (int) $row['hits'];
			$agent             = (string) $row['agent'];
			$robot             = (bool) $row['robot'];
			$bot               = $robot || self::is_bot( $agent );
			$mobile            = self::is_mobile( $agent );
			$daily[ $day ][1] += $mobile ? $hits : 0;
			// Bots of the other plugin's flag are in the daily count already; a bot by its user agent comes on top.
			$daily[ $day ][2]   += $bot && ! $robot ? $hits : 0;
			$covered[ $day ][0] += $hits;
			$covered[ $day ][1] += $robot ? $hits : 0;
			$add( $day, 'device', $bot ? 'bot' : self::device( $agent, $mobile ), $hits );
			$add( $day, 'browser', $bot ? 'bot' : self::browser( $agent ), $hits );
		}
		// The tail beyond the busiest user agents: flagged bots as bots, the rest as unknown.
		foreach ( $history['days'] as $day => $counts ) {
			$rest  = max( 0, (int) $counts['hits'] - $covered[ $day ][0] );
			$robot = min( $rest, max( 0, (int) $counts['robots'] - $covered[ $day ][1] ) );
			if ( $robot ) {
				$add( (string) $day, 'device', 'bot', $robot );
				$add( (string) $day, 'browser', 'bot', $robot );
			}
			if ( $rest - $robot ) {
				$add( (string) $day, 'device', 'unknown', $rest - $robot );
				$add( (string) $day, 'browser', 'other', $rest - $robot );
			}
		}
		foreach ( $history['countries'] as $row ) {
			$country = strtoupper( (string) $row['country'] );
			$add( (string) $row['day'], 'country', preg_match( '/^[A-Z]{2}$/', $country ) && 'XX' !== $country ? $country : 'unknown', (int) $row['hits'] );
		}
		// Referring pages, busiest first, masked like a live hit; MAX_PAGES pages per redirect, the rest and the
		// tail beyond the referrers read count as "other".
		$pages = array();
		$kept  = array();
		$other = md5( 'other' );
		foreach ( $history['referrers'] as $row ) {
			$day  = (string) $row['day'];
			$page = self::referring_page( (string) $row['referrer'] );
			if ( ! $page || ! isset( $daily[ $day ] ) ) {
				continue;
			}
			$hash = md5( $page['host'] . $page['path'] );
			if ( ! isset( $kept[ $hash ] ) && count( $kept ) >= self::MAX_PAGES ) {
				$page = array(
					'host' => 'other',
					'path' => '',
				);
				$hash = $other;
			} else {
				$kept[ $hash ] = true;
			}
			$key                 = $day . '|' . $hash;
			$pages[ $key ]     ??= array( $id, $day, $page['host'], $page['path'], $hash, 0 );
			$pages[ $key ][5]   += (int) $row['hits'];
			$covered[ $day ][2] += (int) $row['hits'];
		}
		foreach ( $history['days'] as $day => $counts ) {
			$rest = (int) $counts['referred'] - $covered[ $day ][2];
			if ( $rest > 0 ) {
				$key               = $day . '|' . $other;
				$pages[ $key ]   ??= array( $id, (string) $day, 'other', '', $other, 0 );
				$pages[ $key ][5] += $rest;
			}
		}
		$rows = array();
		foreach ( $daily as $day => $counts ) {
			$rows[] = array( $id, $day, $counts[0], $counts[1], min( $counts[0], $counts[2] ) );
		}
		$written = self::insert_rows( $tables['stats'], 'redirect_id, day, hits, mobile, bots', '(%d, %s, %d, %d, %d)', $rows, 'hits = hits + VALUES(hits), mobile = mobile + VALUES(mobile), bots = bots + VALUES(bots)' );
		$rows    = array();
		foreach ( $breakdown as $key => $hits ) {
			$rows[] = array_merge( array( $id ), explode( '|', $key ), array( $hits ) );
		}
		$written = $written && self::insert_rows( $tables['breakdown'], 'redirect_id, day, dimension, value, hits', '(%d, %s, %s, %s, %d)', $rows, 'hits = hits + VALUES(hits)' );
		$written = $written && self::insert_rows( $tables['pages'], 'redirect_id, day, host, path, page_hash, hits', '(%d, %s, %s, %s, %s, %d)', array_values( $pages ), 'hits = hits + VALUES(hits)' );
		$total   = (int) $history['total'];
		$last    = (string) $history['last'];
		if ( $written && $total ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, once per imported redirect.
			$written = false !== $wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = hits + %d, last_hit = IF(%s = \'\', last_hit, GREATEST(COALESCE(last_hit, %s), %s)), max_hits = IF(max_hits > 0, max_hits + %d, 0) WHERE id = %d', $tables['redirects'], $total, $last, $last, $last, $total, $id ) );
		}
		return $written ? (int) array_sum( array_column( $daily, 0 ) ) : false;
	}

	/**
	 * Writes rows into one of the statistics tables, 500 per statement.
	 *
	 * @param string                      $table       Table.
	 * @param string                      $columns     Column list.
	 * @param string                      $placeholder Placeholders of one row.
	 * @param array<int,array<int,mixed>> $rows        Rows, values in column order.
	 * @param string                      $update      ON DUPLICATE KEY UPDATE clause.
	 * @return bool Whether every statement worked.
	 */
	private static function insert_rows( string $table, string $columns, string $placeholder, array $rows, string $update ): bool {
		global $wpdb;
		foreach ( array_chunk( $rows, 500 ) as $chunk ) {
			$values = implode( ', ', array_fill( 0, count( $chunk ), $placeholder ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own tables; columns and update clause are fixed strings of this class, $values holds placeholders only.
			if ( false === $wpdb->query( $wpdb->prepare( "INSERT INTO %i ($columns) VALUES $values ON DUPLICATE KEY UPDATE $update", array_merge( array( $table ), ...$chunk ) ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Removes daily rows and referring pages older than the retention.
	 *
	 * @return int Rows removed.
	 */
	public static function cleanup(): int {
		global $wpdb;
		$tables = wpfair_redirect_tables();
		$since  = self::since();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own tables, daily cron.
		$removed  = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day < %s', $tables['stats'], $since ) );
		$removed += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day < %s', $tables['pages'], $since ) );
		$removed += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day < %s', $tables['breakdown'], $since ) );
		// phpcs:enable
		return $removed;
	}

	/**
	 * Deletes every statistic and resets the counters (danger zone).
	 */
	public static function clear(): void {
		global $wpdb;
		$tables = wpfair_redirect_tables();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- own tables, on request.
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $tables['stats'] ) );
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $tables['pages'] ) );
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
