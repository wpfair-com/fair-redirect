<?php
/**
 * Import from Pretty Links (#27): table `prli_links`, one short link per row; trashed links
 * (`deleted_at`) and pay links (`prettypay_link`) are left out. See docs/IMPORT-SOURCES.md, section
 * pretty-link.
 *
 * @package Fair\Redirect
 */

namespace Fair\Redirect\Import\Sources;

use Fair\Redirect\Import\Source;

defined( 'ABSPATH' ) || exit;

/**
 * Pretty Links by Caseproof.
 */
class Pretty_Link extends Source {

	/** Live links that are not pay links. */
	const WHERE = 'deleted_at IS NULL AND prettypay_link = %d';

	/** Pro types that still send the visitor to the target: a frame, a meta refresh or JavaScript. */
	const FRAMED = array( 'cloak', 'prettybar', 'metarefresh', 'javascript' );

	/**
	 * ID.
	 */
	public function id(): string {
		return 'pretty-link';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'Pretty Links';
	}

	/**
	 * What is not imported.
	 */
	public function notes(): string {
		return __( 'Click logs are not imported; the counters of the imported links start at 0.', 'fair-redirect' );
	}

	/**
	 * Number of live links.
	 */
	public function detect(): int {
		return $this->count_rows( $this->table( 'prli_links' ), self::WHERE, array( 0 ) );
	}

	/**
	 * Live links.
	 *
	 * @param int $offset Rows to skip.
	 * @param int $limit  Rows at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read( int $offset, int $limit ): array {
		return array_map( array( $this, 'map' ), $this->rows( $this->table( 'prli_links' ), $offset, $limit, self::WHERE, array( 0 ) ) );
	}

	/**
	 * One link in our form.
	 *
	 * @param array<string,mixed> $row Row of `prli_links`.
	 * @return array<string,mixed>
	 */
	public function map( array $row ): array {
		// The slug is the whole path below the home URL without a leading slash, e.g. `go/abcd`.
		$source = '/' . trim( $this->text( $row['slug'] ?? '' ), '/' );
		$type   = strtolower( trim( (string) ( $row['redirect_type'] ?? '' ) ) );
		if ( 'pixel' === $type ) {
			return $this->skip( $source, __( 'Pixel links only count a visit and send nobody to a target, so there is nothing to redirect. They are not imported.', 'fair-redirect' ) );
		}
		$forwarding = (string) ( $row['param_forwarding'] ?? '' );
		return array(
			'source'       => $source,
			'target'       => $this->text( $row['url'] ?? '' ),
			'kind'         => 'short',
			'status_code'  => $this->code( $type ),
			'nofollow'     => (bool) (int) ( $row['nofollow'] ?? 0 ),
			// Pretty Links compares the slug in SQL (case-insensitive collation) and trims slashes.
			'ignore_case'  => true,
			'ignore_slash' => true,
			'query_mode'   => in_array( $forwarding, array( '', '0', 'off' ), true ) ? 'ignore' : 'pass',
			'note'         => trim( $this->text( $row['name'] ?? '' ) . "\n" . $this->text( $row['description'] ?? '' ) ),
		);
	}

	/**
	 * Status code of a redirect type. Cloaked, Pretty Bar, meta refresh and JavaScript links end at the
	 * target too and become 307; unknown values get 302 like in Pretty Links itself.
	 *
	 * @param string $type Stored redirect type.
	 */
	private function code( string $type ): int {
		if ( in_array( $type, array( '301', '302', '307', '308' ), true ) ) {
			return (int) $type;
		}
		return in_array( $type, self::FRAMED, true ) ? 307 : 302;
	}
}
