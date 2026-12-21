<?php
/**
 * Finds the redirect for a URL (#5). No side effects: the front end, the URL tester and the health check
 * use the same code. Exact redirects come from one indexed query, pattern redirects from the autoloaded
 * cache; without redirects nothing is queried.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect;

defined( 'ABSPATH' ) || exit;

/**
 * Matching and target resolution.
 */
class Matcher {

	/**
	 * The first redirect that applies to a URL.
	 *
	 * @param string                       $uri     Request URI or URL of this site.
	 * @param array<string,mixed>|\Closure $context Request context for the conditions (Conditions::context()), or a
	 *                                     closure that returns it, called only when a redirect has conditions.
	 * @param int[]                        $skip    Redirect IDs to leave out (the tester follows chains with it).
	 * @param string[]|null                $varies  Set by reference when the answer for this URL can change with the
	 *                                              visitor or the time (#103): the request headers it read, for Vary,
	 *                                              an empty list when only time matters; left null otherwise.
	 * @return array{redirect: array<string,mixed>, code: int, url: string}|null
	 */
	public static function find( string $uri, array|\Closure $context, array $skip = array(), ?array &$varies = null ): ?array {
		$request = Path::split( $uri );
		$cache   = Redirect_Store::cache();
		$now     = gmdate( 'Y-m-d H:i:s' );

		// While a deferred run may be writing, the cache can miss its redirects (#220); the table answers.
		$stale = Redirect_Store::stale();
		if ( $cache['exact'] > 0 || $stale ) {
			$hashes = Path::candidates( $request['path'] );
			// Most page views have no redirect; the filter answers that without a query.
			$rows = $stale || null === $cache['filter'] || self::in_filter( $cache['filter'], $hashes ) ? Redirect_Store::find_exact( $hashes ) : array();
			foreach ( $rows as $row ) {
				if ( in_array( $row['id'], $skip, true ) ) {
					continue;
				}
				$source = Path::stored( $row['source'] );
				if ( Path::key( $source['path'], $row['ignore_case'], $row['ignore_slash'] ) !== Path::key( $request['path'], $row['ignore_case'], $row['ignore_slash'] ) ) {
					continue;
				}
				$result = self::evaluate( $row, $source['query'], array(), $request, $context, $now, $varies );
				if ( $result ) {
					return $result;
				}
			}
		}

		if ( ! $cache['patterns'] ) {
			return null;
		}
		// Only patterns whose source can match this path: those under its first segment and those that
		// require none, in their order; then the literal start of the source before the regex runs.
		// The index and the prefixes fold ASCII only. Unicode case folding lets "ſ" match "s" and the Kelvin
		// sign "k"; a path beyond ASCII therefore tries every pattern and leaves case to the regex.
		$ascii = ! preg_match( '/[^\x00-\x7F]/', $request['path'] );
		$lower = strtolower( $request['path'] );
		$list  = $ascii ? self::merge( $cache['index'][ self::segment( $request['path'], true ) ] ?? array(), $cache['any'] ) : array_keys( $cache['patterns'] );
		foreach ( $list as $i ) {
			list( $id, $regex, $prefix, $with_query, $ignore_case ) = $cache['patterns'][ $i ];
			if ( in_array( $id, $skip, true ) || ( '' !== $prefix && ( $ascii || ! $ignore_case ) && ! str_starts_with( $ignore_case ? $lower : $request['path'], $prefix ) ) ) {
				continue;
			}
			$captures = self::run(
				array(
					'regex'      => $regex,
					'with_query' => $with_query,
				),
				$request
			);
			if ( null === $captures ) {
				continue;
			}
			// The cache holds only what the match needs; the redirect itself comes by its primary key.
			$row = Redirect_Store::get( $id );
			if ( ! $row ) {
				continue;
			}
			$result = self::evaluate( $row, 'regex' === $row['match_type'] ? '' : Path::stored( $row['source'] )['query'], $captures, $request, $context, $now, $varies );
			if ( $result ) {
				return $result;
			}
		}
		return null;
	}

	/**
	 * Redirects whose source fits the URL but that did not answer, and why (#223): the URL tester says so
	 * instead of "no redirect". Reads turned off redirects too, so it is for the admin only, never the
	 * front end. Call it only when find() found nothing.
	 *
	 * @param string              $uri     URL or path of this site.
	 * @param array<string,mixed> $context Request context, as for find().
	 * @param int                 $limit   Redirects at most.
	 * @return array<int,array{id: int, source: string, kind: string, reason: string, date: string, max_hits: int}>
	 *         reason: off, starts (date), condition, page_exists (only when the page does not exist), ended
	 *         (date), limit (max_hits), target (the post or term it leads to is gone).
	 */
	public static function unanswered( string $uri, array $context, int $limit = 5 ): array {
		$request = Path::split( $uri );
		$now     = gmdate( 'Y-m-d H:i:s' );
		$found   = array();
		$check   = static function ( array $row, string $source_query, array $captures ) use ( $request, $context, $now, &$found ) {
			if ( ! self::query_matches( $row['query_mode'], $source_query, $request['query'] ) ) {
				return;
			}
			$reason = self::reason( $row, $captures, $context, $now );
			if ( '' === $reason ) {
				return;
			}
			$found[] = array(
				'id'       => (int) $row['id'],
				'source'   => (string) $row['source'],
				'kind'     => (string) $row['kind'],
				'reason'   => $reason,
				'date'     => (string) ( 'starts' === $reason ? $row['starts_at'] : ( 'ended' === $reason ? $row['ends_at'] : '' ) ),
				'max_hits' => (int) $row['max_hits'],
			);
		};
		foreach ( Redirect_Store::find_exact( Path::candidates( $request['path'] ), false ) as $row ) {
			$source = Path::stored( $row['source'] );
			if ( Path::key( $source['path'], $row['ignore_case'], $row['ignore_slash'] ) === Path::key( $request['path'], $row['ignore_case'], $row['ignore_slash'] ) ) {
				$check( $row, $source['query'], array() );
			}
		}
		foreach ( Redirect_Store::find_patterns() as $row ) {
			if ( count( $found ) >= $limit ) {
				break;
			}
			$captures = self::captures( $row, $request );
			if ( null !== $captures ) {
				$check( $row, 'regex' === $row['match_type'] ? '' : Path::stored( $row['source'] )['query'], $captures );
			}
		}
		return array_slice( $found, 0, $limit );
	}

	/**
	 * Why a redirect whose source and query fit did not answer, in the order evaluate() decides; '' when
	 * it would answer, or for a reason the tester does not name (a target that is the URL itself).
	 *
	 * @param array<string,mixed> $row      Redirect.
	 * @param string[]            $captures Pattern captures.
	 * @param array<string,mixed> $context  Request context.
	 * @param string              $now      Current UTC time.
	 */
	private static function reason( array $row, array $captures, array $context, string $now ): string {
		if ( empty( $row['enabled'] ) ) {
			return 'off';
		}
		if ( $row['starts_at'] && $now < $row['starts_at'] ) {
			return 'starts';
		}
		if ( $row['conditions'] && ! Conditions::pass( $row['conditions'], $context ) ) {
			// Only "Only when the page does not exist" failed: the page is there, which needs its own words.
			$failed = array_filter( (array) $row['conditions'], static fn( $condition ) => ! Conditions::pass( array( $condition ), $context ) );
			return array( 'not_found' ) === array_values( array_unique( array_column( $failed, 'type' ) ) ) ? 'page_exists' : 'condition';
		}
		if ( Redirect_Store::ended( $row, $now ) ) {
			if ( '' !== (string) ( $row['fallback'] ?? '' ) ) {
				return '';
			}
			return ! empty( $row['ends_at'] ) && $now >= $row['ends_at'] ? 'ended' : 'limit';
		}
		if ( ! in_array( (int) $row['status_code'], Redirect_Store::NO_TARGET, true ) && '' === self::target( $row, $captures ) ) {
			return 'target';
		}
		return '';
	}

	/**
	 * What find() needs of a wildcard or regex redirect, computed once when the cache is built: the full
	 * regex, whether it is matched against path and query, and the literal start every matching path has
	 * (lower case when the redirect ignores case, '' when the source has none).
	 *
	 * @param array<string,mixed> $row Redirect.
	 * @return array{regex: string, with_query: bool, prefix: string}
	 */
	public static function compile( array $row ): array {
		if ( 'wildcard' === $row['match_type'] ) {
			$source  = Path::stored( $row['source'] )['path'];
			$pattern = implode( '(.*)', array_map( static fn( $part ) => preg_quote( $part, '~' ), explode( '*', $source ) ) );
			if ( $row['ignore_slash'] && '/' !== $source ) {
				$pattern = rtrim( $pattern, '/' ) . '/?';
			}
			$regex = '~^' . $pattern . '$~u' . ( $row['ignore_case'] ? 'i' : '' );
			$query = false;
			$star  = strpos( $source, '*' );
			// Without a star the whole path is literal, except the slash at the end the flag makes optional.
			$prefix = false === $star ? rtrim( $source, '/' ) : substr( $source, 0, $star );
		} else {
			$regex  = Redirect_Store::regex( $row['source'], $row['ignore_case'] );
			$query  = str_contains( $row['source'], '\?' );
			$prefix = self::literal( $row['source'] );
		}
		if ( $row['ignore_case'] ) {
			// Case folding beyond ASCII is left to the regex.
			$prefix = strtolower( (string) preg_replace( '/[^\x00-\x7F].*$/s', '', $prefix ) );
		}
		return array(
			'regex'      => $regex,
			'with_query' => $query,
			'prefix'     => $prefix,
		);
	}

	/**
	 * The literal start of a regex that every match has: after `^/`, up to the first character with a
	 * meaning; a character followed by a quantifier is optional, so it is left out. '' for a regex with
	 * an alternative (`|`) or without `^/`.
	 *
	 * @param string $pattern Regex without delimiters.
	 */
	private static function literal( string $pattern ): string {
		if ( ! str_starts_with( $pattern, '^/' ) || str_contains( $pattern, '|' ) ) {
			return '';
		}
		$literal = '';
		$length  = strlen( $pattern );
		for ( $i = 1; $i < $length; $i++ ) {
			$char = $pattern[ $i ];
			// A character beyond ASCII may be several bytes, and a quantifier after it would leave half of it.
			if ( ord( $char ) > 127 || str_contains( '\\.[](){}*+?^$', $char ) ) {
				if ( str_contains( '*+?{', $char ) ) {
					$literal = substr( $literal, 0, -1 );
				}
				break;
			}
			$literal .= $char;
		}
		return $literal;
	}

	/**
	 * First path segment in lower case: of a request path (`/a/b` and `/a` give `a`), or of a pattern's
	 * prefix, where it counts only when the prefix closes it with a slash (`/a/` gives `a`, `/a` gives '').
	 *
	 * @param string $path    Path or prefix.
	 * @param bool   $request Whether it is a request path.
	 */
	public static function segment( string $path, bool $request ): string {
		if ( ! str_starts_with( $path, '/' ) ) {
			return '';
		}
		$end = strpos( $path, '/', 1 );
		if ( false === $end ) {
			return $request ? strtolower( substr( $path, 1 ) ) : '';
		}
		return strtolower( substr( $path, 1, $end - 1 ) );
	}

	/**
	 * Two ascending lists of cache positions merged into one, so the order of the redirects holds.
	 *
	 * @param int[] $a List.
	 * @param int[] $b List.
	 * @return int[]
	 */
	private static function merge( array $a, array $b ): array {
		if ( ! $a || ! $b ) {
			return $a ? $a : $b;
		}
		$merged = array();
		$i      = 0;
		$j      = 0;
		$count  = array( count( $a ), count( $b ) );
		while ( $i < $count[0] || $j < $count[1] ) {
			$merged[] = $j >= $count[1] || ( $i < $count[0] && $a[ $i ] < $b[ $j ] ) ? $a[ $i++ ] : $b[ $j++ ];
		}
		return $merged;
	}

	/**
	 * Whether one of the hashes may belong to an exact redirect: binary search for its first 8
	 * characters in the sorted filter of the cache. A false yes costs one query, a no is always right.
	 *
	 * @param string   $filter Sorted starts of the hashes, 8 characters each.
	 * @param string[] $hashes Hashes of the request.
	 */
	private static function in_filter( string $filter, array $hashes ): bool {
		$count = intdiv( strlen( $filter ), 8 );
		foreach ( $hashes as $hash ) {
			$start = substr( $hash, 0, 8 );
			$low   = 0;
			$high  = $count - 1;
			while ( $low <= $high ) {
				$middle  = ( $low + $high ) >> 1;
				$compare = strcmp( substr( $filter, $middle * 8, 8 ), $start );
				if ( 0 === $compare ) {
					return true;
				}
				if ( $compare < 0 ) {
					$low = $middle + 1;
				} else {
					$high = $middle - 1;
				}
			}
		}
		return false;
	}

	/**
	 * Captures of a wildcard or regex redirect for the request, or null when it does not match.
	 *
	 * @param array<string,mixed>                $row     Redirect, compiled (cache) or as stored.
	 * @param array{path: string, query: string} $request Request.
	 * @return string[]|null
	 */
	public static function captures( array $row, array $request ): ?array {
		return self::run( isset( $row['regex'] ) ? $row : $row + self::compile( $row ), $request );
	}

	/**
	 * Runs the compiled regex of a redirect.
	 *
	 * @param array<string,mixed>                $row     Compiled redirect.
	 * @param array{path: string, query: string} $request Request.
	 * @return string[]|null
	 */
	private static function run( array $row, array $request ): ?array {
		// A pattern that mentions the query is matched against path and query.
		$subject = $row['with_query'] && '' !== $request['query'] ? $request['path'] . '?' . $request['query'] : $request['path'];
		set_error_handler( static fn() => true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- an invalid stored pattern must never break a page view.
		$matched = preg_match( $row['regex'], $subject, $matches );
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
	 * @param array<string,mixed>|\Closure       $context      Request context, see find().
	 * @param string                             $now          Current UTC time.
	 * @param string[]|null                      $varies       See find().
	 * @return array{redirect: array<string,mixed>, code: int, url: string}|null
	 */
	private static function evaluate( array $row, string $source_query, array $captures, array $request, array|\Closure $context, string $now, ?array &$varies ): ?array {
		if ( ! self::query_matches( $row['query_mode'], $source_query, $request['query'] ) ) {
			return null;
		}
		// Whether it applies or not, this redirect decided the answer for this URL.
		$headers = self::varies( $row, $now );
		if ( null !== $headers ) {
			$varies = array_values( array_unique( array_merge( $varies ?? array(), $headers ) ) );
		}
		if ( $row['starts_at'] && $now < $row['starts_at'] ) {
			return null;
		}
		if ( $row['conditions'] && ! Conditions::pass( $row['conditions'], is_array( $context ) ? $context : $context() ) ) {
			return null;
		}
		$code = (int) $row['status_code'];
		if ( Redirect_Store::ended( $row, $now ) ) {
			// After the end: on to the fallback URL, if there is one; a 410 or 451 becomes a temporary 302.
			if ( '' === (string) ( $row['fallback'] ?? '' ) ) {
				return null;
			}
			$url  = Path::absolute( $row['fallback'] );
			$code = in_array( $code, Redirect_Store::NO_TARGET, true ) ? 302 : $code;
		} else {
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
	 * What else than the URL decides whether a redirect applies and where it leads (#103): conditions on
	 * the request, a start that is still to come, an end or a hit limit still ahead, a rotation. Null for
	 * a redirect that answers every request the same; otherwise the request headers it reads, so caches
	 * can vary on them (an empty list when only time or the hit counter matter). "Only when the page does
	 * not exist" depends on the site's content, not the request, like any redirect that is later deleted.
	 *
	 * @param array<string,mixed> $row Redirect.
	 * @param string              $now Current UTC time.
	 * @return string[]|null
	 */
	public static function varies( array $row, string $now ): ?array {
		$headers = array();
		$varies  = false;
		foreach ( (array) $row['conditions'] as $condition ) {
			if ( 'not_found' === $condition['type'] ) {
				continue;
			}
			$varies  = true;
			$headers = array_merge( $headers, Conditions::headers( (string) $condition['type'] ) );
		}
		if ( ! Redirect_Store::ended( $row, $now ) && ( ( $row['starts_at'] && $now < $row['starts_at'] ) || $row['ends_at'] || $row['max_hits'] || ! empty( $row['rotation'] ) ) ) {
			$varies = true;
		}
		return $varies ? array_values( array_unique( $headers ) ) : null;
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
	public static function pass_query( string $url, string $request_query, string $source_query ): string {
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
