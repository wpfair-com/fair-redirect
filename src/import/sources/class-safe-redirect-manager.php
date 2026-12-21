<?php
/**
 * Import from Safe Redirect Manager (#23): post type `redirect_rule` with `_redirect_rule_*` meta. See
 * docs/IMPORT-SOURCES.md, section Safe Redirect Manager.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;

defined( 'ABSPATH' ) || exit;

/**
 * Safe Redirect Manager by 10up.
 */
class Safe_Redirect_Manager extends Source {

	const STATUSES = array( 'publish', 'draft', 'pending', 'future' );

	/**
	 * ID.
	 */
	public function id(): string {
		return 'safe-redirect-manager';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'Safe Redirect Manager';
	}

	/**
	 * Number of redirects.
	 */
	public function detect(): int {
		return $this->count_posts( 'redirect_rule', self::STATUSES );
	}

	/**
	 * Redirects; drafts come in disabled.
	 *
	 * @param int $offset Rows to skip.
	 * @param int $limit  Rows at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read( int $offset, int $limit ): array {
		return array_map( array( $this, 'map' ), $this->posts( 'redirect_rule', self::STATUSES, $offset, $limit ) );
	}

	/**
	 * One rule in our form.
	 *
	 * @param array{post: array<string,mixed>, meta: array<string,string>} $rule Post and meta.
	 * @return array<string,mixed>
	 */
	public function map( array $rule ): array {
		$meta  = $rule['meta'];
		$from  = $this->text( $meta['_redirect_rule_from'] ?? '' );
		$to    = $this->text( $meta['_redirect_rule_to'] ?? '' );
		$code  = (int) ( $meta['_redirect_rule_status_code'] ?? 302 );
		$regex = ! empty( $meta['_redirect_rule_from_regex'] );
		$item  = array(
			'source'       => $from,
			'target'       => $to,
			'ignore_case'  => true,
			'ignore_slash' => true,
			'enabled'      => 'publish' === $rule['post']['post_status'],
			'note'         => $this->text( $meta['_redirect_rule_notes'] ?? '' ),
			'position'     => (int) $rule['post']['menu_order'],
		);
		if ( in_array( $code, array( 403, 404 ), true ) ) {
			return $this->skip( $from, __( 'The status codes 403 and 404 are not redirects and are not imported.', 'wpfair-redirect' ) );
		}
		$item['status_code'] = in_array( $code, array( 301, 302, 303, 307, 308, 410 ), true ) ? $code : 302;

		if ( $regex ) {
			return array(
				'source'     => untrailingslashit( $from ),
				'match_type' => 'regex',
			) + $item;
		}
		// Only a trailing * is a wildcard in Safe Redirect Manager; the rest of the URL replaces a trailing * of the target.
		if ( str_ends_with( $from, '*' ) ) {
			$item['match_type'] = 'wildcard';
			return $item;
		}
		// A source with a query must match it; without one, the query is passed on to the target.
		$item['query_mode'] = str_contains( $from, '?' ) ? 'exact' : 'pass';
		return $item;
	}
}
