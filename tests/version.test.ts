import { expect, test } from 'vitest';
import {
	changelogEntry,
	changelogPlaceholders,
	readVersions,
	setVersion,
} from '../bin/version.mjs';

const files = {
	header: '/**\n * Plugin Name:       wpfair Redirect\n * Version:           0.1.0\n */',
	readme: '=== wpfair Redirect ===\nStable tag: 0.1.0\n\n= 0.1.0 =\n* First version.',
	pkg: '{\n\t"name": "wpfair-redirect",\n\t"version": "0.1.0",\n\t"private": true\n}',
};

test( 'setVersion writes the version to all three places and nowhere else', () => {
	expect( setVersion( files, '1.2.0-beta.1' ) ).toEqual( {
		header: files.header.replace( '0.1.0', '1.2.0-beta.1' ),
		readme: '=== wpfair Redirect ===\nStable tag: 1.2.0-beta.1\n\n= 0.1.0 =\n* First version.',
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
	'=== wpfair Redirect ===',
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

test( 'changelogEntry reads dated headings and skips the closing history link', () => {
	const dated =
		'== Changelog ==\n\n= 0.2.0 – 2026-11-20 =\n* Added: Import.\n- Fixed: Log.\n\n= 0.1.0 – 2026-11-10 =\n* Added: First version.\n\nFull history: https://github.com/wpfair-com/fair-x/releases\n';
	expect( changelogEntry( dated, '0.2.0' ) ).toBe(
		'* Added: Import.\n- Fixed: Log.'
	);
	expect( changelogEntry( dated, '0.1.0' ) ).toBe(
		'* Added: First version.'
	);
	expect( changelogEntry( dated, '0.1.0 – 2026-11-10' ) ).toBeNull();
} );

test( 'changelogEntry returns the entry of a version from the Changelog section only', () => {
	expect( changelogEntry( readme, '1.2.0' ) ).toBe( '* Current change.' );
	expect( changelogEntry( readme, '1.0.0' ) ).toBe( '* Older change.' );
	expect( changelogEntry( readme, '1.1.0' ) ).toBeNull();
	expect( changelogEntry( readme, '1.3.0' ) ).toBeNull();
	expect( changelogEntry( readme, '1.2' ) ).toBeNull();
} );

test( 'changelogPlaceholders finds what the template left in the heading or the lines of an entry (#197)', () => {
	const template =
		'== Changelog ==\n\n= 0.1.0 – <YYYY-MM-DD> =\n* Added: <First version: what it does, in one line.>\n\nFull history: https://github.com/wpfair-com/fair-x/releases\n';
	expect( changelogPlaceholders( template, '0.1.0' ) ).toEqual( [
		'<YYYY-MM-DD>',
		'<First version: what it does, in one line.>',
	] );
	expect(
		changelogPlaceholders(
			template.replace( '<YYYY-MM-DD>', '2026-12-01' ),
			'0.1.0'
		)
	).toEqual( [ '<First version: what it does, in one line.>' ] );
	expect(
		changelogPlaceholders(
			'== Changelog ==\n\n= 0.2.0 – <YYYY-MM-DD> =\n* Added: Import.\n\n= 0.1.0 – 2026-11-10 =\n* Added: First version.\n',
			'0.1.0'
		)
	).toEqual( [] );
	expect( changelogPlaceholders( readme, '1.2.0' ) ).toEqual( [] );
	// HTML a finished entry names is no placeholder.
	expect(
		changelogPlaceholders(
			'== Changelog ==\n\n= 0.3.0 – 2026-12-01 =\n* Fixed: Keep `<br>`, `<BR>` and `<a href="#x">` in exported content.\n',
			'0.3.0'
		)
	).toEqual( [] );
	expect( changelogPlaceholders( template, '0.2.0' ) ).toEqual( [] );
} );
