// German is mandatory in both forms (.wpfair/.claude/rules/core.md): every string in the POT file needs a
// translation in de_DE (du) and de_DE_formal (Sie). `pnpm i18n` refreshes the POT and the PO files.
import { expect, test } from 'vitest';
import pot from '../languages/fair-redirect.pot?raw';
import du from '../languages/fair-redirect-de_DE.po?raw';
import sie from '../languages/fair-redirect-de_DE_formal.po?raw';

type Entry = { key: string; plural: boolean; translations: string[] };

/**
 * Reads the entries of a POT or PO file: context and msgid as the key, whether it has a plural, and its
 * msgstr or msgstr[n] values. Strings may continue over several quoted lines; obsolete entries (#~) are
 * skipped.
 */
function entries( text: string ): Entry[] {
	return text
		.split( /\n\n+/ )
		.map( ( block ) => {
			const field = ( name: string ) =>
				[
					...block.matchAll(
						new RegExp( `^${ name } ((?:".*"\\n?)+)`, 'gm' )
					),
				].map( ( m ) =>
					[ ...m[ 1 ].matchAll( /"((?:[^"\\]|\\.)*)"/g ) ]
						.map( ( q ) => q[ 1 ] )
						.join( '' )
				);
			const id = field( 'msgid' )[ 0 ] ?? '';
			const context = field( 'msgctxt' )[ 0 ] ?? '';
			return {
				key: id && `${ context }\u0004${ id }`,
				plural: field( 'msgid_plural' ).length > 0,
				translations: [
					...field( 'msgstr' ),
					...field( 'msgstr\\[\\d\\]' ),
				],
			};
		} )
		.filter( ( entry ) => entry.key !== '' );
}

/** Entries of `pot` without a complete translation in `po`; German has 2 plural forms. */
function untranslated( potText: string, poText: string ): string[] {
	const translated = new Map(
		entries( poText ).map( ( e ) => [ e.key, e.translations ] )
	);
	return entries( potText )
		.filter( ( e ) => {
			const t = translated.get( e.key ) ?? [];
			return (
				t.length !== ( e.plural ? 2 : 1 ) || t.some( ( s ) => s === '' )
			);
		} )
		.map( ( e ) => e.key.split( '\u0004' )[ 1 ] );
}

test.each( [
	[ 'de_DE', du ],
	[ 'de_DE_formal', sie ],
] )( '%s translates every string of the POT file', ( _, po ) => {
	expect( entries( pot ).length ).toBeGreaterThan( 20 );
	expect( untranslated( pot, po ) ).toEqual( [] );
} );

test( 'a missing plural form or a different context counts as untranslated', () => {
	const source =
		'msgid "%d change"\nmsgid_plural "%d changes"\nmsgstr[0] ""\nmsgstr[1] ""\n\nmsgctxt "verb"\nmsgid "Post"\nmsgstr ""';
	const po =
		'msgid "%d change"\nmsgid_plural "%d changes"\nmsgstr[0] "%d Änderung"\n\nmsgctxt "noun"\nmsgid "Post"\nmsgstr "Beitrag"';
	expect( untranslated( source, po ) ).toEqual( [ '%d change', 'Post' ] );
} );

test( 'du and Sie differ where the text speaks to the user', () => {
	const key = '\u0004Enter a whole number from %1$d to %2$d.';
	const translation = ( po: string ) =>
		entries( po ).find( ( e ) => e.key === key )?.translations[ 0 ];
	expect( translation( du ) ).toBe(
		'Gib eine ganze Zahl von %1$d bis %2$d ein.'
	);
	expect( translation( sie ) ).toBe(
		'Geben Sie eine ganze Zahl von %1$d bis %2$d ein.'
	);
} );
