<?php
/**
 * Export (#16): CSV and JSON with every field, Apache (.htaccess) and Nginx for the web server. The server
 * formats leave out what a web server cannot evaluate (conditions, schedules, disabled redirects) and
 * say how many.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import;

use Wpfair\Redirect\Matcher;
use Wpfair\Redirect\Path;
use Wpfair\Redirect\Redirect_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Export formats.
 */
class Exporter {

	const FORMATS = array( 'csv', 'json', 'htaccess', 'nginx' );

	/** Rows read per query. */
	const BLOCK = 1000;

	/** Columns of the CSV export and the CSV import. */
	const COLUMNS = array( 'source', 'target', 'status_code', 'match_type', 'ignore_case', 'ignore_slash', 'query_mode', 'group_name', 'note', 'enabled', 'kind', 'nofollow', 'starts_at', 'ends_at', 'max_hits', 'fallback', 'rotation', 'conditions', 'hits' );

	/**
	 * Exports every redirect, or the ones with the given IDs.
	 *
	 * @param string $format One of FORMATS.
	 * @param int[]  $ids    Redirect IDs; empty for all.
	 * @return array{filename: string, type: string, content: string, count: int, skipped: int, left_out: array<int,array{id: int, source: string, reason: string}>}
	 */
	public static function export( string $format, array $ids = array() ): array {
		$rows = self::rows( $ids );
		$date = gmdate( 'Y-m-d' );
		switch ( $format ) {
			case 'json':
				$redirects = array();
				foreach ( $rows as $row ) {
					$redirects[] = self::portable( $row );
				}
				return array(
					'filename' => "wpfair-redirect-$date.json",
					'type'     => 'application/json',
					'content'  => (string) wp_json_encode(
						array(
							'plugin'    => 'wpfair-redirect',
							'version'   => 1,
							'site'      => home_url(),
							'redirects' => $redirects,
						),
						JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
					),
					'count'    => count( $redirects ),
					'skipped'  => 0,
					'left_out' => array(),
				);
			case 'htaccess':
			case 'nginx':
				return self::server( $rows, $format, $date );
			default:
				$count   = 0;
				$content = self::csv( $rows, $count );
				return array(
					'filename' => "wpfair-redirect-$date.csv",
					'type'     => 'text/csv',
					'content'  => $content,
					'count'    => $count,
					'skipped'  => 0,
					'left_out' => array(),
				);
		}
	}

	/**
	 * The redirects to export, oldest first, read in blocks of BLOCK rows (#195): a large table never sits in
	 * memory as a whole, and selected IDs are asked for, not filtered from every row.
	 *
	 * @param int[] $ids Redirect IDs; empty for all.
	 * @return \Generator<int,array<string,mixed>>
	 */
	private static function rows( array $ids ): \Generator {
		$after = 0;
		do {
			$block = Redirect_Store::query(
				array(
					'ids'      => $ids,
					'after'    => $after,
					'orderby'  => 'id',
					'order'    => 'asc',
					'per_page' => self::BLOCK,
				)
			);
			foreach ( $block as $row ) {
				yield $row;
			}
			$after = $block ? (int) end( $block )['id'] : 0;
			$full  = count( $block ) === self::BLOCK;
		} while ( $full );
	}

	/**
	 * Row without IDs, with the target as URL so it works on another site too.
	 *
	 * @param array<string,mixed> $row Redirect.
	 * @return array<string,mixed>
	 */
	public static function portable( array $row ): array {
		$data = array_intersect_key( $row, array_flip( array_merge( self::COLUMNS, array( 'target_type', 'target_id', 'position' ) ) ) );
		// Stored sources are decoded; a file import decodes once, so a literal % goes out encoded.
		if ( 'regex' !== $row['match_type'] ) {
			$data['source'] = Path::encode( $row['source'] );
		}
		if ( in_array( $row['target_type'], array( 'post', 'term' ), true ) ) {
			$data['target_url'] = Matcher::target( $row );
		}
		return $data;
	}

	/**
	 * CSV with a header row. Cells that a spreadsheet would run as a formula get a leading apostrophe.
	 *
	 * @param iterable $rows  Redirects.
	 * @param int      $count Set to the number of rows written.
	 */
	public static function csv( iterable $rows, int &$count = 0 ): string {
		$lines = array( self::csv_line( self::COLUMNS ) );
		$count = 0;
		foreach ( $rows as $row ) {
			++$count;
			$data = self::portable( $row );
			if ( isset( $data['target_url'] ) ) {
				$data['target'] = $data['target_url'];
			}
			$data['conditions'] = $row['conditions'] ? (string) wp_json_encode( $row['conditions'] ) : '';
			$data['rotation']   = $row['rotation'] ? (string) wp_json_encode( $row['rotation'] ) : '';
			$cells              = array();
			foreach ( self::COLUMNS as $column ) {
				$value   = $data[ $column ] ?? '';
				$cells[] = is_bool( $value ) ? ( $value ? '1' : '0' ) : (string) $value;
			}
			$lines[] = self::csv_line( $cells );
		}
		return implode( "\r\n", $lines ) . "\r\n";
	}

	/**
	 * One CSV line.
	 *
	 * @param string[] $cells Cells.
	 */
	private static function csv_line( array $cells ): string {
		return implode(
			',',
			array_map(
				static function ( $cell ) {
					if ( preg_match( '/^[=+\-@\t\r]/', $cell ) ) {
						$cell = "'" . $cell;
					}
					return '"' . str_replace( '"', '""', $cell ) . '"';
				},
				$cells
			)
		);
	}

	/**
	 * Rules for Apache or Nginx. Each rule answers like wpfair Redirect: same match, same status code, same
	 * target with the same query string. A redirect a web server cannot answer exactly that way is left out,
	 * with the reason and, where there is one, the setting that makes it exportable.
	 *
	 * @param iterable $rows   Redirects.
	 * @param string   $format htaccess or nginx.
	 * @param string   $date   Date for the file name.
	 * @return array{filename: string, type: string, content: string, count: int, skipped: int, left_out: array<int,array{id: int, source: string, reason: string}>}
	 */
	private static function server( iterable $rows, string $format, string $date ): array {
		$base = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		// Rules, not rows, are kept until the end, in the order the matcher tries them: exact redirects first,
		// then the patterns; both in their order.
		$entries = array();
		foreach ( $rows as $row ) {
			$entries[] = array( array( 'exact' !== $row['match_type'], $row['position'], $row['id'] ), (string) $row['source'], self::rule( $row, $format, $base ) );
		}
		usort( $entries, static fn( $a, $b ) => $a[0] <=> $b[0] );
		$rules    = array();
		$left_out = array();
		$combined = false;
		foreach ( $entries as list( $order, $source, $rule ) ) {
			if ( is_string( $rule ) ) {
				$rules[]  = $rule;
				$combined = $combined || str_contains( $rule, '$wpfair_redirect_uri' );
				continue;
			}
			$left_out[] = array(
				'id'     => (int) $order[2],
				'source' => $source,
				'reason' => $rule['reason'],
			);
		}
		$head = array(
			sprintf(
				/* translators: 1: number of redirects, 2: date, 3: URL of the site */
				__( 'wpfair Redirect: %1$d redirects, exported on %2$s from %3$s.', 'wpfair-redirect' ),
				count( $rules ),
				$date,
				home_url()
			),
			'nginx' === $format
				? __( 'Paste these lines into the server block of the site, above its location blocks, and reload Nginx.', 'wpfair-redirect' )
				: __( 'Paste these lines into the .htaccess file in the folder of the site, above "# BEGIN WordPress".', 'wpfair-redirect' ),
			__( 'Turn the redirects off in wpfair Redirect afterwards, so they are not kept in two places.', 'wpfair-redirect' ),
		);
		foreach ( $left_out as $skip ) {
			$head[] = sprintf(
				/* translators: 1: redirect ID, 2: source, 3: reason */
				__( 'Left out %1$d %2$s: %3$s', 'wpfair-redirect' ),
				$skip['id'],
				$skip['source'],
				$skip['reason']
			);
		}
		$comments = implode( "\n", array_map( static fn( $line ) => '# ' . $line, $head ) );
		if ( 'nginx' === $format ) {
			$content = $comments . "\n" . ( $combined ? "set \$wpfair_redirect_uri \"\$uri?\$args\";\n" : '' ) . implode( "\n", $rules ) . "\n";
		} else {
			$content = $comments . "\n<IfModule mod_rewrite.c>\nRewriteEngine On\n" . implode( "\n", $rules ) . "\n</IfModule>\n";
		}
		return array(
			'filename' => 'nginx' === $format ? "wpfair-redirect-$date.conf" : "wpfair-redirect-$date.htaccess",
			'type'     => 'text/plain',
			'content'  => $content,
			'count'    => count( $rules ),
			'skipped'  => count( $left_out ),
			'left_out' => $left_out,
		);
	}

	/**
	 * The rule for one redirect, or why there is none.
	 *
	 * @param array<string,mixed> $row    Redirect.
	 * @param string              $format htaccess or nginx.
	 * @param string              $base   Path of the home URL without trailing slash, '' at the root.
	 * @return string|array{reason: string}
	 */
	public static function rule( array $row, string $format, string $base ) {
		$reason = self::unsupported( $row, $format, $base );
		if ( '' !== $reason ) {
			return array( 'reason' => $reason );
		}
		$code   = (int) $row['status_code'];
		$gone   = in_array( $code, Redirect_Store::NO_TARGET, true );
		$target = $gone ? '' : self::target( $row );
		if ( ! $gone && '' === $target ) {
			return array( 'reason' => __( 'Its target is not published, so it does not redirect.', 'wpfair-redirect' ) );
		}
		if ( ! $gone && preg_match( '#^[a-z][a-z0-9+.-]*://[^/]*\$#i', $target ) ) {
			return array( 'reason' => __( 'A capture in its target could change the host the visitor is sent to.', 'wpfair-redirect' ) );
		}
		// A regex is no path: its ? are quantifiers, not the start of a query string.
		$source = 'regex' === $row['match_type'] ? array(
			'path'  => (string) $row['source'],
			'query' => '',
		) : Path::stored( (string) $row['source'] );
		$path   = self::path_regex( $row, $source['path'], $base );
		$query  = self::query_regex( $row, $source['query'] );
		$pass   = 'pass' === $row['query_mode'];
		$label  = sprintf( '# %d: %s -> %s', $row['id'], $row['source'], $gone ? (string) $code : $target . ' (' . $code . ')' );
		return $label . "\n" . ( 'nginx' === $format
			? self::nginx( $row, $path, $query, $target, $code, $pass )
			: self::apache( $row, $path, $query, $target, $code, $pass ) );
	}

	/**
	 * Why a web server cannot answer a redirect exactly like wpfair Redirect, or ''.
	 *
	 * @param array<string,mixed> $row    Redirect.
	 * @param string              $format htaccess or nginx.
	 * @param string              $base   Path of the home URL.
	 */
	private static function unsupported( array $row, string $format, string $base ): string {
		$source_query = 'regex' === $row['match_type'] ? '' : Path::stored( (string) $row['source'] )['query'];
		$target_query = 'url' === $row['target_type'] && str_contains( (string) $row['target'], '?' );
		$code         = (int) $row['status_code'];
		$checks       = array(
			array( ! $row['enabled'], __( 'It is turned off.', 'wpfair-redirect' ) ),
			array( (bool) $row['conditions'], __( 'It has conditions, and a web server cannot check them.', 'wpfair-redirect' ) ),
			array( $row['starts_at'] || $row['ends_at'], __( 'It has a start or end date, and a web server cannot check it.', 'wpfair-redirect' ) ),
			array( (bool) $row['max_hits'], __( 'It ends after a number of hits, and a web server cannot count them.', 'wpfair-redirect' ) ),
			array( ! empty( $row['rotation'] ), __( 'It rotates between several targets, and a web server cannot choose them like wpfair Redirect.', 'wpfair-redirect' ) ),
			array( 'pass' === $row['query_mode'] && '' !== $source_query, __( 'Its source has a query string that wpfair Redirect leaves out when it passes the rest on; a web server cannot. Set the query string to Ignore or Exact to export it.', 'wpfair-redirect' ) ),
			array( 'pass' === $row['query_mode'] && $target_query && ! in_array( $code, Redirect_Store::NO_TARGET, true ), __( 'Its target has a query string, and wpfair Redirect keeps the target\'s arguments when it passes the visitor\'s on; a web server cannot. Set the query string to Ignore to export it.', 'wpfair-redirect' ) ),
			array( 'regex' === $row['match_type'] && str_contains( (string) $row['source'], '\\?' ), __( 'Its regular expression tests the query string too, which the exported rules cannot do the same way.', 'wpfair-redirect' ) ),
			array( (bool) array_filter( Path::args( $source_query ), 'is_array' ), __( 'Its source has a list argument like a[]=1, which a web server cannot compare the way PHP reads it.', 'wpfair-redirect' ) ),
			array( 'nginx' === $format && 'regex' === $row['match_type'] && 'exact' === $row['query_mode'], __( 'Nginx cannot combine a regular expression with the query string setting Exact. Choose Pass on or Ignore.', 'wpfair-redirect' ) ),
			array( '' !== $base && 'regex' === $row['match_type'] && ( ! str_starts_with( (string) $row['source'], '^/' ) || substr_count( (string) $row['source'], '^' ) > 1 ), __( 'On a site in a subfolder, only a regular expression that starts with ^/ can get the folder added.', 'wpfair-redirect' ) ),
		);
		foreach ( $checks as $check ) {
			if ( $check[0] ) {
				return $check[1];
			}
		}
		return '';
	}

	/**
	 * Regex for the whole request path, folder of the site included, without delimiters. Exact and
	 * wildcard sources are quoted; a regex gets the folder after its ^/.
	 *
	 * @param array<string,mixed> $row  Redirect.
	 * @param string              $path Path of the source.
	 * @param string              $base Path of the home URL.
	 */
	private static function path_regex( array $row, string $path, string $base ): string {
		if ( 'regex' === $row['match_type'] ) {
			$regex = (string) $row['source'];
			return '' === $base ? $regex : '^' . preg_quote( $base, '#' ) . substr( $regex, 1 );
		}
		$slash = $row['ignore_slash'] && '/' !== $path;
		if ( $slash ) {
			$path = rtrim( $path, '/' );
		}
		$quoted = implode( '(.*)', array_map( static fn( $part ) => preg_quote( $part, '#' ), explode( '*', $base . $path ) ) );
		if ( 'exact' === $row['match_type'] ) {
			$quoted = preg_quote( $base . $path, '#' );
		}
		return '^' . $quoted . ( $slash ? '/?' : '' ) . '$';
	}

	/**
	 * Regex for the query string, anchored at its start, or '' when any query string will do. The
	 * arguments of the source must be there, in any order; Exact allows no others.
	 *
	 * @param array<string,mixed> $row          Redirect.
	 * @param string              $source_query Query of the source.
	 */
	private static function query_regex( array $row, string $source_query ): string {
		// The matcher reads the query with parse_str(): a repeated key counts with its last value. So each
		// argument of the source must be there as the last one with its key; Exact allows no other keys.
		$regex = '';
		$keys  = array();
		foreach ( Path::args( $source_query ) as $key => $value ) {
			$key    = preg_quote( rawurlencode( (string) $key ), '#' );
			$value  = preg_quote( rawurlencode( (string) $value ), '#' );
			$keys[] = $key;
			$regex .= '(?=(?:.*&)?' . $key . '=' . $value . '(?:&(?!(?:.*&)?' . $key . '=)|$))';
		}
		if ( 'exact' === $row['query_mode'] ) {
			$any    = '(?:' . implode( '|', $keys ) . ')=[^&]*';
			$regex .= $keys ? $any . '(?:&' . $any . ')*$' : '$';
		}
		return '' === $regex ? '' : '^' . $regex;
	}

	/**
	 * The target as wpfair Redirect sends it, with $1 … $9 for the captures (a * of a wildcard target takes
	 * them in order): absolute, and cleaned like wp_redirect() does.
	 *
	 * @param array<string,mixed> $row Redirect.
	 */
	private static function target( array $row ): string {
		if ( 'url' !== $row['target_type'] ) {
			return Matcher::target( $row );
		}
		$target = (string) $row['target'];
		if ( 'wildcard' === $row['match_type'] ) {
			$index = 0;
			// By reference: an arrow function would count on a copy and write $1 for every star.
			$target = (string) preg_replace_callback(
				'/\*/',
				static function () use ( &$index ) {
					return '$' . ( ++$index );
				},
				$target
			);
		}
		if ( 'exact' !== $row['match_type'] && ! preg_match( '#^[a-z][a-z0-9+.-]*:#i', $target ) ) {
			$target = '/' . ltrim( $target, '/\\' );
		}
		// wp_redirect() cleans the URL and would drop the $ of the captures.
		$target = (string) preg_replace( '/\$(\d)/', 'FAIRREDIRECTCAPTURE$1', Path::absolute( $target ) );
		return (string) preg_replace( '/FAIRREDIRECTCAPTURE(\d)/', '\$$1', wp_sanitize_redirect( $target ) );
	}

	/**
	 * One mod_rewrite rule. The path is tested on REQUEST_URI (decoded, with the folder of the site),
	 * so the captures are %1 … %9; the query string on QUERY_STRING, before it, so they stay the path's.
	 *
	 * @param array<string,mixed> $row    Redirect.
	 * @param string              $path   Path regex.
	 * @param string              $query  Query regex or ''.
	 * @param string              $target Target or '' for 410 and 451.
	 * @param int                 $code   Status code.
	 * @param bool                $pass   Whether the query string is passed on.
	 */
	private static function apache( array $row, string $path, string $query, string $target, int $code, bool $pass ): string {
		$quote = static fn( string $value ) => '"' . str_replace( '"', '\"', $value ) . '"';
		$conds = array();
		if ( '' !== $query ) {
			$conds[] = 'RewriteCond %{QUERY_STRING} ' . $quote( $query );
		} elseif ( 'exact' === $row['query_mode'] ) {
			$conds[] = 'RewriteCond %{QUERY_STRING} ^$';
		}
		$conds[] = 'RewriteCond %{REQUEST_URI} ' . $quote( $path ) . ( $row['ignore_case'] ? ' [NC]' : '' );
		if ( '' === $target ) {
			return implode( "\n", $conds ) . "\nRewriteRule ^ - [" . ( 410 === $code ? 'G' : 'R=451' ) . ',L]';
		}
		// A literal % or $ would read as a back-reference.
		$substitution = (string) preg_replace( '/\$(\d)/', '%$1', str_replace( '%', '\%', $target ) );
		$flags        = 'R=' . $code . ',L,NE';
		if ( ! $pass ) {
			return implode( "\n", $conds ) . "\nRewriteRule ^ " . $quote( $substitution ) . ' [' . $flags . ',QSD]';
		}
		if ( ! str_contains( $substitution, '#' ) ) {
			// Apache appends the query string of the request to a target without one.
			return implode( "\n", $conds ) . "\nRewriteRule ^ " . $quote( $substitution ) . ' [' . $flags . ']';
		}
		// The query string goes before the fragment: one rule with a query string, one without.
		list( $url, $fragment ) = explode( '#', $substitution, 2 );
		return implode( "\n", array_merge( array( 'RewriteCond %{QUERY_STRING} .' ), $conds ) ) . "\nRewriteRule ^ " . $quote( $url . '?%{QUERY_STRING}#' . $fragment ) . ' [' . $flags . "]\n"
			. implode( "\n", $conds ) . "\nRewriteRule ^ " . $quote( $substitution ) . ' [' . $flags . ',QSD]';
	}

	/**
	 * One Nginx rule on the server level, where a return ends the request before any location. The path
	 * is tested on $uri (decoded, with the folder of the site); with a query condition, path and query
	 * together on "$uri?$args" (set once at the top of the export).
	 *
	 * @param array<string,mixed> $row    Redirect.
	 * @param string              $path   Path regex.
	 * @param string              $query  Query regex or ''.
	 * @param string              $target Target or '' for 410 and 451.
	 * @param int                 $code   Status code.
	 * @param bool                $pass   Whether the query string is passed on.
	 */
	private static function nginx( array $row, string $path, string $query, string $target, int $code, bool $pass ): string {
		// Nginx reads \\ and \" in a quoted string as \ and ".
		$quote = static fn( string $value ) => '"' . str_replace( array( '\\\\', '"' ), array( '\\\\\\\\', '\\"' ), $value ) . '"';
		$case  = $row['ignore_case'] ? '(?i)' : '';
		if ( '' !== $query || 'exact' === $row['query_mode'] ) {
			// The query part starts after the separating ?; its own ^ would never match there.
			$query = '' === $query ? '$' : substr( $query, 1 );
			$test  = '$wpfair_redirect_uri ~ ' . $quote( $case . substr( $path, 0, -1 ) . ( $case ? '(?-i)' : '' ) . '\?' . $query );
		} else {
			$test = '$uri ~ ' . $quote( $case . $path );
		}
		if ( '' === $target ) {
			$return = (string) $code;
		} else {
			$url = $target;
			if ( $pass ) {
				$url = str_contains( $target, '#' ) ? str_replace( '#', '$is_args$args#', $target ) : $target . '$is_args$args';
			}
			$return = $code . ' ' . $quote( $url );
		}
		return 'if (' . $test . ') { return ' . $return . '; }';
	}
}
