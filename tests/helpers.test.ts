import { expect, test } from 'vitest';
import { readTab, tabTitle } from '../src/patterns/tabs';
import {
	DEFAULTS,
	countChanges,
	formErrors,
	numberError,
	prefixError,
	toStored,
} from '../routes/main/settings';
import { fillDays } from '../routes/main/stats';
import { originLabel } from '../routes/main/labels';

test( 'readTab opens the tab from the URL and falls back to the first tab', () => {
	const ids = [ 'overview', 'settings' ];
	expect( readTab( '?page=x&tab=settings', ids ) ).toBe( 'settings' );
	expect( readTab( '?page=x', ids ) ).toBe( 'overview' );
	expect( readTab( '?tab=unknown', ids ) ).toBe( 'overview' );
} );

test( 'countChanges counts settings that differ, arrays by value', () => {
	expect( countChanges( DEFAULTS, { ...DEFAULTS } ) ).toBe( 0 );
	expect(
		countChanges( DEFAULTS, {
			...DEFAULTS,
			stats: false,
			roles: [ 'editor' ],
		} )
	).toBe( 2 );
	expect( countChanges( DEFAULTS, { ...DEFAULTS, roles: [] } ) ).toBe( 0 );
} );

test( 'numbers stay strings in the form and become numbers when stored', () => {
	expect( toStored( { ...DEFAULTS, log_days: '90' } ).log_days ).toBe( 90 );
} );

test.each( [ '', '0', '3651', '1.5', 'abc' ] )(
	'numberError rejects %j',
	( value ) => {
		expect( numberError( 'log_days', value ) ).not.toBe( '' );
	}
);

test.each( [ 'go', 'out', 'r1', 'my_links' ] )(
	'prefixError accepts %j',
	( value ) => {
		expect( prefixError( value ) ).toBe( '' );
	}
);

test.each( [ '', 'Go', '/go', 'a b', '-x' ] )(
	'prefixError rejects %j',
	( value ) => {
		expect( prefixError( value ) ).not.toBe( '' );
	}
);

test( 'formErrors lists every invalid field', () => {
	expect(
		Object.keys(
			formErrors( { ...DEFAULTS, log_max: '5', short_prefix: 'A B' } )
		)
	).toEqual( [ 'log_max', 'short_prefix' ] );
} );

test( 'fillDays returns 30 days with zeros where nothing was counted', () => {
	const today = new Date( '2026-11-03T12:00:00Z' );
	const days = fillDays(
		[ { day: '2026-11-02', hits: 4, mobile: 1, bots: 0 } ],
		today
	);
	expect( days ).toHaveLength( 30 );
	expect( days[ 29 ].day ).toBe( '2026-11-03' );
	expect( days[ 28 ].hits ).toBe( 4 );
	expect( days[ 0 ].day ).toBe( '2026-10-05' );
	expect( days[ 0 ].hits ).toBe( 0 );
} );

test( 'originLabel names imports by their source', () => {
	expect( originLabel( 'import:redirection' ) ).toBe( 'Import: redirection' );
	expect( originLabel( 'auto' ) ).toBe( 'Automatic' );
	expect( originLabel( 'import-file' ) ).toBe( 'File import' );
} );

test( 'tabTitle puts the tab label in front of the WordPress title', () => {
	expect( tabTitle( 'Overview ‹ Northwind — WordPress', 'Settings' ) ).toBe(
		'Settings ‹ Northwind — WordPress'
	);
	expect(
		tabTitle( 'Settings ‹ Shop ‹ Northwind — WordPress', 'Tools' )
	).toBe( 'Tools ‹ Shop ‹ Northwind — WordPress' );
	expect( tabTitle( 'Northwind', 'Tools' ) ).toBe( 'Northwind' );
} );
