import { expect, test } from 'vitest';
import { importChunk } from '../routes/main/import';

const items = ( ...hits: ( number | undefined )[] ) =>
	hits.map( ( h, i ) => ( { key: String( i ), hits: h } ) );

test( 'importChunk sends up to 500 items while their clicks stay within the budget (#207)', () => {
	const plain = items( ...Array( 1200 ).fill( undefined ) );
	expect( importChunk( plain, 0 ) ).toHaveLength( 500 );
	expect( importChunk( plain, 1000 ) ).toHaveLength( 200 );

	const heavy = items( 20000, 20000, 20000, 5, 60000, 1 );
	expect( importChunk( heavy, 0 ).map( ( i ) => i.key ) ).toEqual( [
		'0',
		'1',
	] );
	expect( importChunk( heavy, 2 ).map( ( i ) => i.key ) ).toEqual( [
		'2',
		'3',
	] );
	// One link with more clicks than the budget goes alone.
	expect( importChunk( heavy, 4 ).map( ( i ) => i.key ) ).toEqual( [ '4' ] );
	expect( importChunk( heavy, 5 ).map( ( i ) => i.key ) ).toEqual( [ '5' ] );
	expect( importChunk( heavy, 6 ) ).toEqual( [] );
} );
