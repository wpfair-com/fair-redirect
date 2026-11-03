<?php
/**
 * PHPUnit bootstrap: the WordPress test suite with this plugin loaded.
 *
 * @package Fair\Boilerplate
 */

// The plugin registers its pages from the build; without it there is nothing to test.
if ( ! file_exists( dirname( __DIR__, 2 ) . '/build/build.php' ) ) {
	fwrite( STDERR, "Build the plugin first: pnpm build\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- WordPress is not loaded yet.
	exit( 1 );
}

// Composer loads the PHPUnit Polyfills and sets WP_PHPUNIT__DIR (wp-phpunit/wp-phpunit).
require dirname( __DIR__, 2 ) . '/vendor/autoload.php';
putenv( 'WP_PHPUNIT__TESTS_CONFIG=' . __DIR__ . '/wp-tests-config.php' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- how wp-phpunit finds its config.

require getenv( 'WP_PHPUNIT__DIR' ) . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () {
		require dirname( __DIR__, 2 ) . '/fair-boilerplate.php';
	}
);

require getenv( 'WP_PHPUNIT__DIR' ) . '/includes/bootstrap.php';
