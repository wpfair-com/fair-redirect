<?php
/**
 * Import from Pretty Links (#27): table `prli_links`, one short link per row; trashed links
 * (`deleted_at`) and pay links (`prettypay_link`) are left out. The click log `prli_clicks` comes along as
 * daily statistics of the imported links (#207). See docs/IMPORT-SOURCES.md, section pretty-link.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;
use Wpfair\Redirect\Stats;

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
		return __( 'The clicks Pretty Links logged come along as statistics, for as many days as wpfair Redirect keeps statistics. A click limit becomes a hit limit for the clicks the link had left; Pretty Links counts unique visitors, wpfair Redirect counts hits.', 'wpfair-redirect' );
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

	/** User agents read per link, the busiest first; the clicks of the others count as an unknown device. */
	const AGENTS = 1000;

	/** Referrers read per link, the busiest first; the clicks of the others count as an "other" page. */
	const REFERRERS = 1000;

	/**
	 * Clicks of the click log each new item brings along: the days the statistics keep, while they are on.
	 *
	 * @param array<int,array<string,mixed>> $items Items as read() returned them.
	 * @return array<int,int>|\WP_Error Item key => clicks; a failed read.
	 */
	public function hits( array $items ) {
		$links = $this->links( $items );
		if ( is_wp_error( $links ) || ! $links ) {
			return $links;
		}
		$rows = $this->clicks( 'link_id, COUNT(*) AS hits', 'link_id', 'link_id', array_keys( $links ) );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		$counts = array();
		foreach ( $rows as $row ) {
			foreach ( $links[ (int) $row['link_id'] ] as $key ) {
				$counts[ $key ] = (int) $row['hits'];
			}
		}
		return $counts;
	}

	/**
	 * Whether the click log comes along: statistics on and `prli_clicks` there.
	 *
	 * @return bool|\WP_Error A failed check of the table.
	 */
	public function keeps_history() {
		return wpfair_redirect_get_settings()['stats'] ? $this->table_check( $this->table( 'prli_clicks' ) ) : false;
	}

	/**
	 * The link whose click log comes along with a created redirect.
	 *
	 * @param array<int,array<string,mixed>> $created Redirect ID => item.
	 * @return array<int,int>|\WP_Error Redirect ID => link ID; a failed read.
	 */
	public function history_links( array $created ) {
		$links = $this->links( $created );
		if ( is_wp_error( $links ) ) {
			return $links;
		}
		$found = array();
		foreach ( $links as $link => $ids ) {
			foreach ( $ids as $id ) {
				$found[ (int) $id ] = (int) $link;
			}
		}
		return $found;
	}

	/**
	 * The click log of one link, counted in SQL over the index (link_id, created_at), each query bounded: per
	 * day (at most the days the statistics keep), per day and country (two letters), the AGENTS busiest user
	 * agents and the REFERRERS busiest referrers per day, and the total. IP address, visitor ID, user and
	 * the requested URL are never read.
	 *
	 * @param int $link Link ID.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function history( int $link ) {
		$days = $this->clicks( "DATE(created_at) AS day, COUNT(*) AS hits, SUM(robot > 0) AS robots, SUM(referer <> '') AS referred", 'day', 'day', array( $link ) );
		if ( is_wp_error( $days ) ) {
			return $days;
		}
		$agents    = $this->clicks( 'DATE(created_at) AS day, browser AS agent, robot > 0 AS robot, COUNT(*) AS hits', 'day, browser, robot > 0', 'hits DESC, day, agent', array( $link ), true, '', self::AGENTS );
		$countries = is_wp_error( $agents ) ? $agents : $this->clicks( 'DATE(created_at) AS day, country, COUNT(*) AS hits', 'day, country', 'day, country', array( $link ) );
		$referrers = is_wp_error( $countries ) ? $countries : $this->clicks( 'DATE(created_at) AS day, referer AS referrer, COUNT(*) AS hits', 'day, referer', 'hits DESC, day, referrer', array( $link ), true, "AND referer <> ''", self::REFERRERS );
		$total     = is_wp_error( $referrers ) ? $referrers : $this->clicks( 'COUNT(*) AS hits, MAX(created_at) AS last', 'link_id', 'link_id', array( $link ), false );
		if ( is_wp_error( $total ) ) {
			return $total;
		}
		return array(
			'days'      => array_column( $days, null, 'day' ),
			'agents'    => $agents,
			'countries' => $countries,
			'referrers' => $referrers,
			'total'     => (int) ( $total[0]['hits'] ?? 0 ),
			'last'      => (string) ( $total[0]['last'] ?? '' ),
		);
	}

	/**
	 * The Pretty Links links of items, checked against `prli_links`: still live, no pay link, and the slug
	 * still the item's source, so an item sent back from the browser cannot bring the clicks of another or
	 * a trashed link. Empty while the statistics are off or there is no click log.
	 *
	 * @param array<int,array<string,mixed>> $items Key => item with `link_id`.
	 * @return array<int,int[]>|\WP_Error Link ID => keys of its items; a failed read.
	 */
	private function links( array $items ) {
		global $wpdb;
		$keeps = $this->keeps_history();
		if ( true !== $keeps ) {
			return is_wp_error( $keeps ) ? $keeps : array();
		}
		$wanted = array();
		foreach ( $items as $key => $item ) {
			$link = absint( $item['link_id'] ?? 0 );
			if ( $link && ! isset( $item['skip'] ) ) {
				$wanted[ $link ][ $key ] = (string) ( $item['source'] ?? '' );
			}
		}
		if ( ! $wanted ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $wanted ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- reads another plugin's table for one batch; $in holds placeholders only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, slug FROM %i WHERE id IN ($in) AND deleted_at IS NULL AND prettypay_link = %d", array_merge( array( $this->table( 'prli_links' ) ), array_keys( $wanted ), array( 0 ) ) ), ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return $this->read_failed();
		}
		$links = array();
		foreach ( $rows as $row ) {
			$slug = '/' . trim( $this->text( $row['slug'] ?? '' ), '/' );
			foreach ( $wanted[ (int) $row['id'] ] ?? array() as $key => $source ) {
				if ( $source === $slug ) {
					$links[ (int) $row['id'] ][] = $key;
				}
			}
		}
		return $links;
	}

	/**
	 * Counts of the click log of some links, grouped in SQL; the index (link_id, created_at) finds the rows.
	 *
	 * @param string $select Columns; fixed strings of this class.
	 * @param string $group  GROUP BY list; a fixed string of this class.
	 * @param string $order  ORDER BY list; a fixed string of this class.
	 * @param int[]  $ids    Link IDs.
	 * @param bool   $kept   Only the days the statistics keep.
	 * @param string $extra  A further fixed condition.
	 * @param int    $limit  Grouped rows at most; 0 for all.
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	private function clicks( string $select, string $group, string $order, array $ids, bool $kept = true, string $extra = '', int $limit = 0 ) {
		global $wpdb;
		$in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$since = $kept ? Stats::since() . ' 00:00:00' : '1000-01-01 00:00:00';
		$sql   = $wpdb->prepare( "SELECT $select FROM %i WHERE link_id IN ($in) AND created_at >= %s $extra GROUP BY $group ORDER BY $order", array_merge( array( $this->table( 'prli_clicks' ) ), $ids, array( $since ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $select, $group, $order and $extra are fixed strings of this class, $in holds placeholders only.
		if ( $limit ) {
			$sql .= $wpdb->prepare( ' LIMIT %d', $limit );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- reads another plugin's table; $sql is prepared above.
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		return '' !== $wpdb->last_error || ! is_array( $rows ) ? $this->read_failed() : $rows;
	}

	/**
	 * The error of a failed read of the click log.
	 */
	private function read_failed(): \WP_Error {
		return new \WP_Error( 'wpfair_redirect_history', __( 'The click log of Pretty Links could not be read, so the link was not imported. Start the import again; links imported before stay.', 'wpfair-redirect' ), array( 'status' => 500 ) );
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
			return $this->skip( $source, __( 'Pixel links only count a visit and send nobody to a target, so there is nothing to redirect. They are not imported.', 'wpfair-redirect' ) );
		}
		$forwarding = (string) ( $row['param_forwarding'] ?? '' );
		return array(
			'source'       => $source,
			// The link whose click log comes along (#207); Redirect_Store ignores the key.
			'link_id'      => (int) ( $row['id'] ?? 0 ),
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
