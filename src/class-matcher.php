<?php
/**
 * Finds the redirect for a URL (#5). No side effects: the front end, the URL tester and the health check
 * use the same code. Exact redirects come from one indexed query, pattern redirects from the autoloaded
 * cache; without redirects nothing is queried.
 *
 * @package Fair\Redirect
 */

namespace Fair\Redirect;

defined( 'ABSPATH' ) || exit;

/**
 * Matching and target resolution.
 */
class Matcher {

	/**
	 * The first redirect that applies to a URL.
	 *
	 * @param string              $uri     Request URI or URL of this site.
	 * @param array<string,mixed> $context Request context for the conditions (Conditions::context()).
	 * @param int[]               $skip    Redirect IDs to leave out (the tester follows chains with it).
	 * @return array{redirect: array<string,mixed>, code: int, url: string}|null
	 */
	public static function find( string $uri, array $context, array $skip = array() ): ?array {
		$request = Path::split( $uri );
		$cache   = Redirect_Store::cache();
		$now     = gmdate( 'Y-m-d H:i:s' );

		if ( $cache['exact'] > 0 ) {
			foreach ( Redirect_Store::find_exact( Path::candidates( $request['path'] ) ) as $row ) {
				if ( in_array( $row['id'], $skip, true ) ) {
					continue;
				}
				$source = Path::stored( $row['source'] );
				if ( Path::key( $source['path'], $row['ignore_case'], $row['ignore_slash'] ) !== Path::key( $request['path'], $row['ignore_case'], $row['ignore_slash'] ) ) {
					continue;
				}
				$result = self::evaluate( $row, $source['query'], array(), $request, $context, $now );
				if ( $result ) {
					return $result;
				}
			}
		}

		foreach ( $cache['patterns'] as $row ) {
			if ( in_array( $row['id'], $skip, true ) ) {
				continue;
			}
			$captures = self::captures( $row, $request );
			if ( null === $captures ) {
				continue;
			}
			$result = self::evaluate( $row, 'regex' === $row['match_type'] ? '' : Path::stored( $row['source'] )['query'], $captures, $request, $context, $now );
			if ( $result ) {
				return $result;
			}
		}
		return null;
	}

	/**
	 * Captures of a wildcard or regex redirect for the request, or null when it does not match.
	 *
	 * @param array<string,mixed>                $row     Redirect.
	 * @param array{path: string, query: string} $request Request.
	 * @return string[]|null
	 */
	public static function captures( array $row, array $request ): ?array {
		if ( 'wildcard' === $row['match_type'] ) {
			$source  = Path::stored( $row['source'] )['path'];
			$pattern = implode( '(.*)', array_map( static fn( $part ) => preg_quote( $part, '~' ), explode( '*', $source ) ) );
			if ( $row['ignore_slash'] && '/' !== $source ) {
				$pattern = rtrim( $pattern, '/' ) . '/?';
			}
			$regex   = '~^' . $pattern . '$~u' . ( $row['ignore_case'] ? 'i' : '' );
			$subject = $request['path'];
		} else {
			$regex = Redirect_Store::regex( $row['source'], $row['ignore_case'] );
			// A pattern that mentions the query is matched against path and query.
			$subject = str_contains( $row['source'], '\?' ) && '' !== $request['query'] ? $request['path'] . '?' . $request['query'] : $request['path'];
		}
		set_error_handler( static fn() => true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- an invalid stored pattern must never break a page view.
		$matched = preg_match( $regex, $subject, $matches );
		restore_error_handler();
		return 1 === $matched ? array_slice( $matches, 1 ) : null;
	}

	/**
	 * Checks query, schedule and conditions and builds the result.
	 *
	 * @param array<string,mixed>                $row          Redirect.
	 * @param string                             $source_query Query part of the source.
	 * @param string[]                           $captures     Pattern captures.
	 * @param array{path: string, query: string} $request      Request.
	 * @param array<string,mixed>                $context      Request context.
	 * @param string                             $now          Current UTC time.
	 * @return array{redirect: array<string,mixed>, code: int, url: string}|null
	 */
	private static function evaluate( array $row, string $source_query, array $captures, array $request, array $context, string $now ): ?array {
		if ( ! self::query_matches( $row['query_mode'], $source_query, $request['query'] ) ) {
			return null;
		}
		if ( ( $row['starts_at'] && $now < $row['starts_at'] ) || ( $row['ends_at'] && $now >= $row['ends_at'] ) ) {
			return null;
		}
		if ( $row['conditions'] && ! Conditions::pass( $row['conditions'], $context ) ) {
			return null;
		}
		$code = (int) $row['status_code'];
		if ( in_array( $code, Redirect_Store::NO_TARGET, true ) ) {
			return array(
				'redirect' => $row,
				'code'     => $code,
				'url'      => '',
			);
		}
		$url = self::target( $row, $captures );
		if ( '' === $url ) {
			return null;
		}
		if ( 'pass' === $row['query_mode'] ) {
			$url = self::pass_query( $url, $request['query'], $source_query );
		}
		// Never send a visitor to the URL they are on.
		$target = Path::split( $url );
		if ( Path::is_local( $url ) && $target['path'] === $request['path'] && Path::args( $target['query'] ) == Path::args( $request['query'] ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- same arguments in any order.
			return null;
		}
		return array(
			'redirect' => $row,
			'code'     => $code,
			'url'      => $url,
		);
	}

	/**
	 * Whether the request's query fits the redirect. Arguments in the source must be present in the
	 * request; "exact" also forbids any others.
	 *
	 * @param string $mode          pass, ignore or exact.
	 * @param string $source_query  Query of the source.
	 * @param string $request_query Query of the request.
	 */
	public static function query_matches( string $mode, string $source_query, string $request_query ): bool {
		$want = Path::args( $source_query );
		$have = Path::args( $request_query );
		if ( 'exact' === $mode ) {
			return self::sorted( $want ) == self::sorted( $have ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- values are strings either way.
		}
		foreach ( $want as $key => $value ) {
			if ( ! array_key_exists( $key, $have ) || $have[ $key ] !== $value ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Arguments sorted by key, recursively.
	 *
	 * @param array<string,mixed> $args Arguments.
	 * @return array<string,mixed>
	 */
	private static function sorted( array $args ): array {
		ksort( $args );
		foreach ( $args as $key => $value ) {
			if ( is_array( $value ) ) {
				$args[ $key ] = self::sorted( $value );
			}
		}
		return $args;
	}

	/**
	 * The target URL of a redirect with captures filled in, '' when the target is gone.
	 *
	 * @param array<string,mixed> $row      Redirect.
	 * @param string[]            $captures Pattern captures.
	 */
	public static function target( array $row, array $captures = array() ): string {
		if ( 'post' === $row['target_type'] ) {
			$post = get_post( (int) $row['target_id'] );
			return $post && 'publish' === $post->post_status ? (string) get_permalink( $post ) : '';
		}
		if ( 'term' === $row['target_type'] ) {
			$link = get_term_link( (int) $row['target_id'] );
			return is_wp_error( $link ) ? '' : $link;
		}
		$target = (string) $row['target'];
		$host   = self::host( Path::absolute( $target ) );
		if ( $captures ) {
			// `$1` … `$9` in any target; a `*` in the target of a wildcard redirect takes the captures in order.
			$target = (string) preg_replace_callback( '/\$(\d)/', static fn( $m ) => $captures[ (int) $m[1] - 1 ] ?? '', $target );
			if ( 'wildcard' === $row['match_type'] ) {
				$index  = 0;
				$target = (string) preg_replace_callback(
					'/\*/',
					static function () use ( $captures, &$index ) {
						return $captures[ $index++ ] ?? '';
					},
					$target
				);
			}
			// A local target stays local: captures like "/evil.example" must not make it "//evil.example".
			if ( ! preg_match( '#^[a-z][a-z0-9+.-]*:#i', $target ) ) {
				$target = '/' . ltrim( $target, '/\\' );
			}
		}
		$url = Path::absolute( $target );
		// Captures come from the request: they may never change the host the redirect was made for
		// ("https://example.com$1" with "@evil.example" would). No match is safer than a wrong one.
		return self::host( $url ) === $host ? $url : '';
	}

	/**
	 * Host of a URL, lowercase, with the port; what a browser would connect to.
	 *
	 * @param string $url Absolute URL.
	 */
	private static function host( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return '';
		}
		return strtolower( ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . ( isset( $parts['user'] ) ? '@' . $parts['user'] : '' ) );
	}

	/**
	 * Adds the request's query to the target; the target's own arguments win.
	 *
	 * @param string $url           Target URL.
	 * @param string $request_query Query of the request.
	 * @param string $source_query  Query of the source; its arguments matched and are not passed on.
	 */
	private static function pass_query( string $url, string $request_query, string $source_query ): string {
		$args = array_diff_key( Path::args( $request_query ), Path::args( $source_query ) );
		if ( ! $args ) {
			return $url;
		}
		$fragment = '';
		if ( str_contains( $url, '#' ) ) {
			list( $url, $fragment ) = explode( '#', $url, 2 );
			$fragment               = '#' . $fragment;
		}
		$own  = Path::args( (string) wp_parse_url( $url, PHP_URL_QUERY ) );
		$args = array_diff_key( $args, $own );
		if ( ! $args ) {
			return $url . $fragment;
		}
		// Keys and values encoded (RFC 3986): a request key like "x&ref" cannot add a second argument.
		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 ) . $fragment;
	}
}
