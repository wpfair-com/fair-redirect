// The ten languages ship inside the plugin (.wpfair/.claude/rules/core.md, #116): every string in the POT file
// needs a translation in each of them, German in both forms, du (de_DE) and Sie (de_DE_formal). `pnpm i18n`
// refreshes the POT and the PO files.
import { expect, test } from 'vitest';
import pot from '../languages/wpfair-redirect.pot?raw';
import du from '../languages/wpfair-redirect-de_DE.po?raw';
import sie from '../languages/wpfair-redirect-de_DE_formal.po?raw';
import es from '../languages/wpfair-redirect-es_ES.po?raw';
import fr from '../languages/wpfair-redirect-fr_FR.po?raw';
import it from '../languages/wpfair-redirect-it_IT.po?raw';
import ja from '../languages/wpfair-redirect-ja.po?raw';
import nl from '../languages/wpfair-redirect-nl_NL.po?raw';
import pl from '../languages/wpfair-redirect-pl_PL.po?raw';
import pt from '../languages/wpfair-redirect-pt_BR.po?raw';
import ru from '../languages/wpfair-redirect-ru_RU.po?raw';

type Entry = {
	key: string;
	plural: boolean;
	fuzzy: boolean;
	translations: string[];
};

/**
 * Reads the entries of a POT or PO file: context and msgid as the key, whether it has a plural or the fuzzy
 * flag, and its msgstr or msgstr[n] values. Strings may continue over several quoted lines; obsolete entries (#~) are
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
				fuzzy: /^#,.*\bfuzzy\b/m.test( block ),
				translations: [
					...field( 'msgstr' ),
					...field( 'msgstr\\[\\d\\]' ),
				],
			};
		} )
		.filter( ( entry ) => entry.key !== '' );
}

/**
 * Entries of `pot` without a complete translation in `po`: missing, fuzzy, or not `plurals` forms for a
 * plural. `plurals` comes from the test, not from the file's own header, which may be wrong (#134).
 */
function untranslated(
	potText: string,
	poText: string,
	plurals: number
): string[] {
	const translated = new Map(
		entries( poText ).map( ( e ) => [ e.key, e ] )
	);
	return entries( potText )
		.filter( ( e ) => {
			const po = translated.get( e.key );
			const t = po?.translations ?? [];
			return (
				! po ||
				po.fuzzy ||
				t.length !== ( e.plural ? plurals : 1 ) ||
				t.some( ( s ) => s === '' )
			);
		} )
		.map( ( e ) => e.key.split( '\u0004' )[ 1 ] );
}

// Plural forms per language as in WordPress' own translations; the PO header must name the same number.
test.each( [
	[ 'de_DE', du, 2 ],
	[ 'de_DE_formal', sie, 2 ],
	[ 'es_ES', es, 2 ],
	[ 'fr_FR', fr, 2 ],
	[ 'it_IT', it, 2 ],
	[ 'nl_NL', nl, 2 ],
	[ 'pt_BR', pt, 2 ],
	[ 'ja', ja, 1 ],
	[ 'pl_PL', pl, 3 ],
	[ 'ru_RU', ru, 3 ],
] )( '%s translates every string of the POT file', ( _, po, plurals ) => {
	expect( entries( pot ).length ).toBeGreaterThan( 20 );
	expect( /nplurals=(\d+)/.exec( po )?.[ 1 ] ).toBe( String( plurals ) );
	expect( untranslated( pot, po, plurals ) ).toEqual( [] );
} );

test( 'a missing plural form, a different context or a fuzzy entry counts as untranslated', () => {
	const source =
		'msgid "%d change"\nmsgid_plural "%d changes"\nmsgstr[0] ""\nmsgstr[1] ""\n\nmsgctxt "verb"\nmsgid "Post"\nmsgstr ""\n\nmsgid "Save"\nmsgstr ""';
	const po =
		'msgid "%d change"\nmsgid_plural "%d changes"\nmsgstr[0] "%d Änderung"\nmsgstr[1] "%d Änderungen"\n\nmsgctxt "noun"\nmsgid "Post"\nmsgstr "Beitrag"\n\n#, fuzzy\nmsgid "Save"\nmsgstr "Speichern"';
	// Two forms are complete for German but one short for Russian.
	expect( untranslated( source, po, 2 ) ).toEqual( [ 'Post', 'Save' ] );
	expect( untranslated( source, po, 3 ) ).toEqual( [
		'%d change',
		'Post',
		'Save',
	] );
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

test( 'the committed catalogs carry no source references (#143)', () => {
	// `#:` lines shift with every build and make parallel pull requests conflict; bin/i18n.sh keeps them
	// only in its temporary POT for make-json.
	for ( const catalog of [ pot, du, sie, es, fr, it, ja, nl, pl, pt, ru ] ) {
		expect( catalog ).not.toMatch( /^#:/m );
	}
} );
