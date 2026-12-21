// The bridge that hands the plugin's translations to the bundled packages (#134): src/share-translations.js
// runs as an inline script on the plugin's pages; here against a real @wordpress/i18n instance.
import { afterEach, expect, test } from 'vitest';
import { createI18n } from '@wordpress/i18n';
import source from '../src/share-translations.js?raw';

// The bundled packages read "default" without a domain; so do these calls.
/* eslint-disable @wordpress/i18n-text-domain, @wordpress/i18n-translator-comments */

const RU =
	'nplurals=3; plural=(n%10==1 && n%100!=11 ? 0 : n%10>=2 && n%10<=4 && (n%100<10 || n%100>=20) ? 1 : 2);';

type Data = Record< string, Record< string, unknown > | string[] >;
type I18n = ReturnType< typeof createI18n >;

const items = ( i18n: I18n, n: number ) => i18n._n( '%s Item', '%s Items', n );

// Sets up "default" as WordPress leaves it and the plugin's domain, then runs the bridge.
function bridge( core: Data, own?: Data ) {
	const i18n = createI18n();
	// wp-i18n calls setLocaleData for "default" even without a language pack, which adds the English plural rule.
	i18n.setLocaleData( core );
	if ( own ) {
		i18n.setLocaleData( own, 'wpfair-redirect' );
	}
	( globalThis as { window?: unknown } ).window = { wp: { i18n } };
	new Function( source )();
	return i18n;
}

afterEach( () => {
	delete ( globalThis as { window?: unknown } ).window;
} );

test( 'a string WordPress has no translation for comes from the plugin', () => {
	const i18n = bridge(
		{ '': { lang: 'de_DE' } },
		{ '': { lang: 'de_DE' }, Loading: [ 'Wird geladen' ] }
	);
	expect( i18n.__( 'Loading' ) ).toBe( 'Wird geladen' );
} );

test( "WordPress' own translation wins", () => {
	const i18n = bridge(
		{
			'': { lang: 'de_DE', plural_forms: 'nplurals=2; plural=(n != 1);' },
			Dismiss: [ 'Verwerfen' ],
		},
		{ '': { lang: 'de_DE' }, Dismiss: [ 'Schließen' ] }
	);
	expect( i18n.__( 'Dismiss' ) ).toBe( 'Verwerfen' );
} );

test( 'without a WordPress language pack the plugin brings the plural rule (ru_RU, ja)', () => {
	const ru = bridge(
		{ '': { lang: 'ru_RU' } },
		{
			'': { lang: 'ru_RU', 'plural-forms': RU },
			'%s Item': [ '%s элемент', '%s элемента', '%s элементов' ],
		}
	);
	expect( [ 1, 5, 21 ].map( ( n ) => items( ru, n ) ) ).toEqual( [
		'%s элемент',
		'%s элементов',
		'%s элемент',
	] );

	const ja = bridge(
		{ '': { lang: 'ja' } },
		{
			'': { lang: 'ja', 'plural-forms': 'nplurals=1; plural=0;' },
			'%s Item': [ '%s 件' ],
		}
	);
	expect( [ 1, 5 ].map( ( n ) => items( ja, n ) ) ).toEqual( [
		'%s 件',
		'%s 件',
	] );
} );

test( "a WordPress language pack's plural rule stays", () => {
	const i18n = bridge(
		{ '': { lang: 'ru_RU', plural_forms: RU } },
		{
			'': {
				lang: 'ru_RU',
				'plural-forms': 'nplurals=2; plural=(n != 1);',
			},
			'%s Item': [ 'a', 'b', 'c' ],
		}
	);
	expect( i18n.getLocaleData()[ '' ] ).toMatchObject( { plural_forms: RU } );
	expect( items( i18n, 5 ) ).toBe( 'c' );
} );

test( 'does nothing without wp.i18n or without plugin translations', () => {
	const i18n = bridge( { '': { lang: 'en_US' } } );
	expect( i18n.getLocaleData() ).not.toHaveProperty( 'Loading' );
	( globalThis as { window?: unknown } ).window = {};
	expect( () => new Function( source )() ).not.toThrow();
} );
