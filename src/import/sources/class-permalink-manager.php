<?php
/**
 * Import from Permalink Manager (#33): old URIs per post or term in the option
 * `permalink-manager-redirects`, external redirects in `permalink-manager-external-redirects`. Old URIs
 * become redirects to the post or term, so they follow later permalink changes. See
 * docs/IMPORT-SOURCES.md, section permalink-manager.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;

defined( 'ABSPATH' ) || exit;

/**
 * Permalink Manager by Maciej Bis.
 */
class Permalink_Manager extends Source {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'permalink-manager';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'Permalink Manager';
	}

	/**
	 * What is not imported.
	 */
	public function notes(): string {
		return __( 'Only redirects are imported, not the custom permalinks: when Permalink Manager is deactivated, posts and terms get their WordPress permalinks back.', 'wpfair-redirect' );
	}

	/**
	 * Number of old URIs and external redirects.
	 */
	public function detect(): int {
		return count( $this->entries() );
	}

	/**
	 * Old URIs and external redirects, one item each.
	 *
	 * @param int $offset Entries to skip.
	 * @param int $limit  Entries at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read( int $offset, int $limit ): array {
		$settings = $this->option_array( 'permalink-manager' );
		$code     = (int) ( $settings['general']['redirect'] ?? 0 );
		// Redirect mode 0 turns all redirects of Permalink Manager off; the old URIs are imported anyway.
		$code = in_array( $code, array( 301, 302 ), true ) ? $code : 301;
		$uris = $this->option_array( 'permalink-manager-uris' );
		return array_map( fn( $entry ) => $this->map( $entry, $code, $uris ), array_slice( $this->entries(), $offset, $limit ) );
	}

	/**
	 * Both options as one flat list.
	 *
	 * @return array<int,array<string,string>>
	 */
	private function entries(): array {
		$entries = array();
		foreach ( $this->option_array( 'permalink-manager-redirects' ) as $element => $uris ) {
			foreach ( is_array( $uris ) ? $uris : array() as $uri ) {
				$entries[] = array(
					'element' => (string) $element,
					'uri'     => (string) $uri,
				);
			}
		}
		foreach ( $this->option_array( 'permalink-manager-external-redirects' ) as $element => $url ) {
			if ( is_string( $url ) && '' !== trim( $url ) ) {
				$entries[] = array(
					'element' => (string) $element,
					'url'     => $url,
				);
			}
		}
		return $entries;
	}

	/**
	 * One entry in our form.
	 *
	 * @param array<string,string> $entry Element and old URI or external URL.
	 * @param int                  $code  Status code of the old-URI redirects.
	 * @param array<mixed>         $uris  Custom permalinks per element.
	 * @return array<string,mixed>
	 */
	public function map( array $entry, int $code, array $uris ): array {
		// Posts are keyed by ID, terms as `tax-<term_id>`.
		$element = $entry['element'];
		$is_term = str_starts_with( $element, 'tax-' );
		$id      = absint( $is_term ? substr( $element, 4 ) : $element );
		$exists  = $is_term ? $id && get_term( $id ) instanceof \WP_Term : $id && get_post( $id );

		if ( isset( $entry['uri'] ) ) {
			$source = '/' . trim( $this->text( $entry['uri'] ), '/' );
			if ( ! $exists ) {
				return $this->skip( $source, __( 'The post or term this old URL led to no longer exists. Create the redirect by hand if you still need it.', 'wpfair-redirect' ) );
			}
			return array(
				'source'       => $source,
				'target_type'  => $is_term ? 'term' : 'post',
				'target_id'    => $id,
				'status_code'  => $code,
				// Permalink Manager compares lowercase URIs without slashes and passes the query on.
				'ignore_case'  => true,
				'ignore_slash' => true,
				'query_mode'   => 'pass',
			);
		}

		// An external redirect sends the element's own URL elsewhere, always with 301.
		$target = $this->text( $entry['url'] );
		if ( ! $exists ) {
			return $this->skip( $target, __( 'The post or term of this external redirect no longer exists, so its URL is unknown. Create the redirect by hand if you still need it.', 'wpfair-redirect' ) );
		}
		if ( ! filter_var( $target, FILTER_VALIDATE_URL ) ) {
			return $this->skip( $target, __( 'The external URL is not valid, so Permalink Manager never redirected to it. Create the redirect by hand with a full URL.', 'wpfair-redirect' ) );
		}
		$custom = isset( $uris[ $element ] ) && is_string( $uris[ $element ] ) ? trim( $uris[ $element ], '/' ) : '';
		if ( '' !== $custom ) {
			$source = '/' . $custom;
		} else {
			$source = $is_term ? get_term_link( $id ) : get_permalink( $id );
		}
		if ( ! is_string( $source ) || '' === $source ) {
			return $this->skip( $target, __( 'The URL of the post or term could not be found. Create the redirect by hand if you still need it.', 'wpfair-redirect' ) );
		}
		return array(
			'source'       => $source,
			'target'       => $target,
			'status_code'  => 301,
			'ignore_case'  => true,
			'ignore_slash' => true,
			'query_mode'   => 'pass',
		);
	}
}
