<?php
/**
 * 404 logging (#12) and suggestions (#13): which 404s are logged, the daily cleanup, the privacy text,
 * marking entries fixed when a redirect covers them, and the likely target for a 404 URL.
 *
 * @package Fair\Redirect
 */

namespace Fair\Redirect;

defined( 'ABSPATH' ) || exit;

/**
 * 404 log hooks.
 */
class Error_Log {

	/** Paths that only scanners request; logging them would bury the real 404s. */
	const PROBES = '#(^|/)(\.env|\.git|\.svn|\.hg|\.ds_store|\.aws|\.vscode|\.htaccess|\.htpasswd|wp-config\.php|phpinfo\.php|phpmyadmin|pma|adminer|xmlrpc\.php|wlwmanifest\.xml|vendor/phpunit|cgi-bin|server-status|autodiscover|actuator|\.well-known/security\.txt)|\.(sql|bak|old|orig|swp|zip|tar|gz|rar|7z|log|ini|sh|asp|aspx|jsp|cgi)$#i';

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_action( 'fair_redirect_404', array( self::class, 'log' ), 10, 2 );
		add_action( 'fair_redirect_created', array( self::class, 'resolve' ), 10, 2 );
		add_action( 'fair_redirect_daily', array( self::class, 'cleanup' ) );
		add_action( 'admin_init', array( self::class, 'privacy' ) );
	}

	/**
	 * Logs a 404 unless it is filtered out.
	 *
	 * @param string              $uri     Request URI.
	 * @param array<string,mixed> $context Request context.
	 */
	public static function log( string $uri, array $context ): void {
		$settings = fair_redirect_get_settings();
		if ( ! $settings['log_404'] ) {
			return;
		}
		$parts = Path::split( $uri );
		$agent = (string) $context['agent'];
		if ( self::ignored( $parts['path'], $agent, $settings ) ) {
			return;
		}
		// Query strings can carry addresses and tokens (newsletter and login links): masked like in the
		// trace. The referrer keeps only scheme, host and path.
		$url      = Trace::mask( $parts['path'] . ( '' !== $parts['query'] ? '?' . $parts['query'] : '' ) );
		$referrer = $settings['log_referrer'] ? esc_url_raw( (string) strtok( (string) preg_replace( '/#.*$/s', '', (string) $context['referrer'] ), '?' ) ) : '';
		Error_Store::record( $url, $referrer, $settings['log_agent'] ? sanitize_text_field( $agent ) : '' );
	}

	/**
	 * Whether a 404 is not logged: bots (unless wanted), scanner probes and the paths from the settings.
	 *
	 * @param string              $path     Clean path.
	 * @param string              $agent    User agent.
	 * @param array<string,mixed> $settings Settings.
	 */
	public static function ignored( string $path, string $agent, array $settings ): bool {
		if ( ! $settings['log_bots'] && Stats::is_bot( $agent ) ) {
			return true;
		}
		if ( preg_match( self::PROBES, $path ) ) {
			return true;
		}
		foreach ( preg_split( '/\R/', (string) $settings['log_ignore'] ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			// A line is a path prefix; `*` stands for anything.
			$pattern = '#^' . str_replace( '\*', '.*', preg_quote( '/' . ltrim( $line, '/' ), '#' ) ) . '#i';
			if ( preg_match( $pattern, $path ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Marks the open entries a new redirect covers as fixed.
	 *
	 * @param int                 $id  Redirect ID.
	 * @param array<string,mixed> $row Redirect.
	 * @return int Entries marked.
	 */
	public static function resolve( int $id, array $row ): int {
		$fixed = array();
		foreach ( Error_Store::open() as $entry ) {
			if ( self::covers( $row, $entry['url'] ) ) {
				$fixed[] = $entry['id'];
			}
		}
		return Error_Store::set_status( $fixed, 'fixed', $id );
	}

	/**
	 * Marks every open entry that a redirect now covers as fixed; after an import, which writes without
	 * the per-redirect hook.
	 *
	 * @return int Entries marked.
	 */
	public static function resolve_open(): int {
		$fixed = 0;
		foreach ( Error_Store::open() as $entry ) {
			$match = Matcher::find( $entry['url'], Health::visitor( array( 'not_found' => true ) ) );
			if ( $match ) {
				$fixed += Error_Store::set_status( array( $entry['id'] ), 'fixed', (int) $match['redirect']['id'] );
			}
		}
		return $fixed;
	}

	/**
	 * Whether a redirect applies to a URL, ignoring schedule and conditions.
	 *
	 * @param array<string,mixed> $row Redirect.
	 * @param string              $url Path with query.
	 */
	public static function covers( array $row, string $url ): bool {
		$request = Path::split( $url );
		if ( 'exact' === $row['match_type'] ) {
			$source = Path::split( $row['source'] );
			return Path::key( $source['path'], $row['ignore_case'], $row['ignore_slash'] ) === Path::key( $request['path'], $row['ignore_case'], $row['ignore_slash'] )
				&& Matcher::query_matches( $row['query_mode'], $source['query'], $request['query'] );
		}
		return null !== Matcher::captures( $row, $request );
	}

	/**
	 * Daily cleanup of the log and the statistics.
	 */
	public static function cleanup(): void {
		$settings = fair_redirect_get_settings();
		Error_Store::cleanup( (int) $settings['log_days'], (int) $settings['log_max'] );
		delete_transient( 'fair_redirect_404_rows' );
		Stats::cleanup();
	}

	/**
	 * Text for the privacy policy guide.
	 */
	public static function privacy(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			__( 'Fair Redirect', 'fair-redirect' ),
			wp_kses_post(
				'<p>' . __( 'When a page of this site is not found, the plugin stores the requested address, the time and how often it was requested. Depending on the settings it also stores the page the visitor came from and the browser name. It does not store IP addresses and sets no cookies.', 'fair-redirect' ) . '</p>'
				. '<p>' . __( 'When a visitor is redirected, the plugin counts the redirect per day and stores the domain of the page the visitor came from. Nothing that identifies a visitor is stored.', 'fair-redirect' ) . '</p>'
			)
		);
	}

	/**
	 * The most likely published posts for a 404 URL, from one query: posts whose slug contains one of the
	 * words of the URL's last segment, ranked by similarity.
	 *
	 * @param string $url   Path with query.
	 * @param int    $limit Suggestions at most.
	 * @return array<int,array{id: int, title: string, url: string, type: string, score: int}>
	 */
	public static function suggest( string $url, int $limit = 5 ): array {
		global $wpdb;
		$path     = trim( Path::split( $url )['path'], '/' );
		$segments = array_values( array_filter( explode( '/', $path ) ) );
		$slug     = sanitize_title( (string) preg_replace( '/\.(html?|php|aspx?)$/i', '', (string) end( $segments ) ) );
		if ( '' === $slug ) {
			return array();
		}
		$words = array_filter( explode( '-', $slug ), static fn( $word ) => strlen( $word ) >= 3 && ! is_numeric( $word ) );
		usort( $words, static fn( $a, $b ) => strlen( $b ) - strlen( $a ) );
		$words = array_slice( array_unique( array_merge( array( $slug ), $words ) ), 0, 5 );
		$types = array_values( get_post_types( array( 'public' => true ) ) );
		unset( $types[ array_search( 'attachment', $types, true ) ] );
		$types = array_values( $types );

		$likes = implode( ' OR ', array_fill( 0, count( $words ), 'post_name LIKE %s' ) );
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$args  = array_merge( array( $wpdb->posts ), $types, array_map( static fn( $word ) => '%' . $wpdb->esc_like( $word ) . '%', $words ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one query for all candidates; WP_Query cannot search slugs by part. $in and $likes hold placeholders only.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_name, post_title, post_type FROM %i WHERE post_status = 'publish' AND post_type IN ($in) AND ($likes) LIMIT 100", $args ), ARRAY_A );

		$ranked = array();
		foreach ( $rows as $row ) {
			similar_text( $slug, $row['post_name'], $percent );
			$score = (int) round( $percent );
			if ( $row['post_name'] === $slug ) {
				$score = 100;
			}
			$ranked[] = array(
				'id'    => (int) $row['ID'],
				'title' => $row['post_title'],
				'url'   => (string) get_permalink( (int) $row['ID'] ),
				'type'  => $row['post_type'],
				'score' => $score,
			);
		}
		usort( $ranked, static fn( $a, $b ) => array( $b['score'], $a['id'] ) <=> array( $a['score'], $b['id'] ) );
		return array_slice( $ranked, 0, $limit );
	}
}
