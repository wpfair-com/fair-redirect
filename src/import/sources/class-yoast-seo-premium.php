<?php
/**
 * Import from Yoast SEO Premium (#20): option `wpseo-premium-redirects-base`, a list of arrays with
 * `origin`, `url`, `type` and `format`. Checked against Yoast SEO Premium 28.8 on a real site: the
 * imported redirects answer like Yoast's own, see docs/IMPORT-SOURCES.md, section Yoast SEO Premium.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;
use Wpfair\Redirect\Redirect_Store;

defined( 'ABSPATH' ) || exit;

/**
 * Yoast SEO Premium; the free Yoast SEO has no redirects.
 */
class Yoast_Seo_Premium extends Source {

	const OPTION = 'wpseo-premium-redirects-base';

	/**
	 * ID.
	 */
	public function id(): string {
		return 'yoast-seo-premium';
	}

	/**
	 * Yoast's redirect manager.
	 */
	public function turn_off_url(): string {
		return admin_url( 'admin.php?page=wpseo_redirects' );
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'Yoast SEO Premium';
	}

	/**
	 * Yoast's file method (.htaccess or Nginx) keeps the redirects in the option too, but the web server
	 * answers before WordPress.
	 */
	public function notes(): string {
		return __( 'If Yoast wrote its redirects to .htaccess or an Nginx file, remove them there after the import; the web server answers before WordPress.', 'wpfair-redirect' );
	}

	/**
	 * Number of redirects.
	 */
	public function detect(): int {
		return count( $this->option_array( self::OPTION ) );
	}

	/**
	 * Redirects in the order of the option; its keys are ignored, like other importers do.
	 *
	 * @param int $offset Entries to skip.
	 * @param int $limit  Entries at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read( int $offset, int $limit ): array {
		return array_map( array( $this, 'map' ), array_slice( array_values( $this->option_array( self::OPTION ) ), $offset, $limit ) );
	}

	/**
	 * One entry in our form. Yoast stores no flags, groups, notes or disabled state, so our defaults apply.
	 *
	 * @param mixed $entry Entry of the option.
	 * @return array<string,mixed>
	 */
	public function map( $entry ): array {
		if ( ! is_array( $entry ) ) {
			return $this->skip( is_scalar( $entry ) ? (string) $entry : '', __( 'This entry could not be read. Create the redirect by hand.', 'wpfair-redirect' ) );
		}
		$origin = $this->text( $entry['origin'] ?? '' );
		$code   = (int) ( $entry['type'] ?? 301 );
		if ( ! in_array( $code, Redirect_Store::CODES, true ) ) {
			return $this->skip(
				$origin,
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'Status code %d is not supported. Create the redirect by hand with another code.', 'wpfair-redirect' ),
					$code
				)
			);
		}
		$item = array(
			'source'      => $origin,
			'target'      => self::target( $this->text( $entry['url'] ?? '' ) ),
			'status_code' => $code,
		);
		if ( 'regex' === ( $entry['format'] ?? 'plain' ) ) {
			// Yoast matches a regex, case-sensitive, against the request path relative to the home URL: with a
			// leading slash on a site at the root, without one in a subfolder (it trims the folder and the
			// slash). Our paths always start with a slash, so only in a subfolder does ^x become ^/x; a regex
			// that never matched in Yoast does not start to match here.
			list( $regex ) = $this->split_regex( $origin );
			if ( '' !== trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' ) ) {
				$regex = (string) preg_replace( '#^\^(?!/)#', '^/', $regex );
			}
			if ( ! $this->regex_ok( $regex, false ) ) {
				return $this->skip( $origin, __( 'This regular expression does not work in wpfair Redirect. Rewrite it and create the redirect by hand.', 'wpfair-redirect' ) );
			}
			return array(
				'source'      => $regex,
				'match_type'  => 'regex',
				'ignore_case' => false,
			) + $item;
		}
		if ( str_contains( $origin, '?' ) ) {
			$item['query_mode'] = 'exact';
		}
		return $item;
	}

	/**
	 * Target as Yoast sends it. Yoast stores relative targets without slashes ("about") and sends them
	 * below the home URL, with a trailing slash when the permalinks end in one and the target has no query,
	 * fragment or file extension. Taking them over as "/about" would cost a second redirect to "/about/".
	 * A target that ends in a capture ($1) stays without the slash.
	 *
	 * @param string $target Target of the option.
	 */
	public static function target( string $target ): string {
		if ( '' === $target || '' !== (string) wp_parse_url( $target, PHP_URL_SCHEME ) || str_starts_with( $target, '//' ) ) {
			return $target;
		}
		$target = '/' . ltrim( $target, '/' );
		$path   = (string) wp_parse_url( $target, PHP_URL_PATH );
		if ( '/' !== $target && str_ends_with( (string) get_option( 'permalink_structure' ), '/' ) && ! preg_match( '/[?#]/', $target ) && ! str_contains( basename( $path ), '.' )
			// A capture at the end may be a file name; Yoast decides after filling it in, we cannot.
			&& ! preg_match( '/\$\d+$/', $path ) ) {
			$target = trailingslashit( $target );
		}
		return $target;
	}
}
