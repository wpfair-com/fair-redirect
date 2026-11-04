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
		return __( 'Click logs are not imported; the counters of the imported links start at 0. A click limit becomes a hit limit for the clicks the link had left; Pretty Links counts unique visitors, Fair Redirect counts hits.', 'fair-redirect' );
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
		$rows      = $this->rows( $this->table( 'prli_links' ), $offset, $limit, self::WHERE, array( 0 ) );
		$ids       = array_map( 'intval', array_column( $rows, 'id' ) );
		$metas     = $this->expiry( $ids );
		$rotations = $this->rotations( $ids );
		return array_map(
			function ( array $row ) use ( $metas, $rotations ): array {
				$id   = (int) ( $row['id'] ?? 0 );
				$item = $this->map( $row, $metas[ $id ] ?? array() );
				return ! isset( $item['skip'] ) && isset( $rotations[ $id ] ) ? $item + $this->rotation( $metas[ $id ] ?? array(), $rotations[ $id ] ) : $item;
			},
			$rows
		);
	}

	/**
	 * Expiry settings of Pretty Links Pro per link, from `prli_link_metas`.
	 *
	 * @param int[] $ids Link IDs.
	 * @return array<int,array<string,string>> Link ID => meta key => value.
	 */
	private function expiry( array $ids ): array {
		global $wpdb;
		$table = $this->table( 'prli_link_metas' );
		if ( ! $ids || ! $this->table_exists( $table ) ) {
			return array();
		}
		$keys = array( 'enable_expire', 'expire_type', 'expire_date', 'expire_clicks', 'enable_expired_url', 'expired_url', 'prli_dynamic_redirection', 'prli-target-url-weight', 'rotation_mode' );
		$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$kin  = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- reads another plugin's table for one batch; $in and $kin hold placeholders only.
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT link_id, meta_key, meta_value FROM %i WHERE link_id IN ($in) AND meta_key IN ($kin)", array_merge( array( $table ), $ids, $keys ) ), ARRAY_A );
		$metas = array();
		foreach ( $rows as $row ) {
			$metas[ (int) $row['link_id'] ][ (string) $row['meta_key'] ] = (string) $row['meta_value'];
		}
		return $metas;
	}

	/**
	 * Further target URLs of Pretty Links Pro rotations per link, from `prli_link_rotations`.
	 *
	 * @param int[] $ids Link IDs.
	 * @return array<int,array<int,array{url: string, weight: int}>> Link ID => targets in their order.
	 */
	private function rotations( array $ids ): array {
		global $wpdb;
		$table = $this->table( 'prli_link_rotations' );
		if ( ! $ids || ! $this->table_exists( $table ) ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- reads another plugin's table for one batch; $in holds placeholders only.
		$rows    = (array) $wpdb->get_results( $wpdb->prepare( "SELECT link_id, url, weight FROM %i WHERE link_id IN ($in) AND url <> '' ORDER BY link_id, position, id", array_merge( array( $table ), $ids ) ), ARRAY_A );
		$targets = array();
		foreach ( $rows as $row ) {
			$targets[ (int) $row['link_id'] ][] = array(
				'url'    => $this->text( $row['url'] ),
				'weight' => (int) $row['weight'],
			);
		}
		return $targets;
	}

	/**
	 * A Pretty Links rotation in our form. It applies when the link's mode is "rotate", or unset with
	 * rotations present (as in Pretty Links 3). Weights below 1 become 1; "sequential" is "in turn".
	 *
	 * @param array<string,string>                       $meta    Link meta.
	 * @param array<int,array{url: string, weight: int}> $targets Further targets.
	 * @return array<string,mixed>
	 */
	private function rotation( array $meta, array $targets ): array {
		$mode = (string) ( $meta['prli_dynamic_redirection'] ?? '' );
		if ( ! in_array( $mode, array( '', 'rotate' ), true ) ) {
			return array();
		}
		return array(
			'rotation' => array(
				'mode'    => 'sequential' === ( $meta['rotation_mode'] ?? '' ) ? 'turn' : 'random',
				'weight'  => max( 1, (int) ( $meta['prli-target-url-weight'] ?? 100 ) ),
				'targets' => array_map(
					static fn( array $target ): array => array(
						'url'    => $target['url'],
						'weight' => max( 1, $target['weight'] ),
					),
					$targets
				),
			),
		);
	}

	/**
	 * One link in our form.
	 *
	 * @param array<string,mixed>  $row  Row of `prli_links`.
	 * @param array<string,string> $meta Expiry settings of the link (Pro).
	 * @return array<string,mixed>
	 */
	public function map( array $row, array $meta = array() ): array {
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
		) + $this->end( $row, $meta );
	}

	/**
	 * The end of a link with Pretty Links Pro expiry: the date (site time) becomes the end date in UTC, a
	 * click limit becomes a hit limit for the clicks it had left, and the URL for expired links the fallback.
	 * A link whose clicks are used up ends now. Expired links without a URL show a 404 there, as here.
	 *
	 * @param array<string,mixed>  $row  Row of `prli_links`.
	 * @param array<string,string> $meta Expiry settings.
	 * @return array<string,mixed>
	 */
	private function end( array $row, array $meta ): array {
		if ( '1' !== ( $meta['enable_expire'] ?? '' ) ) {
			return array();
		}
		$end = array();
		if ( 'clicks' === ( $meta['expire_type'] ?? 'date' ) ) {
			$limit = (int) ( $meta['expire_clicks'] ?? 0 );
			if ( $limit <= 0 ) {
				return array();
			}
			$left = $limit - (int) ( $row['uniques'] ?? 0 );
			if ( $left > 0 ) {
				$end['max_hits'] = $left;
			} else {
				$end['ends_at'] = current_time( 'mysql', true );
			}
		} elseif ( preg_match( '/^\d{4}-\d{2}-\d{2}/', (string) ( $meta['expire_date'] ?? '' ) ) ) {
			$end['ends_at'] = get_gmt_from_date( (string) $meta['expire_date'] );
		} else {
			return array();
		}
		if ( '1' === ( $meta['enable_expired_url'] ?? '' ) && '' !== trim( (string) ( $meta['expired_url'] ?? '' ) ) ) {
			$end['fallback'] = $this->text( $meta['expired_url'] );
		}
		return $end;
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
