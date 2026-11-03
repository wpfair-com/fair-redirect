import { expect, test } from 'vitest';
import { changelogEntry, readVersions, setVersion } from '../bin/version.mjs';

const files = {
	header: '/**\n * Plugin Name:       Fair Boilerplate\n * Version:           0.1.0\n */',
	readme: '=== Fair Boilerplate ===\nStable tag: 0.1.0\n\n= 0.1.0 =\n* First version.',
	pkg: '{\n\t"name": "fair-boilerplate",\n\t"version": "0.1.0",\n\t"private": true\n}',
};

test( 'setVersion writes the version to all three places and nowhere else', () => {
	expect( setVersion( files, '1.2.0-beta.1' ) ).toEqual( {
		header: files.header.replace( '0.1.0', '1.2.0-beta.1' ),
		readme: '=== Fair Boilerplate ===\nStable tag: 1.2.0-beta.1\n\n= 0.1.0 =\n* First version.',
		pkg: files.pkg.replace( '0.1.0', '1.2.0-beta.1' ),
	} );
} );

test.each( [ '', 'v1.2.0', '1.2', '01.2.0', '1.2.0-', '1.2.0 beta' ] )(
	'setVersion refuses "%s"',
	( version ) => {
		expect( typeof setVersion( files, version ) ).toBe( 'string' );
	}
);

test( 'setVersion refuses when a place is missing', () => {
	expect( setVersion( { ...files, readme: '=== Fair ===' }, '1.0.0' ) ).toBe(
		'Stable tag: in readme.txt not found.'
	);
} );

test( 'readVersions reads each place literally', () => {
	expect(
		readVersions( {
			...files,
			header: files.header.replace( '0.1.0', '1.2.0-beta11' ),
		} )
	).toEqual( { header: '1.2.0-beta11', readme: '0.1.0', pkg: '0.1.0' } );
} );

const readme = [
	'=== Fair Boilerplate ===',
	'Stable tag: 1.2.0',
	'',
	'== Changelog ==',
	'',
	'= 1.2.0 =',
	'* Current change.',
	'',
	'= 1.1.0 =',
	'',
	'= 1.0.0 =',
	'* Older change.',
	'',
	'== Upgrade Notice ==',
	'',
	'= 1.3.0 =',
	'Upgrade instructions.',
].join( '\n' );

test( 'changelogEntry returns the entry of a version from the Changelog section only', () => {
	expect( changelogEntry( readme, '1.2.0' ) ).toBe( '* Current change.' );
	expect( changelogEntry( readme, '1.0.0' ) ).toBe( '* Older change.' );
	expect( changelogEntry( readme, '1.1.0' ) ).toBeNull();
	expect( changelogEntry( readme, '1.3.0' ) ).toBeNull();
	expect( changelogEntry( readme, '1.2' ) ).toBeNull();
} );
