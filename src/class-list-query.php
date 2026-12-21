<?php
/**
 * The list queries shared by the redirects and the 404 log: search, sort and paging over one of the plugin's tables.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect;

defined( 'ABSPATH' ) || exit;

/**
 * SELECT and COUNT for a list, from a WHERE clause with placeholders and its values.
 */
class List_Query {

	/**
	 * Rows of a list: sorted by an allowed column, then by ID in the same direction, one page or all.
	 *
	 * @param string                                $table    Table name.
	 * @param array{0: string, 1: array<int,mixed>} $where    WHERE clause with placeholders only, and its values.
	 * @param array<string,mixed>                   $args     orderby, order (asc, desc), page, per_page (0 = all).
	 * @param string[]                              $sortable Columns orderby may name.
	 * @param string                                $fallback Column when orderby is not one of them.
	 * @return array<int,array<string,mixed>>
	 */
	public static function rows( string $table, array $where, array $args, array $sortable, string $fallback ): array {
		global $wpdb;
		list( $clause, $values ) = $where;
		$orderby                 = in_array( $args['orderby'] ?? '', $sortable, true ) ? $args['orderby'] : $fallback;
		$order                   = 'asc' === strtolower( (string) ( $args['order'] ?? 'desc' ) ) ? 'ASC' : 'DESC';
		$per_page                = (int) ( $args['per_page'] ?? 0 );
		$limit                   = $per_page > 0 ? $wpdb->prepare( ' LIMIT %d OFFSET %d', $per_page, max( 0, ( (int) ( $args['page'] ?? 1 ) - 1 ) * $per_page ) ) : '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table; $clause holds placeholders only, $order is ASC or DESC, $limit is prepared.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE $clause ORDER BY %i $order, id $order", array_merge( array( $table ), $values, array( $orderby ) ) ) . $limit, ARRAY_A );
	}

	/**
	 * Number of rows of a list.
	 *
	 * @param string                                $table Table name.
	 * @param array{0: string, 1: array<int,mixed>} $where As rows().
	 */
	public static function count( string $table, array $where ): int {
		global $wpdb;
		list( $clause, $values ) = $where;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table; $clause holds placeholders only.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE $clause", array_merge( array( $table ), $values ) ) );
	}

	/**
	 * Search condition: the text anywhere in one of the columns.
	 *
	 * @param string[] $columns Columns to search, fixed names from the caller.
	 * @param string   $search  Text the user typed.
	 * @return array{0: string, 1: array<int,string>} Clause with placeholders, and its values.
	 */
	public static function search( array $columns, string $search ): array {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( $search ) . '%';
		return array(
			'(' . implode( ' OR ', array_map( static fn( string $column ): string => "$column LIKE %s", $columns ) ) . ')',
			array_fill( 0, count( $columns ), $like ),
		);
	}
}
