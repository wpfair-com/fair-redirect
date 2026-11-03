<?php
/**
 * Import from Yoast SEO Premium (#20): option `wpseo-premium-redirects-base`, a list of arrays with
 * `origin`, `url`, `type` and `format`. Premium's code is not public; the format comes from the importers
 * of Rank Math and Redirection. See docs/IMPORT-SOURCES.md, section Yoast SEO Premium.
 *
 * @package Fair\Redirect
 */

namespace Fair\Redirect\Import\Sources;

use Fair\Redirect\Import\Source;
use Fair\Redirect\Redirect_Store;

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
	 * Name.
	 */
	public function label(): string {
		return 'Yoast SEO Premium';
	}

	/**
	 * Format not confirmed in Yoast's own code; the file method leaves the option empty.
	 */
	public function notes(): string {
		return __( 'Yoast SEO Premium does not document how it stores redirects, so check the dry run before you import. Redirects that Yoast wrote to .htaccess or an Nginx file are not in the database; check those files too.', 'fair-redirect' );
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
			return $this->skip( is_scalar( $entry ) ? (string) $entry : '', __( 'This entry could not be read. Create the redirect by hand.', 'fair-redirect' ) );
		}
		$origin = $this->text( $entry['origin'] ?? '' );
		$code   = (int) ( $entry['type'] ?? 301 );
		if ( ! in_array( $code, Redirect_Store::CODES, true ) ) {
			return $this->skip(
				$origin,
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'Status code %d is not supported. Create the redirect by hand with another code.', 'fair-redirect' ),
					$code
				)
			);
		}
		$item = array(
			'source'      => $origin,
			'target'      => $this->text( $entry['url'] ?? '' ),
			'status_code' => $code,
		);
		if ( 'regex' === ( $entry['format'] ?? 'plain' ) ) {
			// Plain origins have no leading slash; a regex anchored at the start gets one, so it matches our paths.
			list( $regex ) = $this->split_regex( $origin );
			$regex         = (string) preg_replace( '#^\^(?!/)#', '^/', $regex );
			if ( ! $this->regex_ok( $regex ) ) {
				return $this->skip( $origin, __( 'This regular expression does not work in Fair Redirect. Rewrite it and create the redirect by hand.', 'fair-redirect' ) );
			}
			return array(
				'source'     => $regex,
				'match_type' => 'regex',
			) + $item;
		}
		if ( str_contains( $origin, '?' ) ) {
			$item['query_mode'] = 'exact';
		}
		return $item;
	}
}
