<?php
/**
 * Stand-in for WP_CLI\Utils\format_items(): one JSON line with the chosen fields.
 *
 * @package Wpfair\Redirect
 */

namespace WP_CLI\Utils; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- test double of a WP-CLI function.

/**
 * Collects the items as JSON.
 *
 * @param string   $format Output format.
 * @param array[]  $items  Rows.
 * @param string[] $fields Fields.
 */
function format_items( string $format, array $items, array $fields ): void {
	$rows           = array_map( static fn( $item ) => array_intersect_key( $item, array_flip( $fields ) ), $items );
	\WP_CLI::$out[] = $format . ' ' . wp_json_encode( $rows );
}
