import { expect, test } from 'vitest';
import { hasEnded, isFailing } from '../routes/main/redirects';

const now = Date.parse( '2026-11-04T12:00:00Z' );

test( 'hasEnded follows the end date and the hit limit like the matcher', () => {
	const open = { ends_at: null, max_hits: 0, hits: 500 };
	expect( hasEnded( open, now ) ).toBe( false );
	expect(
		hasEnded( { ...open, ends_at: '2026-11-04T11:59:59Z' }, now )
	).toBe( true );
	expect(
		hasEnded( { ...open, ends_at: '2026-11-05T00:00:00Z' }, now )
	).toBe( false );
	expect( hasEnded( { ...open, max_hits: 500 }, now ) ).toBe( true );
	expect( hasEnded( { ...open, max_hits: 501 }, now ) ).toBe( false );
} );

test( 'isFailing follows Target_Check::broken()', () => {
	for ( const status of [ 1, 404, 410, 500, 503 ] ) {
		expect( isFailing( status ) ).toBe( true );
	}
	for ( const status of [ 0, 2, 200, 301, 401, 403, 429 ] ) {
		expect( isFailing( status ) ).toBe( false );
	}
} );
