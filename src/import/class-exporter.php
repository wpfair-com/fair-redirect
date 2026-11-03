<?php
/**
 * Export (#16): CSV and JSON with every field, Apache (.htaccess) and Nginx for the web server. The server
 * formats leave out what a web server cannot evaluate (conditions, schedules, disabled redirects) and
 * say how many.
 *
 * @package Fair\Redirect
 */

namespace Fair\Redirect\Import;

use Fair\Redirect\Matcher;
use Fair\Redirect\Path;
use Fair\Redirect\Redirect_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Export formats.
 */
class Exporter {

	const FORMATS = array( 'csv', 'json', 'htaccess', 'nginx' );

	/** Columns of the CSV export and the CSV import. */
	const COLUMNS = array( 'source', 'target', 'status_code', 'match_type', 'ignore_case', 'ignore_slash', 'query_mode', 'group_name', 'note', 'enabled', 'kind', 'nofollow', 'starts_at', 'ends_at', 'conditions', 'hits' );

	/**
	 * Exports every redirect.
	 *
	 * @param string $format One of FORMATS.
	 * @return array{filename: string, type: string, content: string, count: int, skipped: int}
	 */
	public static function export( string $format ): array {
		$rows = Redirect_Store::query(
			array(
				'orderby' => 'id',
				'order'   => 'asc',
			)
		);
		$date = gmdate( 'Y-m-d' );
		switch ( $format ) {
			case 'json':
				return array(
					'filename' => "fair-redirect-$date.json",
					'type'     => 'application/json',
					'content'  => (string) wp_json_encode(
						array(
							'plugin'    => 'fair-redirect',
							'version'   => 1,
							'site'      => home_url(),
							'redirects' => array_map( array( self::class, 'portable' ), $rows ),
						),
						JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
					),
					'count'    => count( $rows ),
					'skipped'  => 0,
				);
			case 'htaccess':
			case 'nginx':
				return self::server( $rows, $format, $date );
			default:
				return array(
					'filename' => "fair-redirect-$date.csv",
					'type'     => 'text/csv',
					'content'  => self::csv( $rows ),
					'count'    => count( $rows ),
					'skipped'  => 0,
				);
		}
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
	 * @param array<int,array<string,mixed>> $rows Redirects.
	 */
	public static function csv( array $rows ): string {
		$lines = array( self::csv_line( self::COLUMNS ) );
		foreach ( $rows as $row ) {
			$data = self::portable( $row );
			if ( isset( $data['target_url'] ) ) {
				$data['target'] = $data['target_url'];
			}
			$data['conditions'] = $row['conditions'] ? (string) wp_json_encode( $row['conditions'] ) : '';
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
	 * Rules for Apache or Nginx.
	 *
	 * @param array<int,array<string,mixed>> $rows   Redirects.
	 * @param string                         $format htaccess or nginx.
	 * @param string                         $date   Date for the file name.
	 * @return array{filename: string, type: string, content: string, count: int, skipped: int}
	 */
	private static function server( array $rows, string $format, string $date ): array {
		$lines   = array();
		$skipped = 0;
		foreach ( $rows as $row ) {
			if ( ! $row['enabled'] || $row['conditions'] || $row['starts_at'] || $row['ends_at'] || ( '' !== Path::stored( $row['source'] )['query'] && 'regex' !== $row['match_type'] ) ) {
				++$skipped;
				continue;
			}
			$line = 'nginx' === $format ? self::nginx( $row ) : self::apache( $row );
			if ( '' === $line ) {
				++$skipped;
				continue;
			}
			$lines[] = $line;
		}
		$header = sprintf(
			/* translators: 1: date, 2: number of redirects left out */
			__( 'Fair Redirect export of %1$s. Left out: %2$d redirects with conditions, a schedule, a query string or disabled.', 'fair-redirect' ),
			$date,
			$skipped
		);
		if ( 'nginx' === $format ) {
			$content = '# ' . $header . "\n" . implode( "\n", $lines ) . "\n";
		} else {
			$content = '# ' . $header . "\n<IfModule mod_rewrite.c>\nRewriteEngine On\n" . implode( "\n", $lines ) . "\n</IfModule>\n";
		}
		return array(
			'filename' => 'nginx' === $format ? "fair-redirect-$date.conf" : "fair-redirect-$date.htaccess",
			'type'     => 'text/plain',
			'content'  => $content,
			'count'    => count( $lines ),
			'skipped'  => $skipped,
		);
	}

	/**
	 * Regex of a redirect for a web server, without delimiters; Apache wants it without the leading slash.
	 *
	 * @param array<string,mixed> $row    Redirect.
	 * @param bool                $apache For Apache.
	 */
	private static function pattern( array $row, bool $apache ): string {
		$path = Path::stored( $row['source'] )['path'];
		if ( 'regex' === $row['match_type'] ) {
			$pattern = $row['source'];
		} elseif ( 'wildcard' === $row['match_type'] ) {
			$pattern = '^' . implode( '(.*)', array_map( static fn( $part ) => preg_quote( $part, '#' ), explode( '*', $path ) ) ) . '$';
		} else {
			$quoted  = preg_quote( $row['ignore_slash'] && '/' !== $path ? rtrim( $path, '/' ) : $path, '#' );
			$pattern = '^' . $quoted . ( $row['ignore_slash'] && '/' !== $path ? '/?' : '' ) . '$';
		}
		if ( $apache ) {
			$pattern = (string) preg_replace( '#^\^/#', '^', $pattern );
		}
		return str_replace( ' ', '\ ', $pattern );
	}

	/**
	 * Target URL for a web server: `*` of wildcard targets becomes `$1`.
	 *
	 * @param array<string,mixed> $row Redirect.
	 */
	private static function target( array $row ): string {
		$target = 'url' === $row['target_type'] ? Path::absolute( (string) $row['target'] ) : Matcher::target( $row );
		if ( 'wildcard' === $row['match_type'] ) {
			$index  = 0;
			$target = (string) preg_replace_callback(
				'/\*/',
				static function () use ( &$index ) {
					return '$' . ( ++$index );
				},
				$target
			);
		}
		return $target;
	}

	/**
	 * One mod_rewrite rule.
	 *
	 * @param array<string,mixed> $row Redirect.
	 */
	private static function apache( array $row ): string {
		$flags = array( 'L' );
		if ( $row['ignore_case'] ) {
			$flags[] = 'NC';
		}
		if ( in_array( $row['status_code'], Redirect_Store::NO_TARGET, true ) ) {
			return 'RewriteRule ' . self::pattern( $row, true ) . ' - [' . implode( ',', array_merge( array( 410 === $row['status_code'] ? 'G' : 'R=451' ), $flags ) ) . ']';
		}
		$target = self::target( $row );
		if ( '' === $target ) {
			return '';
		}
		$flags[] = 'R=' . $row['status_code'];
		if ( 'ignore' === $row['query_mode'] ) {
			$flags[] = 'QSD';
		}
		return 'RewriteRule ' . self::pattern( $row, true ) . ' ' . str_replace( ' ', '%20', $target ) . ' [' . implode( ',', $flags ) . ']';
	}

	/**
	 * One Nginx location.
	 *
	 * @param array<string,mixed> $row Redirect.
	 */
	private static function nginx( array $row ): string {
		$operator = $row['ignore_case'] ? '~*' : '~';
		$location = 'location ' . $operator . ' "' . str_replace( '"', '\"', self::pattern( $row, false ) ) . '"';
		if ( in_array( $row['status_code'], Redirect_Store::NO_TARGET, true ) ) {
			return $location . ' { return ' . $row['status_code'] . '; }';
		}
		$target = self::target( $row );
		if ( '' === $target ) {
			return '';
		}
		$args = 'pass' === $row['query_mode'] ? '$is_args$args' : '';
		return $location . ' { return ' . $row['status_code'] . ' "' . str_replace( '"', '%22', $target ) . $args . '"; }';
	}
}
