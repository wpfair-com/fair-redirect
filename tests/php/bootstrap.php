<?php
/**
 * PHPUnit bootstrap: the WordPress test suite with this plugin loaded.
 *
 * @package Wpfair\Redirect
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
		require dirname( __DIR__, 2 ) . '/wpfair-redirect.php';
	}
);

require getenv( 'WP_PHPUNIT__DIR' ) . '/includes/bootstrap.php';

// Rows a failed run left behind would leak into the next one: the tables are real, not temporary.
foreach ( wpfair_redirect_tables() as $wpfair_redirect_table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- clean start of the test run.
	$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( 'TRUNCATE TABLE %i', $wpfair_redirect_table ) );
}
delete_option( 'wpfair_redirect_patterns' );

/**
 * Forgets which tables of other plugins the importers found, for tests that create such tables. A test
 * helper, so the release ZIP carries no method only tests call (#195).
 */
function wpfair_redirect_forget_import_tables(): void {
	( new ReflectionProperty( Wpfair\Redirect\Import\Source::class, 'tables' ) )->setValue( null, array() );
}
