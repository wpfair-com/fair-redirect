import { expect, test } from 'vitest';
import { readTab } from '../src/patterns/tabs';
import { DEFAULTS, countChanges, perPageError } from '../routes/main/settings';

test( 'readTab opens the tab from the URL and falls back to the first tab', () => {
	const ids = [ 'overview', 'settings' ];
	expect( readTab( '?page=x&tab=settings', ids ) ).toBe( 'settings' );
	expect( readTab( '?page=x', ids ) ).toBe( 'overview' );
	expect( readTab( '?tab=unknown', ids ) ).toBe( 'overview' );
} );

test( 'countChanges counts settings that differ from the saved state', () => {
	expect( countChanges( DEFAULTS, DEFAULTS ) ).toBe( 0 );
	expect( countChanges( DEFAULTS, { ...DEFAULTS, showStats: false } ) ).toBe(
		1
	);
	expect(
		countChanges( DEFAULTS, { showStats: false, perPage: '50' } )
	).toBe( 2 );
} );

test.each( [ '1', '20', '100' ] )( 'perPageError accepts %j', ( value ) => {
	expect( perPageError( value ) ).toBe( '' );
} );

test.each( [ '', '0', '-1', '101', '1.5', 'abc', ' 5' ] )(
	'perPageError rejects %j',
	( value ) => {
		expect( perPageError( value ) ).not.toBe( '' );
	}
);
