<?php
/**
 * Rotation of short links (#64): one short link, several targets, chosen at random by weight or in turn.
 * No cookie and no visitor data: every hit is chosen anew. The choice happens in the Redirector, not in
 * the Matcher, so the URL tester and the Check stay deterministic.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect;

defined( 'ABSPATH' ) || exit;

/**
 * Sanitizing, choosing a target and counting hits per target.
 */
class Rotation {

	/** Further targets at most, besides the short link's own target. */
	const MAX_TARGETS = 9;

	/** Highest weight of a target. */
	const MAX_WEIGHT = 1000;

	/** Slot of the counter that "in turn" advances; targets use 0 (own target) to MAX_TARGETS. */
	const TURN = 999;

	/**
	 * The stored form, or null for no rotation: mode random or turn, the weight of the own target, and the
	 * further targets with URL and weight. Empty URLs are kept, so validation can name them.
	 *
	 * @param mixed $value Input or decoded column.
	 * @return array{mode: string, weight: int, targets: array<int,array{url: string, weight: int}>}|null
	 */
	public static function sanitize( $value ): ?array {
		if ( ! is_array( $value ) || empty( $value['targets'] ) || ! is_array( $value['targets'] ) ) {
			return null;
		}
		$weight  = static fn( $raw ): int => min( self::MAX_WEIGHT, max( 1, (int) ( $raw ?? 100 ) ) );
		$targets = array();
		foreach ( array_slice( array_values( $value['targets'] ), 0, self::MAX_TARGETS ) as $target ) {
			$targets[] = array(
				'url'    => Redirect_Store::clean_target( (string) ( is_array( $target ) ? ( $target['url'] ?? '' ) : '' ) ),
				'weight' => $weight( is_array( $target ) ? ( $target['weight'] ?? 100 ) : 100 ),
			);
		}
		return array(
			'mode'    => 'turn' === ( $value['mode'] ?? '' ) ? 'turn' : 'random',
			'weight'  => $weight( $value['weight'] ?? 100 ),
			'targets' => $targets,
		);
	}

	/**
	 * Every target of a rotating redirect with its weight; slot 0 is its own target.
	 *
	 * @param array<string,mixed> $row Redirect with rotation.
	 * @return array<int,array{url: string, weight: int}>
	 */
	public static function targets( array $row ): array {
		$rotation = $row['rotation'];
		return array_merge(
			array(
				array(
					'url'    => (string) $row['target'],
					'weight' => (int) $rotation['weight'],
				),
			),
			$rotation['targets']
		);
	}

	/**
	 * The target URLs of a redirect in slot order, or an empty list without rotation.
	 *
	 * @param array<string,mixed> $row Redirect.
	 * @return string[]
	 */
	public static function urls( array $row ): array {
		return empty( $row['rotation'] ) ? array() : array_column( self::targets( $row ), 'url' );
	}

	/**
	 * Forgets the hits per target of a redirect, for example when its targets changed. The counter of
	 * "in turn" stays, it only orders the next hits.
	 *
	 * @param int $id Redirect ID.
	 */
	public static function forget( int $id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE redirect_id = %d AND slot < %d', wpfair_redirect_tables()['rotation'], $id, self::TURN ) );
	}

	/**
	 * Chooses the target of one hit. Counting it is up to the statistics (Stats::record()), so a hit that
	 * a filter cancels, or any hit while statistics are off, is not counted.
	 *
	 * @param array<string,mixed> $row Redirect with rotation.
	 * @return array{slot: int, url: string}
	 */
	public static function pick( array $row ): array {
		$targets = self::targets( $row );
		if ( 'turn' === $row['rotation']['mode'] ) {
			$slot = ( self::next( (int) $row['id'] ) - 1 ) % count( $targets );
		} else {
			$draw = wp_rand( 1, (int) array_sum( array_column( $targets, 'weight' ) ) );
			$slot = 0;
			foreach ( $targets as $slot => $target ) {
				$draw -= $target['weight'];
				if ( $draw <= 0 ) {
					break;
				}
			}
		}
		return array(
			'slot' => $slot,
			'url'  => Path::absolute( $targets[ $slot ]['url'] ),
		);
	}

	/**
	 * Hits per target, in the order of targets().
	 *
	 * @param array<string,mixed> $row Redirect with rotation.
	 * @return array<int,array{url: string, weight: int, hits: int}>
	 */
	public static function hits( array $row ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, admin only.
		$counts = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT slot, hits FROM %i WHERE redirect_id = %d AND slot < %d', wpfair_redirect_tables()['rotation'], (int) $row['id'], self::TURN ), OBJECT_K );
		$result = array();
		foreach ( self::targets( $row ) as $slot => $target ) {
			$result[] = $target + array( 'hits' => isset( $counts[ $slot ] ) ? (int) $counts[ $slot ]->hits : 0 );
		}
		return $result;
	}

	/**
	 * The next number of the "in turn" counter, atomic under parallel requests: LAST_INSERT_ID() carries
	 * the new value of the row this statement changed.
	 *
	 * @param int $id Redirect ID.
	 */
	private static function next( int $id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, one atomic write.
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (redirect_id, slot, hits) VALUES (%d, %d, 1) ON DUPLICATE KEY UPDATE hits = LAST_INSERT_ID(hits + 1)', wpfair_redirect_tables()['rotation'], $id, self::TURN ) );
		// A new row sets no LAST_INSERT_ID(); it is the first hit.
		return max( 1, (int) $wpdb->insert_id );
	}

	/**
	 * Counts a hit of one target.
	 *
	 * @param int $id   Redirect ID.
	 * @param int $slot Target.
	 */
	public static function count( int $id, int $slot ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, one write per hit.
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (redirect_id, slot, hits) VALUES (%d, %d, 1) ON DUPLICATE KEY UPDATE hits = hits + 1', wpfair_redirect_tables()['rotation'], $id, $slot ) );
	}
}
