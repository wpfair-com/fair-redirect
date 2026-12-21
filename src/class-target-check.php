<?php
/**
 * Target check (#60): asks the external targets of redirects and short links whether they still answer.
 * Only on request (Tools tab, WP-CLI) or, when the setting is on, once a week. One HEAD request per target
 * (GET when the server refuses HEAD), from the site's server, with no visitor data; wp_safe_remote_*()
 * refuses local and private addresses.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect;

defined( 'ABSPATH' ) || exit;

/**
 * Checks targets in small batches and stores the answer per redirect.
 */
class Target_Check {

	/** Weekly event while the setting is on. */
	const EVENT = 'wpfair_redirect_target_check';

	/** Targets per batch: a REST request or one step of the cron run. */
	const BATCH = 10;

	/** Seconds a request may take; a target takes at most two (HEAD, then GET). */
	const TIMEOUT = 5;

	/** Stored answer when the target did not answer at all (no connection, timeout). */
	const NO_ANSWER = 1;

	/** Stored answer when the target is not checked: local, private address, or a pattern target. */
	const SKIPPED = 2;

	/**
	 * Registers the weekly event while the setting is on, and its handler.
	 */
	public static function init(): void {
		add_action( self::EVENT, array( self::class, 'cron' ) );
		add_action( self::EVENT . '_more', array( self::class, 'cron' ) );
		add_action(
			'init',
			static function (): void {
				$on        = ! empty( wpfair_redirect_get_settings()['check_targets'] );
				$scheduled = wp_next_scheduled( self::EVENT );
				if ( $on && ! $scheduled ) {
					wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', self::EVENT );
				} elseif ( ! $on && ( $scheduled || wp_next_scheduled( self::EVENT . '_more' ) ) ) {
					wp_clear_scheduled_hook( self::EVENT );
					wp_clear_scheduled_hook( self::EVENT . '_more' );
				}
			}
		);
	}

	/**
	 * The weekly run: targets not checked for six days, in batches for at most 25 seconds; what is left
	 * runs again in five minutes.
	 */
	public static function cron(): void {
		// Turned off after the event was queued: send nothing.
		if ( empty( wpfair_redirect_get_settings()['check_targets'] ) ) {
			return;
		}
		$since    = gmdate( 'Y-m-d H:i:s', time() - 6 * DAY_IN_SECONDS );
		$deadline = microtime( true ) + 25;
		do {
			$result = self::run( $since, $deadline );
		} while ( $result['remaining'] > 0 && $result['checked'] > 0 && microtime( true ) < $deadline );
		if ( $result['remaining'] > 0 && ! wp_next_scheduled( self::EVENT . '_more' ) ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::EVENT . '_more' );
		}
	}

	/**
	 * Checks one batch of targets that were not checked since a time. No new target starts after the
	 * deadline, so a batch of slow targets returns early with what it did instead of hitting the request's
	 * time limit; one target takes at most two requests of TIMEOUT seconds.
	 *
	 * @param string     $since    UTC time; targets checked before it, or never, are due.
	 * @param float|null $deadline microtime( true ) after which no target starts; default 15 seconds from now.
	 * @return array{checked: int, remaining: int}
	 */
	public static function run( string $since, ?float $deadline = null ): array {
		global $wpdb;
		$table    = Redirect_Store::table();
		$deadline = $deadline ?? microtime( true ) + 15;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, one batch.
		$rows    = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, target, match_type FROM %i WHERE enabled = 1 AND target_type = 'url' AND (target LIKE %s OR target LIKE %s) AND (target_checked IS NULL OR target_checked < %s) ORDER BY target_checked IS NOT NULL, target_checked, id LIMIT %d", $table, 'http%', '//%', $since, self::BATCH ), ARRAY_A );
		$checked = 0;
		foreach ( $rows as $row ) {
			if ( $checked && microtime( true ) >= $deadline ) {
				break;
			}
			self::store( (int) $row['id'], (string) $row['target'], self::status( (string) $row['target'] ) );
			++$checked;
		}
		if ( $checked ) {
			delete_transient( Health::CACHE );
		}
		return array(
			'checked'   => $checked,
			'remaining' => self::due( $since ),
		);
	}

	/**
	 * Number of external targets not checked since a time.
	 *
	 * @param string $since UTC time.
	 */
	public static function due( string $since ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, a count.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE enabled = 1 AND target_type = 'url' AND (target LIKE %s OR target LIKE %s) AND (target_checked IS NULL OR target_checked < %s)", Redirect_Store::table(), 'http%', '//%', $since ) );
	}

	/**
	 * The answer of one target: its HTTP status, NO_ANSWER or SKIPPED.
	 *
	 * @param string $target   Stored target URL.
	 * @param bool   $get_only One GET instead of HEAD and, when refused, GET: the link scan asks each host
	 *                         at most once in 10 seconds (#143).
	 */
	public static function status( string $target, bool $get_only = false ): int {
		// A target with captures depends on the request; a local one is covered by the other checks.
		if ( preg_match( '/\$\d|\*/', $target ) || Path::is_local( $target ) || self::private_host( $target ) ) {
			return self::SKIPPED;
		}
		// A protocol-relative target (//shop.example/x) is asked over HTTPS.
		$url = str_starts_with( $target, '//' ) ? 'https:' . $target : $target;
		// No redirects are followed: a 3xx shows the target is alive, and every hop would get its own timeout.
		// The body limit also keeps the GET fallback from loading a large download.
		$args     = array(
			'timeout'             => self::TIMEOUT,
			'redirection'         => 0,
			'limit_response_size' => 1024,
			'user-agent'          => 'Mozilla/5.0 (compatible; wpfair Redirect target check; +' . home_url( '/' ) . ')',
		);
		$response = $get_only ? wp_safe_remote_get( $url, $args ) : wp_safe_remote_head( $url, $args );
		$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		// Some servers refuse HEAD or answer it wrongly; GET with a small body limit is the fallback.
		if ( ! $get_only && in_array( $code, array( 0, 403, 404, 405, 501 ), true ) ) {
			$response = wp_safe_remote_get( $url, $args );
			$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		}
		if ( ! $code && self::private_host( $url, true ) ) {
			// wp_safe_remote_*() refused a host that resolves to a private address: not ours to judge.
			return self::SKIPPED;
		}
		return $code ? $code : self::NO_ANSWER;
	}

	/**
	 * Whether a target's host is local or private: localhost, a private or reserved IP address, or with
	 * $resolve a name that resolves to one. A name that does not resolve is not private; it is dead.
	 *
	 * @param string $target  URL.
	 * @param bool   $resolve Look the name up in DNS.
	 */
	private static function private_host( string $target, bool $resolve = false ): bool {
		$host = strtolower( trim( (string) wp_parse_url( $target, PHP_URL_HOST ), '[]' ) );
		if ( '' === $host || 'localhost' === $host || str_ends_with( $host, '.localhost' ) ) {
			return true;
		}
		$literal = (bool) filter_var( $host, FILTER_VALIDATE_IP );
		$ip      = $literal ? $host : ( $resolve ? gethostbyname( $host ) : '' );
		// gethostbyname() returns the name itself when it does not resolve.
		if ( '' === $ip || ( ! $literal && $ip === $host ) ) {
			return false;
		}
		return ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * Whether a stored answer means the target is broken: no answer, gone, or a server error. 401, 403 and
	 * 429 are not counted: many shops answer automated requests that way and work for visitors.
	 *
	 * @param int $status Stored answer.
	 */
	public static function broken( int $status ): bool {
		return self::NO_ANSWER === $status || in_array( $status, array( 404, 410 ), true ) || $status >= 500;
	}

	/**
	 * Stores the answer of a target, but only while the redirect still has that target: an edit during the
	 * request has reset the answer, and the old one must not come back.
	 *
	 * @param int    $id     Redirect ID.
	 * @param string $target The target that was asked.
	 * @param int    $status Answer.
	 */
	private static function store( int $id, string $target, int $status ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, one row.
		$wpdb->update(
			Redirect_Store::table(),
			array(
				'target_status'  => $status,
				'target_checked' => current_time( 'mysql', true ),
			),
			array(
				'id'          => $id,
				'target'      => $target,
				'target_type' => 'url',
			),
			array( '%d', '%s' ),
			array( '%d', '%s', '%s' )
		);
	}
}
