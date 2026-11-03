import { expect, test } from 'vitest';
import { patchPhp } from '../bin/build-patch.mjs';

const patch = ( text: string, file = 'pages/x/page.php' ) =>
	patchPhp( text, file, 'fair-boilerplate', 'fair_boilerplate' );

const HEADER =
	'<?php\n/**\n * Generated.\n *\n * @package fair_boilerplate\n */\n';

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
		"__( 'This screen requires JavaScript.', 'fair-boilerplate' ),\n\tarray()\n);\nwp_die(\n\tesc_html__( 'Sorry, you can\\'t.', 'fair-boilerplate' ),\n\t403\n);\n__( 'Keep', 'other' );"
	);
} );

test( 'prefixes the variables of loader files and leaves other files alone', () => {
	const loader = `${ HEADER }$routes = require $routes_file;\n$GLOBALS[ $name ] = $_GET['x'];\n$fair_boilerplate_done = 1;\n`;
	expect( patch( loader, 'routes.php' ) ).toContain(
		"$fair_boilerplate_routes = require $fair_boilerplate_routes_file;\n$GLOBALS[ $fair_boilerplate_name ] = $_GET['x'];\n$fair_boilerplate_done = 1;"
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
