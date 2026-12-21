<?php
/**
 * The parts of WP-CLI the WP-CLI command uses, for PHPUnit, where WP-CLI is not loaded. Output is
 * collected in WP_CLI::$out; error() throws like WP-CLI's halt.
 *
 * @package Wpfair\Redirect
 */

// phpcs:disable WordPress.Files.FileName, WordPress.NamingConventions.PrefixAllGlobals, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing -- test double of a WP-CLI class.

/**
 * Stand-in for WP_CLI.
 */
class WP_CLI {
	public static array $out = array();

	public static function line( string $text ): void {
		self::$out[] = $text;
	}

	public static function log( string $text ): void {
		self::$out[] = $text;
	}

	public static function success( string $text ): void {
		self::$out[] = "Success: $text";
	}

	public static function warning( string $text ): void {
		self::$out[] = "Warning: $text";
	}

	public static function error( string $text ): void {
		throw new RuntimeException( $text ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test double.
	}
}

require_once __DIR__ . '/wp-cli-utils-stub.php';
