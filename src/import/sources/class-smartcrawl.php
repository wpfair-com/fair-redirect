<?php
/**
 * Import from SmartCrawl (#36): table `smartcrawl_redirects`, plain paths and MySQL/PCRE patterns matched
 * against the full URL. See docs/IMPORT-SOURCES.md, section smartcrawl-seo.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;
use Wpfair\Redirect\Path;

defined( 'ABSPATH' ) || exit;

/**
 * SmartCrawl by WPMU DEV.
 */
class Smartcrawl extends Source {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'smartcrawl';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'SmartCrawl';
	}

	/**
	 * Number of redirects.
	 */
	public function detect(): int {
		return $this->count_rows( $this->table( 'smartcrawl_redirects' ) );
	}

	/**
	 * Redirects in the order they were created.
	 *
	 * @param int $offset Rows to skip.
	 * @param int $limit  Rows at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read( int $offset, int $limit ): array {
		return array_map( array( $this, 'map' ), $this->rows( $this->table( 'smartcrawl_redirects' ), $offset, $limit ) );
	}

	/**
	 * One row in our form.
	 *
	 * @param array<string,mixed> $row Row.
	 * @return array<string,mixed>
	 */
	public function map( array $row ): array {
		$source = $this->text( $row['source'] );
		$code   = (int) $row['type'];
		if ( 0 === $code ) {
			return $this->skip( $source, __( 'This redirect has no status code, so SmartCrawl never sent it.', 'wpfair-redirect' ) );
		}
		if ( ! in_array( $code, array( 301, 302, 303, 307, 308, 410, 451 ), true ) ) {
			return $this->skip(
				$source,
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'The status code %d is not supported. Create the redirect with 301, 302, 307, 308, 410 or 451.', 'wpfair-redirect' ),
					$code
				)
			);
		}

		// SmartCrawl lowercases paths, drops the trailing slash and compares all query arguments.
		$item  = array(
			'source'       => $source,
			'status_code'  => $code,
			'note'         => $this->text( $row['title'] ?? '' ),
			'ignore_case'  => true,
			'ignore_slash' => true,
			'query_mode'   => 'exact',
		);
		$regex = 'regex' === $row['path'] || in_array( 'regex', explode( '|', (string) $row['options'] ), true );
		if ( $regex ) {
			$pattern = $this->path_regex( $source );
			// Both MySQL RLIKE and preg_match have to match in SmartCrawl, so the stricter case-sensitive one decides.
			if ( ! $this->regex_ok( $pattern, false ) ) {
				return $this->skip( $source, __( 'This regular expression does not work in wpfair Redirect. Create the redirect again with the match type Regex or Wildcard.', 'wpfair-redirect' ) );
			}
			$item = array(
				'source'      => $pattern,
				'match_type'  => 'regex',
				'ignore_case' => false,
				'query_mode'  => 'ignore',
			) + $item;
		}

		$destination = json_decode( (string) $row['destination'], true );
		if ( is_array( $destination ) && ! empty( $destination['id'] ) ) {
			$item['target_type'] = 'post';
			$item['target_id']   = (int) $destination['id'];
		} else {
			$item['target'] = $this->text( $row['destination'] );
		}

		// Country rules need SmartCrawl's MaxMind licence; the main target stays for every visitor.
		$rules = json_decode( (string) ( $row['rules'] ?? '' ), true );
		if ( is_array( $rules ) && $rules ) {
			$skip = $this->skip( $source, __( 'The country rules of this redirect are not imported. Visitors from every country now go to its main target.', 'wpfair-redirect' ) );
			if ( empty( $item['target'] ) && empty( $item['target_id'] ) && ! in_array( $code, array( 410, 451 ), true ) ) {
				return $skip;
			}
			return array( 'many' => array( $item, $skip ) );
		}
		return $item;
	}

	/**
	 * A SmartCrawl pattern, matched as `^pattern$` against the full URL, as a pattern for the path: the
	 * scheme and host at its start and the path of a site in a subfolder are removed, the anchors added.
	 *
	 * @param string $pattern Stored pattern.
	 */
	private function path_regex( string $pattern ): string {
		$pattern = (string) preg_replace( '/^\^/', '', $pattern );
		if ( preg_match( '/(?<!\\\\)\$$/', $pattern ) ) {
			$pattern = substr( $pattern, 0, -1 );
		}
		// "https?://example\.com/…": everything up to the first single slash, escaped or not.
		$pattern = (string) preg_replace( '#^[a-z()|?\\\\:]*(?:\\\\?/){2}[^/]*?(?=\\\\?/)#i', '', $pattern, 1 );
		$pattern = (string) preg_replace( '#^\\\\/#', '/', $pattern );
		$home    = Path::home_path();
		if ( '' !== $home ) {
			foreach ( array( $home, str_replace( '/', '\\/', $home ) ) as $prefix ) {
				if ( str_starts_with( $pattern, $prefix . '/' ) || str_starts_with( $pattern, $prefix . '\\/' ) ) {
					$pattern = (string) preg_replace( '#^\\\\?/#', '/', substr( $pattern, strlen( $prefix ) ) );
					break;
				}
			}
		}
		return '^' . $pattern . '$';
	}
}
