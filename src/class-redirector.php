<?php
/**
 * Front end (#5): finds the redirect for the request and sends it, or hands a 404 to the error log.
 * Runs on `template_redirect` at priority 1, after WordPress resolved the request, so redirects with the
 * condition "only when the page does not exist" are decided in the same pass, and before
 * redirect_canonical() at priority 10.
 *
 * @package Fair\Redirect
 */

namespace Fair\Redirect;

defined( 'ABSPATH' ) || exit;

/**
 * Front-end hooks.
 */
class Redirector {

	/**
	 * Registers the hook.
	 */
	public static function init(): void {
		add_action( 'template_redirect', array( self::class, 'handle' ), 1 );
	}

	/**
	 * Paths that never redirect, whatever is stored.
	 *
	 * @return string[]
	 */
	public static function protected_paths(): array {
		/**
		 * Paths that are never redirected; a path matches itself and everything below it.
		 *
		 * @param string[] $paths Paths relative to the home URL.
		 */
		return (array) apply_filters( 'fair_redirect_protected_paths', array( '/wp-admin', '/wp-login.php', '/wp-json', '/xmlrpc.php', '/wp-cron.php', '/wp-content', '/wp-includes' ) );
	}

	/**
	 * Whether a path is protected: the one check for "Fair Redirect never redirects this path", shared by
	 * the front end, saving, the URL tester, the Check, the lists and the short link prefix.
	 *
	 * @param string $path Clean path relative to the home URL.
	 */
	public static function is_protected( string $path ): bool {
		return '' !== self::protected_root( $path );
	}

	/**
	 * The protected path a path falls under, '' when none. With `$below`, only a path strictly below it
	 * counts: the literal start of a pattern (`/wp-content` of `/wp-content*`) may go on with other
	 * characters (`/wp-content-old`), so only a start that already reached the slash is protected.
	 * The uploads folder is free below a protected path that holds it (#180): a missing file there that
	 * reaches WordPress may be redirected and logged; a filter entry at or below the uploads folder, or
	 * `/`, still protects it.
	 *
	 * @param string $path  Clean path, or the literal start of a pattern.
	 * @param bool   $below Only a path below a protected one counts.
	 */
	public static function protected_root( string $path, bool $below = false ): string {
		$lower = strtolower( $path );
		foreach ( self::protected_paths() as $protected ) {
			$protected = rtrim( (string) $protected, '/' );
			$key       = strtolower( $protected );
			if ( ( ! $below && $lower === $key ) || str_starts_with( $lower, $key . '/' ) ) {
				if ( '' !== $key && self::in_uploads( $lower, $key, $below ) ) {
					continue;
				}
				// A filter that protects `/` protects every path; '' would read as "not protected".
				return '' === $protected ? '/' : $protected;
			}
		}
		return '';
	}

	/**
	 * Path of the uploads folder relative to the home URL, without trailing slash: `/wp-content/uploads`
	 * by default; multisite and the `UPLOADS` constant move it.
	 */
	public static function uploads_path(): string {
		// Without creating the folder: this runs on front-end requests.
		return rtrim( Path::split( (string) wp_upload_dir( null, false )['baseurl'] )['path'], '/' );
	}

	/**
	 * Whether a path names an existing file in the uploads folder. The web server sends such a file
	 * itself, so the request never reaches WordPress and no redirect applies (#180); the URL tester and
	 * the link scan stop there. Only the resolved real path counts, and only inside the uploads folder.
	 *
	 * @param string $path Clean (decoded) path relative to the home URL.
	 */
	public static function is_upload_file( string $path ): bool {
		$uploads = self::uploads_path();
		if ( str_contains( $path, "\0" ) || ! str_starts_with( $path, $uploads . '/' ) ) {
			return false;
		}
		$dir  = realpath( (string) wp_upload_dir( null, false )['basedir'] );
		$file = $dir ? realpath( $dir . substr( $path, strlen( $uploads ) ) ) : false;
		return $file && str_starts_with( $file, $dir . DIRECTORY_SEPARATOR ) && is_file( $file );
	}

	/**
	 * Whether a path lies in the uploads folder and that folder lies below the protected path `$key`.
	 *
	 * @param string $lower Path in lower case.
	 * @param string $key   Protected path in lower case.
	 * @param bool   $below Only a path below the uploads folder counts (pattern start, see protected_root()).
	 */
	private static function in_uploads( string $lower, string $key, bool $below ): bool {
		$uploads = strtolower( self::uploads_path() );
		return str_starts_with( $uploads, $key . '/' ) && ( ( ! $below && $lower === $uploads ) || str_starts_with( $lower, $uploads . '/' ) );
	}

	/**
	 * The request URI of the current request.
	 */
	public static function request_uri(): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared as a path, escaped by wp_redirect() where it leaves the site.
		return isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
	}

	/**
	 * A request that ends in a 404: no redirect of Fair Redirect, WordPress or another plugin applied.
	 *
	 * @param string              $uri     Request URI.
	 * @param array<string,mixed> $context Request context.
	 */
	public static function not_found( string $uri, array $context ): void {
		if ( ! is_404() ) {
			return;
		}
		/**
		 * A front-end request ended in a 404 and no redirect applied.
		 *
		 * @param string              $uri     Request URI.
		 * @param array<string,mixed> $context Request context.
		 */
		do_action( 'fair_redirect_404', $uri, $context );
	}

	/**
	 * Matches and sends.
	 */
	public static function handle(): void {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared with two constants.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) || is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || is_preview() ) {
			return;
		}
		$uri  = Path::from_request( self::request_uri() );
		$path = Path::split( $uri )['path'];
		if ( self::is_protected( $path ) ) {
			return;
		}

		// Built on first use: most page views have no redirect, or none with conditions (#195).
		$built   = null;
		$context = static function () use ( &$built ): array {
			return $built ??= Conditions::context();
		};
		$varies  = null;
		$match   = Matcher::find( $uri, $context, array(), $varies );
		// A redirect that depends on the visitor or the time must not stick in a browser or a CDN, and neither
		// may the page it leaves alone this time: the next visitor or the next hour may get the other answer.
		if ( null !== $varies ) {
			self::no_cache( $varies );
		}
		// The site's own link check (#89) is not a visit: it moves no rotation, counts no hit, logs no 404.
		if ( Link_Scan::is_check() ) {
			/** This filter is documented below. */
			$match = $match ? apply_filters( 'fair_redirect_matched', $match, $uri ) : null;
			if ( $match ) {
				self::send( $match );
			}
			return;
		}
		// A rotating short link chooses its target per hit (#64), before the filter sees the match; after its
		// end the fallback applies instead.
		if ( $match && ! empty( $match['redirect']['rotation'] ) && '' !== $match['url'] && ! Redirect_Store::ended( $match['redirect'], current_time( 'mysql', true ) ) ) {
			$picked = Rotation::pick( $match['redirect'] );
			$url    = 'pass' === $match['redirect']['query_mode'] ? Matcher::pass_query( $picked['url'], (string) Path::split( $uri )['query'], '' ) : $picked['url'];
			// Never to the URL the visitor is on; the short link's own target, already checked, stays then.
			$here = Path::split( $uri )['path'];
			if ( ! Path::is_local( $url ) || Path::split( $url )['path'] !== $here ) {
				$match['url']                       = $url;
				$match['redirect']['rotation_slot'] = $picked['slot'];
			} else {
				$match['redirect']['rotation_slot'] = 0;
			}
		}
		/**
		 * The redirect about to be sent. Return null to cancel it.
		 *
		 * @param array{redirect: array, code: int, url: string}|null $match   Redirect, status code and target URL.
		 * @param string                                              $uri     Request URI.
		 */
		$match = apply_filters( 'fair_redirect_matched', $match, $uri );

		if ( ! $match ) {
			if ( is_404() ) {
				// Last on template_redirect: WordPress redirects some 404s itself afterwards (old slugs, guessed
				// permalinks, /admin and /login), and so may other plugins. Those requests exit before this runs.
				add_action( 'template_redirect', static fn() => self::not_found( $uri, $context() ), PHP_INT_MAX );
			}
			return;
		}

		/**
		 * A redirect fires; statistics count it here.
		 *
		 * @param array<string,mixed> $redirect Redirect.
		 * @param array<string,mixed> $context  Request context.
		 */
		do_action( 'fair_redirect_hit', $match['redirect'], $context() );
		if ( self::cacheable_404( $match, $varies ) && ! headers_sent() ) {
			foreach ( array_keys( wp_get_nocache_headers() ) as $name ) {
				header_remove( $name );
			}
		}
		self::send( $match );
	}

	/**
	 * Whether a redirect drops the no-cache headers WordPress sent for the 404 before it (#183): a plain
	 * redirect from a URL that does not exist is as cacheable as one from a page. Logged-in visitors get
	 * no-cache on every page from WordPress and keep it.
	 *
	 * @param array{redirect: array<string,mixed>, code: int, url: string} $found  Match.
	 * @param string[]|null                                                $varies Request headers the answer depends on, null when none.
	 */
	public static function cacheable_404( array $found, ?array $varies ): bool {
		return null === $varies && '' !== $found['url'] && is_404() && ! is_user_logged_in();
	}

	/**
	 * Marks the answer as not cacheable and names the request headers it depends on (#103). PHPUnit has
	 * sent its output before, so the tests check the decision (Matcher::varies()) and the live check the
	 * headers.
	 *
	 * @param string[] $headers Request headers for Vary.
	 */
	private static function no_cache( array $headers ): void {
		if ( headers_sent() ) {
			return;
		}
		nocache_headers();
		if ( $headers ) {
			// Adds to a Vary the server or another plugin set.
			header( 'Vary: ' . implode( ', ', $headers ), false );
		}
	}

	/**
	 * Sends a redirect, or a 410/451 with the theme's 404 template.
	 *
	 * @param array{redirect: array<string,mixed>, code: int, url: string} $found Match.
	 */
	public static function send( array $found ): void {
		if ( ! headers_sent() ) {
			header( 'X-Redirect-By: Fair Redirect' );
			if ( $found['redirect']['nofollow'] ) {
				header( 'X-Robots-Tag: noindex, nofollow' );
			}
		}
		if ( '' === $found['url'] ) {
			global $wp_query;
			$wp_query->set_404();
			status_header( $found['code'] );
			nocache_headers();
			// The answer is final: WordPress must not turn it into a redirect to a renamed post or the
			// canonical URL, and no later plugin may redirect this request.
			remove_action( 'template_redirect', 'wp_old_slug_redirect' );
			remove_action( 'template_redirect', 'redirect_canonical' );
			remove_action( 'template_redirect', 'wp_redirect_admin_locations', 1000 );
			add_filter( 'wp_redirect', '__return_false', PHP_INT_MAX );
			return;
		}
		// External targets are allowed on purpose: an administrator entered them (wp_safe_redirect would drop them).
		if ( wp_redirect( $found['url'], $found['code'], 'Fair Redirect' ) ) { // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- see above.
			self::finish();
		}
	}

	/**
	 * Ends the request after a redirect; tests replace it through the filter.
	 */
	private static function finish(): void {
		/**
		 * Whether to exit after sending a redirect. Tests return false.
		 *
		 * @param bool $exit Exit.
		 */
		if ( apply_filters( 'fair_redirect_exit', true ) ) {
			exit;
		}
	}
}
