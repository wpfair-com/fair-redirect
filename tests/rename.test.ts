import { expect, test } from 'vitest';
import { namesFor, renameText } from '../bin/rename-names.mjs';
import type { Names } from '../bin/rename-names.mjs';

test( 'namesFor derives every form from the slug', () => {
	expect( namesFor( 'fair-nested-pages', 'Fair Nested Pages' ) ).toEqual( {
		slug: 'fair-nested-pages',
		snake: 'fair_nested_pages',
		upper: 'FAIR_NESTED_PAGES',
		pascal: 'NestedPages',
		display: 'Fair Nested Pages',
	} );
} );

test.each( [
	[ 'wp-redirect', 'Fair Redirect' ],
	[ 'fair-Redirect', 'Fair Redirect' ],
	[ 'fair-', 'Fair Redirect' ],
	[ 'fair-2fa', 'Fair 2FA' ],
	[ 'fair-boilerplate', 'Fair Boilerplate' ],
	[ 'fair-redirect', 'Redirect' ],
	[ 'fair-redirect', 'FAIR Redirect' ],
	[ 'fair-redirect', 'Fair WordPress Redirect' ],
	[ 'fair-redirect', 'Fair Redirect!' ],
] )( 'namesFor(%s, %s) explains why it refuses', ( slug, display ) => {
	expect( typeof namesFor( slug, display ) ).toBe( 'string' );
} );

test( 'renameText replaces every form and counts the replacements', () => {
	const names = namesFor( 'fair-redirect', 'Fair Redirect' ) as Names;
	const before = [
		' * Plugin Name: Fair Boilerplate',
		' * @package Fair\\Boilerplate',
		'"autoload": { "Fair\\\\Boilerplate\\\\": "src/" }',
		"__( 'Save', 'fair-boilerplate' ); add_option( 'fair_boilerplate_db_version' );",
		"define( 'FAIR_BOILERPLATE_FILE', __FILE__ );",
		'"name": "@fair-boilerplate/route-main"',
		'The boilerplate stays a boilerplate.',
	].join( '\n' );
	const { text, count } = renameText( before, names );
	expect( text ).toBe(
		[
			' * Plugin Name: Fair Redirect',
			' * @package Fair\\Redirect',
			'"autoload": { "Fair\\\\Redirect\\\\": "src/" }',
			"__( 'Save', 'fair-redirect' ); add_option( 'fair_redirect_db_version' );",
			"define( 'FAIR_REDIRECT_FILE', __FILE__ );",
			'"name": "@fair-redirect/route-main"',
			'The boilerplate stays a boilerplate.',
		].join( '\n' )
	);
	expect( count ).toBe( 7 );
} );
