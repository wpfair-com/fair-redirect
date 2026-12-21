import { expect, test } from 'vitest';
import { isFullPage, patchPhp } from '../bin/build-patch.mjs';

const patch = ( text: string, file = 'pages/x/page.php' ) =>
	patchPhp( text, file, 'wpfair-redirect', 'wpfair_redirect' );

const HEADER =
	'<?php\n/**\n * Generated.\n *\n * @package wpfair_redirect\n */\n';

test( 'adds the ABSPATH guard after the docblock or after the opening tag', () => {
	expect( patch( `${ HEADER }\nreturn 1;\n` ) ).toBe(
		`${ HEADER }\ndefined( 'ABSPATH' ) || exit;\n\nreturn 1;\n`
	);
	expect( patch( "<?php return array('version' => '1');" ) ).toBe(
		"<?php defined( 'ABSPATH' ) || exit; return array('version' => '1');"
	);
} );

test( 'gives __() the text domain and escapes wp_die()', () => {
	expect(
		patch(
			`${ HEADER }wp_admin_notice(\n\t__( 'This screen requires JavaScript.' ),\n\tarray()\n);\nwp_die(\n\t__( 'Sorry, you can\\'t.' ),\n\t403\n);\n__( 'Keep', 'other' );\n`
		)
	).toContain(
		"__( 'This screen requires JavaScript.', 'wpfair-redirect' ),\n\tarray()\n);\nwp_die(\n\tesc_html__( 'Sorry, you can\\'t.', 'wpfair-redirect' ),\n\t403\n);\n__( 'Keep', 'other' );"
	);
} );

test( 'prefixes the variables of loader files and leaves other files alone', () => {
	const loader = `${ HEADER }$routes = require $routes_file;\n$GLOBALS[ $name ] = $_GET['x'];\n$wpfair_redirect_done = 1;\n`;
	expect( patch( loader, 'routes.php' ) ).toContain(
		"$wpfair_redirect_routes = require $wpfair_redirect_routes_file;\n$GLOBALS[ $wpfair_redirect_name ] = $_GET['x'];\n$wpfair_redirect_done = 1;"
	);
	expect( patch( loader, 'pages/x/page.php' ) ).toContain(
		'$routes = require $routes_file;'
	);
} );

test( 'a patched file stays the same when patched again', () => {
	const once = patch(
		`${ HEADER }$file = __( 'Hi' );\nwp_die( __( 'No' ) );\n`,
		'build.php'
	);
	expect( patch( once, 'build.php' ) ).toBe( once );
} );

test( 'moves the critical CSS of the wp-admin page into wp_add_inline_style()', () => {
	const page = `${ HEADER }function enqueue() {\n\tif ( true ) {\n\t\twp_enqueue_style( 'x-wp-admin-prerequisites' );\n\t}\n}\nfunction render() {\n\t?>\n\t<style>\n\t\t#wpwrap {\n\t\t\toverflow-y: auto;\n\t\t}\n\t</style>\n\t<div id="x-wp-admin-app"></div>\n\t<?php\n}\n`;
	const once = patch( page, 'pages/x/page-wp-admin.php' );
	expect( once ).not.toContain( '<style>' );
	expect( once ).toContain(
		"\t\twp_enqueue_style( 'x-wp-admin-prerequisites' );\n\n\t\t// Critical styles to prevent layout shifts, printed in the head.\n\t\twp_add_inline_style(\n\t\t\t'x-wp-admin-prerequisites',\n\t\t\t<<<'CSS'\n#wpwrap {\n\toverflow-y: auto;\n}\nCSS\n\t\t);"
	);
	expect( once ).toContain( '\t?>\n\t<div id="x-wp-admin-app"></div>' );
	expect( patch( once, 'pages/x/page-wp-admin.php' ) ).toBe( once );
} );

test( 'drops the full-page mode from the pages loader', () => {
	const loader = `${ HEADER }foreach ( [\n\t__DIR__ . '/pages/x/page.php',\n\t__DIR__ . '/pages/x/page-wp-admin.php',\n] as $file ) {}\n`;
	const once = patch( loader, 'pages.php' );
	expect( once ).not.toContain( "/pages/x/page.php'" );
	expect( once ).toContain( "\t__DIR__ . '/pages/x/page-wp-admin.php',\n]" );
	expect( isFullPage( 'pages/x/page.php' ) ).toBe( true );
	expect( isFullPage( 'pages/x/page-wp-admin.php' ) ).toBe( false );
	expect( isFullPage( 'routes/x/page.php' ) ).toBe( false );
} );

test( 'marks the generated hook names and the routes global for PHPCS, once', () => {
	const page = ( name: string ) =>
		`${ HEADER }function enqueue() {\n\tdo_action( '${ name }-wp-admin_init' );\n\t$deps = apply_filters(\n\t\t'${ name }-wp-admin_boot_dependencies',\n\t\t$deps\n\t);\n}\n`;
	const once = patch(
		page( 'wpfair-redirect-dev' ),
		'pages/x/page-wp-admin.php'
	);
	expect( once ).toContain(
		"\tdo_action( 'wpfair-redirect-dev-wp-admin_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound"
	);
	expect( once ).toContain(
		"\t\t'wpfair-redirect-dev-wp-admin_boot_dependencies', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound"
	);
	expect( patch( once, 'pages/x/page-wp-admin.php' ) ).toBe( once );
	expect(
		patch( page( 'wpfair-redirect' ), 'pages/x/page-wp-admin.php' )
	).toContain( "'wpfair-redirect-wp-admin_init' ); // phpcs:ignore" );
	expect(
		patch( page( 'other-plugin' ), 'pages/x/page-wp-admin.php' )
	).not.toContain( 'phpcs:ignore' ); // A page of another prefix stays a finding.

	const routes = `${ HEADER }foreach ( $a as $b ) {\n\t$GLOBALS[ $global_name ] = $page_routes;\n}\n`;
	const patched = patch( routes, 'routes.php' );
	expect( patched ).toContain(
		'\t$GLOBALS[ $wpfair_redirect_global_name ] = $wpfair_redirect_page_routes; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound'
	);
	expect( patch( patched, 'routes.php' ) ).toBe( patched );
} );
