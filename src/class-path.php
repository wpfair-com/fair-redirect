<?php
/**
 * Paths as the plugin compares them: relative to the home URL, decoded, one leading slash. Sources are
 * stored in this form and requests are brought into it, so `/Café/`, `/caf%C3%A9` and a full URL of the
 * site all find the same redirect.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect;

defined( 'ABSPATH' ) || exit;

/**
 * Path helpers without side effects.
 */
class Path {

	/**
	 * Path of the home URL without the trailing slash, '' for a site in the root.
	 */
	public static function home_path(): string {
		return untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
	}

	/**
	 * Splits a source, a request URI or a URL of this site into path and query.
	 *
	 * @param string $input Path, path with query, or absolute URL.
	 * @return array{path: string, query: string}
	 */
	public static function split( string $input ): array {
		$input = trim( $input );
		$parts = wp_parse_url( $input );
		if ( ! is_array( $parts ) ) {
			$parts = array( 'path' => $input );
		}
		$path = (string) ( $parts['path'] ?? '' );
		// A full URL of this site in a subfolder install: compare from the home path on. A path without
		// host is already relative to the home URL; stripping it again would break /blog/blog/old.
		if ( isset( $parts['host'] ) ) {
			$path = self::below_home( $path );
		}
		return array(
			'path'  => self::clean( $path ),
			'query' => (string) ( $parts['query'] ?? '' ),
		);
	}

	/**
	 * A path of this site relative to the home path.
	 *
	 * @param string $path Path from the server root.
	 */
	private static function below_home( string $path ): string {
		$home = self::home_path();
		if ( '' !== $home && ( $path === $home || str_starts_with( $path, $home . '/' ) ) ) {
			return substr( $path, strlen( $home ) );
		}
		return $path;
	}

	/**
	 * The request URI relative to the home URL, with its query: what the matcher compares.
	 *
	 * @param string $uri REQUEST_URI.
	 */
	public static function from_request( string $uri ): string {
		$query = '';
		if ( str_contains( $uri, '?' ) ) {
			list( $uri, $query ) = explode( '?', $uri, 2 );
		}
		$path = self::below_home( $uri );
		return ( '' === $path ? '/' : $path ) . ( '' !== $query ? '?' . $query : '' );
	}

	/**
	 * Path and query of a value the plugin stored (a source, a 404 URL): already decoded and relative to
	 * the home URL, so it is split but never decoded again. Decoding twice would turn a stored "%0A"
	 * into a line break and "/a%2520b" into a different path.
	 *
	 * @param string $stored Stored path with optional query.
	 * @return array{path: string, query: string}
	 */
	public static function stored( string $stored ): array {
		$parts = explode( '?', $stored, 2 );
		return array(
			'path'  => '' === $parts[0] ? '/' : $parts[0],
			'query' => $parts[1] ?? '',
		);
	}

	/**
	 * A stored path in request form, for code that matches it like a request (the URL tester, the
	 * health check): a literal % is encoded, so the decoding of a request gives the stored path back.
	 *
	 * @param string $stored Stored path with optional query.
	 */
	public static function encode( string $stored ): string {
		$parts = self::stored( $stored );
		return str_replace( '%', '%25', $parts['path'] ) . ( '' !== $parts['query'] ? '?' . $parts['query'] : '' );
	}

	/**
	 * A request URI or referrer as the browser sent it, without control characters. Not
	 * sanitize_text_field(): it strips percent-encoded octets, so "/caf%C3%A9/" would become "/caf/" and
	 * match another redirect. Not esc_url_raw(): it encodes brackets, so a referrer condition for
	 * "filter[category]" would no longer match.
	 *
	 * @param string $uri Request URI or URL, unslashed.
	 */
	public static function sanitize_uri( string $uri ): string {
		return (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $uri );
	}

	/**
	 * Decoded path with exactly one leading slash and no repeated slashes.
	 *
	 * @param string $path Raw path.
	 */
	public static function clean( string $path ): string {
		$path = rawurldecode( $path );
		$path = (string) preg_replace( '#/{2,}#', '/', '/' . ltrim( $path, '/' ) );
		return $path;
	}

	/**
	 * The form two paths are compared in under the given flags.
	 *
	 * @param string $path         Clean path.
	 * @param bool   $ignore_case  Compare without case.
	 * @param bool   $ignore_slash Compare without trailing slash.
	 */
	public static function key( string $path, bool $ignore_case, bool $ignore_slash ): string {
		if ( $ignore_slash && '/' !== $path ) {
			$path = rtrim( $path, '/' );
		}
		if ( ! $ignore_case ) {
			return $path;
		}
		// WordPress has no polyfill for mb_strtolower(); without mbstring only ASCII letters fold. The hashes
		// stored on a host with mbstring stay the same, because there the same function runs.
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $path ) : strtolower( $path );
	}

	/**
	 * Hash of a path under the given flags, as stored in `source_hash`.
	 *
	 * @param string $path         Clean path.
	 * @param bool   $ignore_case  Compare without case.
	 * @param bool   $ignore_slash Compare without trailing slash.
	 */
	public static function hash( string $path, bool $ignore_case, bool $ignore_slash ): string {
		return md5( self::key( $path, $ignore_case, $ignore_slash ) );
	}

	/**
	 * The hashes a stored exact source can have for this request path: one per combination of the flags.
	 *
	 * @param string $path Clean request path.
	 * @return string[]
	 */
	public static function candidates( string $path ): array {
		$hashes = array();
		foreach ( array( false, true ) as $case ) {
			foreach ( array( false, true ) as $slash ) {
				$hashes[] = self::hash( $path, $case, $slash );
			}
		}
		return array_values( array_unique( $hashes ) );
	}

	/**
	 * Query string as an array, for comparisons that ignore the order of the arguments.
	 *
	 * @param string $query Query string without the question mark.
	 * @return array<string,mixed>
	 */
	public static function args( string $query ): array {
		$args = array();
		if ( '' !== $query ) {
			parse_str( $query, $args );
		}
		return $args;
	}

	/**
	 * Whether a URL points to this site (same host as the home URL) or is relative.
	 *
	 * @param string $url URL.
	 */
	public static function is_local( string $url ): bool {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		return ! $host || strtolower( $host ) === strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	}

	/**
	 * Absolute URL for a target: relative paths are taken from the home URL.
	 *
	 * @param string $target Target as stored.
	 */
	public static function absolute( string $target ): string {
		if ( preg_match( '#^[a-z][a-z0-9+.-]*://#i', $target ) || str_starts_with( $target, '//' ) ) {
			return $target;
		}
		return home_url( '/' . ltrim( $target, '/' ) );
	}
}
