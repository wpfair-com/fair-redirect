<?php
/**
 * Redirect trace: for a limited time, records every redirect the site sends, from any plugin, theme or
 * WordPress itself, with where it came from (the code that called wp_redirect()). For finding redirects
 * nobody can explain.
 *
 * Safe by design: off unless started, ends by itself, stored only in the database (no file, nothing in
 * debug.log), readable only through a REST route that checks the capability. No IP addresses, no
 * function arguments; secrets in query strings (keys, tokens, nonces, passwords) are masked.
 *
 * @package Fair\Redirect
 */

namespace Fair\Redirect;

defined( 'ABSPATH' ) || exit;

/**
 * Redirect trace.
 */
class Trace {

	/** State: until (Unix time), started, by (user ID). Autoloaded, so the check costs no query. */
	const OPTION = 'fair_redirect_trace';


	/** Entries at most. */
	const MAX = 200;

	/** Entries are removed after this many days. */
	const KEEP_DAYS = 7;

	/** Durations users can choose, in minutes. */
	const DURATIONS = array( 15, 30, 60 );

	/**
	 * Query arguments whose values are never stored: anything that names a credential, a session, a
	 * user or an address. Matched anywhere in the name, so new_password and auth_code count too.
	 */
	const SECRET = '/pass|pwd|token|secret|key|nonce|session|sid|auth|code|otp|jwt|ticket|verifier|sig|hash|mail|login|user|state/i';

	/** Longest URL kept per entry. */
	const URL_LENGTH = 500;

	/**
	 * Whether this request was recorded through wp_redirect(), so shutdown does not record it again.
	 *
	 * @var bool
	 */
	private static bool $recorded = false;

	/**
	 * ID of the Fair Redirect redirect that fires in this request.
	 *
	 * @var int
	 */
	private static int $redirect_id = 0;

	/**
	 * Registers the hooks; while the trace is off only the cleanup is registered.
	 */
	public static function init(): void {
		add_action( 'fair_redirect_daily', array( self::class, 'prune' ) );
		if ( ! self::active() ) {
			return;
		}
		add_filter( 'x_redirect_by', array( self::class, 'record' ), PHP_INT_MAX, 3 );
		add_action( 'fair_redirect_hit', array( self::class, 'remember_redirect' ) );
		register_shutdown_function( array( self::class, 'shutdown' ) );
	}

	/**
	 * The state, or null when the trace is off or has ended.
	 *
	 * @return array{until: int, started: int, by: int}|null
	 */
	public static function state(): ?array {
		$state = get_option( self::OPTION );
		if ( ! is_array( $state ) || (int) ( $state['until'] ?? 0 ) <= time() ) {
			return null;
		}
		return array(
			'until'   => (int) $state['until'],
			'started' => (int) ( $state['started'] ?? 0 ),
			'by'      => (int) ( $state['by'] ?? 0 ),
		);
	}

	/**
	 * Whether the trace is on.
	 */
	public static function active(): bool {
		return null !== self::state();
	}

	/**
	 * Starts the trace.
	 *
	 * @param int $minutes One of DURATIONS.
	 */
	public static function start( int $minutes ): void {
		$minutes = in_array( $minutes, self::DURATIONS, true ) ? $minutes : 30;
		update_option(
			self::OPTION,
			array(
				'until'   => time() + $minutes * MINUTE_IN_SECONDS,
				'started' => time(),
				'by'      => get_current_user_id(),
			),
			true
		);
	}

	/**
	 * Stops the trace; the entries stay until they are cleared or expire.
	 */
	public static function stop(): void {
		self::off();
	}

	/**
	 * Stores the state "off". The option stays and stays autoloaded: a missing option would cost a query on
	 * every request (#195).
	 */
	public static function off(): void {
		update_option( self::OPTION, array( 'until' => 0 ), true );
	}

	/**
	 * Name of the table; one row per entry, so parallel requests never overwrite each other.
	 */
	private static function table(): string {
		return fair_redirect_tables()['trace'];
	}

	/**
	 * The entries, newest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function entries(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, admin only.
		$rows = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT data FROM %i ORDER BY id DESC LIMIT %d', self::table(), self::MAX ) );
		return array_values( array_filter( array_map( static fn( $json ) => json_decode( (string) $json, true ), $rows ), 'is_array' ) );
	}

	/**
	 * Deletes every entry.
	 */
	public static function clear(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, on request.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::table() ) );
	}

	/**
	 * Removes entries older than KEEP_DAYS, and the state of an ended trace.
	 */
	public static function prune(): void {
		global $wpdb;
		if ( ! self::active() ) {
			self::off();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, daily cron.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created < %s', self::table(), gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ) );
	}

	/**
	 * Remembers the Fair Redirect redirect of this request.
	 *
	 * @param array<string,mixed> $redirect Redirect.
	 */
	public static function remember_redirect( array $redirect ): void {
		self::$redirect_id = (int) $redirect['id'];
	}

	/**
	 * Records a redirect sent through wp_redirect(). Hooked on x_redirect_by, which runs only when the
	 * redirect is really sent (after every wp_redirect filter), so the location and status are final.
	 *
	 * @param string|false $by       X-Redirect-By value.
	 * @param int          $status   Status code.
	 * @param string       $location Target.
	 * @return string|false Unchanged.
	 */
	public static function record( $by, $status, $location ) {
		self::$recorded = true;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- the trace is the feature; arguments are not collected.
		$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 40 );
		self::add(
			array(
				'code'   => (int) $status,
				'target' => self::mask( (string) $location ),
				'by'     => is_string( $by ) ? substr( sanitize_text_field( $by ), 0, 100 ) : '',
			) + self::origin( $frames )
		);
		return $by;
	}

	/**
	 * Records a redirect sent without wp_redirect(): a Location header with a 3xx status.
	 */
	public static function shutdown(): void {
		if ( self::$recorded || ! function_exists( 'headers_list' ) ) {
			return;
		}
		$code = (int) http_response_code();
		if ( $code < 300 || $code > 399 ) {
			return;
		}
		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'location:' ) ) {
				self::add(
					array(
						'code'   => $code,
						'target' => self::mask( trim( substr( $header, 9 ) ) ),
						'by'     => '',
						'origin' => array(
							'type' => 'header',
							'slug' => '',
						),
						'frames' => array(),
					)
				);
				return;
			}
		}
	}

	/**
	 * Adds an entry with what the request itself says.
	 *
	 * @param array<string,mixed> $entry Redirect part of the entry.
	 */
	private static function add( array $entry ): void {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- masked and sanitized below, never printed unescaped.
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		// phpcs:enable
		$entry = array_merge(
			array(
				'id'          => wp_generate_uuid4(),
				'time'        => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'method'      => $method,
				'url'         => self::mask( esc_url_raw( home_url( Path::from_request( $uri ) ) ) ),
				'context'     => self::context(),
				'logged_in'   => is_user_logged_in(),
				'redirect_id' => self::$redirect_id,
			),
			$entry
		);
		global $wpdb;
		$table = self::table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table; one insert per redirect while the trace runs.
		$wpdb->insert(
			$table,
			array(
				'created' => gmdate( 'Y-m-d H:i:s' ),
				'data'    => (string) wp_json_encode( $entry ),
			)
		);
		// Keep the newest MAX entries, so a flood of redirects cannot grow the table.
		$cutoff = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id DESC LIMIT 1 OFFSET %d', $table, self::MAX ) );
		if ( $cutoff ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id <= %d', $table, (int) $cutoff ) );
		}
		// phpcs:enable
	}

	/**
	 * What kind of request this is.
	 */
	private static function context(): string {
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return 'rest';
		}
		if ( wp_doing_ajax() ) {
			return 'ajax';
		}
		if ( wp_doing_cron() ) {
			return 'cron';
		}
		if ( isset( $GLOBALS['pagenow'] ) && 'wp-login.php' === $GLOBALS['pagenow'] ) {
			return 'login';
		}
		return is_admin() ? 'admin' : 'front';
	}

	/**
	 * Where the redirect came from: the code that called wp_redirect() or wp_safe_redirect(), and a short
	 * stack of file:line and function, without arguments.
	 *
	 * @param array<int,array<string,mixed>> $frames debug_backtrace() without arguments.
	 * @return array{origin: array<string,string|int>, frames: array<int,string>}
	 */
	public static function origin( array $frames ): array {
		$caller = null;
		$index  = 0;
		foreach ( $frames as $i => $frame ) {
			if ( in_array( $frame['function'] ?? '', array( 'wp_redirect', 'wp_safe_redirect' ), true ) && empty( $frame['class'] ) ) {
				$caller = $frame;
				$index  = $i;
			}
		}
		$function = '';
		if ( null !== $caller && isset( $frames[ $index + 1 ] ) ) {
			$next     = $frames[ $index + 1 ];
			$function = ( isset( $next['class'] ) ? $next['class'] . ( $next['type'] ?? '::' ) : '' ) . ( $next['function'] ?? '' );
		}
		$file   = (string) ( $caller['file'] ?? '' );
		$origin = self::owner( $file ) + array(
			'file'     => self::relative( $file ),
			'line'     => (int) ( $caller['line'] ?? 0 ),
			'function' => $function,
		);
		$stack  = array();
		foreach ( array_slice( $frames, $index, 15 ) as $frame ) {
			$name    = ( isset( $frame['class'] ) ? $frame['class'] . ( $frame['type'] ?? '::' ) : '' ) . ( $frame['function'] ?? '' ) . '()';
			$stack[] = substr( self::relative( (string) ( $frame['file'] ?? '' ) ) . ( isset( $frame['line'] ) ? ':' . $frame['line'] : '' ) . '  ' . $name, 0, 300 );
		}
		return array(
			'origin' => $origin,
			'frames' => $stack,
		);
	}

	/**
	 * Who a file belongs to: a plugin, a must-use plugin, a theme, WordPress, or Fair Redirect.
	 *
	 * @param string $file Absolute file path.
	 * @return array{type: string, slug: string}
	 */
	public static function owner( string $file ): array {
		$file = wp_normalize_path( $file );
		$root = wp_normalize_path( ABSPATH );
		// WordPress itself: wp-includes, wp-admin and the files in its root (wp-login.php).
		if ( '' !== $file && ( str_starts_with( $file, $root . WPINC . '/' ) || str_starts_with( $file, $root . 'wp-admin/' ) || wp_normalize_path( dirname( $file ) ) . '/' === $root ) ) {
			return array(
				'type' => 'core',
				'slug' => '',
			);
		}
		$dirs = array(
			'fair-redirect' => wp_normalize_path( dirname( FAIR_REDIRECT_FILE ) ) . '/',
			'mu-plugin'     => wp_normalize_path( WPMU_PLUGIN_DIR ) . '/',
			'plugin'        => wp_normalize_path( WP_PLUGIN_DIR ) . '/',
			'theme'         => wp_normalize_path( get_theme_root() ) . '/',
		);
		foreach ( $dirs as $type => $dir ) {
			if ( '' !== $file && str_starts_with( $file, $dir ) ) {
				$rest = substr( $file, strlen( $dir ) );
				$slug = in_array( $type, array( 'plugin', 'theme' ), true ) ? strtok( $rest, '/' ) : ( 'mu-plugin' === $type ? basename( $rest ) : '' );
				return array(
					'type' => $type,
					'slug' => (string) $slug,
				);
			}
		}
		return array(
			'type' => '' === $file ? 'header' : 'unknown',
			'slug' => '',
		);
	}

	/**
	 * Path below the WordPress folder, so entries carry no server paths.
	 *
	 * @param string $file Absolute path.
	 */
	private static function relative( string $file ): string {
		$file = wp_normalize_path( $file );
		$root = wp_normalize_path( ABSPATH );
		$wpc  = wp_normalize_path( dirname( WP_CONTENT_DIR ) ) . '/';
		if ( str_starts_with( $file, $wpc ) ) {
			return substr( $file, strlen( $wpc ) );
		}
		return str_starts_with( $file, $root ) ? substr( $file, strlen( $root ) ) : basename( $file );
	}

	/**
	 * A URL without what could be a credential, at most URL_LENGTH characters: the fragment (OAuth
	 * tokens live there) is dropped, a user and password in the URL are removed, values of arguments
	 * that name a secret and long random values are replaced, and URLs inside arguments (redirect_to)
	 * are cleaned the same way.
	 *
	 * @param string $url   URL.
	 * @param int    $depth Nesting level of URLs inside arguments.
	 */
	public static function mask( string $url, int $depth = 0 ): string {
		$url   = (string) preg_replace( '/#.*$/s', '', $url );
		$url   = (string) preg_replace( '#^((?:[a-z][a-z0-9+.-]*:)?//)[^/?@]*@#i', '$1', $url );
		$parts = explode( '?', $url, 2 );
		if ( 2 === count( $parts ) ) {
			$pairs = array();
			foreach ( explode( '&', $parts[1] ) as $pair ) {
				if ( ! str_contains( $pair, '=' ) ) {
					$pairs[] = $pair;
					continue;
				}
				list( $name, $value ) = explode( '=', $pair, 2 );
				// The whole name, brackets included: data[password] names a secret too.
				$key     = rawurldecode( $name );
				$decoded = rawurldecode( str_replace( '+', ' ', $value ) );
				$nested  = (bool) preg_match( '#[?\#@]|://#', $decoded );
				if ( preg_match( self::SECRET, $key ) || preg_match( '/^[A-Za-z0-9._~+\/=-]{24,}$/', $decoded ) || ( $nested && $depth >= 3 ) ) {
					// Too deep to clean means not stored.
					$pairs[] = $name . '=***';
				} elseif ( $nested ) {
					$pairs[] = $name . '=' . rawurlencode( self::mask( $decoded, $depth + 1 ) );
				} else {
					$pairs[] = $pair;
				}
			}
			$url = $parts[0] . '?' . implode( '&', $pairs );
		}
		return 0 === $depth && strlen( $url ) > self::URL_LENGTH ? substr( $url, 0, self::URL_LENGTH ) . '…' : $url;
	}

	/**
	 * Names of plugins and themes for the entries, for the admin page.
	 *
	 * @param array<int,array<string,mixed>> $entries Entries.
	 * @return array<int,array<string,mixed>>
	 */
	public static function with_names( array $entries ): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = array();
		foreach ( get_plugins() as $path => $data ) {
			$plugins[ strtok( $path, '/' ) ] = $data['Name'];
		}
		foreach ( get_mu_plugins() as $path => $data ) {
			$plugins[ $path ] = $data['Name'];
		}
		foreach ( $entries as &$entry ) {
			$origin = $entry['origin'] ?? array();
			$slug   = (string) ( $origin['slug'] ?? '' );
			switch ( $origin['type'] ?? '' ) {
				case 'plugin':
				case 'mu-plugin':
					$name = $plugins[ $slug ] ?? $slug;
					break;
				case 'theme':
					$theme = wp_get_theme( $slug );
					$name  = $theme->exists() ? $theme->get( 'Name' ) : $slug;
					break;
				case 'core':
					$name = 'WordPress';
					break;
				case 'fair-redirect':
					$name = 'Fair Redirect';
					break;
				default:
					$name = '';
			}
			$entry['origin']['name'] = $name;
		}
		return $entries;
	}
}
