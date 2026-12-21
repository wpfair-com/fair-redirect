<?php
/**
 * Import from Simple 301 Redirects (#24): option `301_redirects` (source => target), wildcards only when
 * the option `301_redirects_wildcard` is 'true'. See docs/IMPORT-SOURCES.md, section Simple 301 Redirects.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;

defined( 'ABSPATH' ) || exit;

/**
 * Simple 301 Redirects by WPDeveloper.
 */
class Simple_301_Redirects extends Source {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'simple-301-redirects';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'Simple 301 Redirects';
	}

	/**
	 * Number of redirects.
	 */
	public function detect(): int {
		return count( $this->option_array( '301_redirects' ) );
	}

	/**
	 * Redirects in the order of the option.
	 *
	 * @param int $offset Entries to skip.
	 * @param int $limit  Entries at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read( int $offset, int $limit ): array {
		$wildcards = 'true' === get_option( '301_redirects_wildcard' );
		$items     = array();
		foreach ( array_slice( $this->option_array( '301_redirects' ), $offset, $limit, true ) as $from => $to ) {
			$from = $this->text( (string) $from );
			$item = array(
				'source'       => $from,
				'target'       => $this->text( (string) $to ),
				'status_code'  => 301,
				'ignore_case'  => false,
				'ignore_slash' => true,
				'query_mode'   => 'ignore',
			);
			if ( str_contains( $from, '*' ) ) {
				if ( ! $wildcards ) {
					$items[] = $this->skip( $from, __( 'Wildcards were turned off in Simple 301 Redirects, so this rule never matched.', 'wpfair-redirect' ) );
					continue;
				}
				$item['match_type'] = 'wildcard';
			}
			$items[] = $item;
		}
		return $items;
	}
}
