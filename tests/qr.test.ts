import { expect, test } from 'vitest';
import { qrFilename, qrModules, qrSvg } from '../routes/main/qr';

const url = 'https://northwind.example/go/partner';

test( 'qrModules has the quiet zone of four light modules on every side', () => {
	const modules = qrModules( url );
	const size = modules.length;
	expect( modules.every( ( row ) => row.length === size ) ).toBe( true );
	for ( let i = 0; i < 4; i++ ) {
		expect( modules[ i ].some( Boolean ) ).toBe( false );
		expect( modules[ size - 1 - i ].some( Boolean ) ).toBe( false );
		expect(
			modules.some( ( row ) => row[ i ] || row[ size - 1 - i ] )
		).toBe( false );
	}
	// A finder pattern starts right inside the quiet zone.
	expect( modules[ 4 ].slice( 4, 11 ).every( Boolean ) ).toBe( true );
} );

test( 'qrSvg draws the modules black on white in a square view box', () => {
	const svg = qrSvg( url );
	const size = qrModules( url ).length;
	expect( svg ).toContain( `viewBox="0 0 ${ size } ${ size }"` );
	expect( svg ).toContain( '<rect width' );
	expect( svg ).toContain( 'fill="#fff"' );
	expect( svg.match( /h1v1h-1z/g )?.length ).toBe(
		qrModules( url ).flat().filter( Boolean ).length
	);
} );

test( 'qrFilename names the file after the short link', () => {
	expect( qrFilename( '/go/partner', 'svg' ) ).toBe( 'qr-go-partner.svg' );
	expect( qrFilename( '/go/Spring Sale/', 'png' ) ).toBe(
		'qr-go-spring-sale.png'
	);
	expect( qrFilename( '/', 'png' ) ).toBe( 'qr-link.png' );
} );

test( 'a long URL falls back to lower error correction, one beyond any QR code throws', () => {
	const long = `https://example.com/go/${ 'a'.repeat( 1500 ) }`;
	expect( qrModules( long ).length ).toBeGreaterThan( 100 );
	expect( () =>
		qrModules( `https://example.com/go/${ 'a'.repeat( 5000 ) }` )
	).toThrow();
} );
