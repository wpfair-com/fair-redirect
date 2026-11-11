// @vitest-environment jsdom
/**
 * qrImage() (#142) with a stand-in canvas: jsdom has none.
 */
import { afterEach, expect, test, vi } from 'vitest';
import { qrImage, qrModules } from '../routes/main/qr';

type Call = [ string, ...number[] ];

const canvas = ( context: boolean, blob: boolean ) => {
	const calls: Call[] = [];
	let fill = '';
	const fake = {
		width: 0,
		height: 0,
		getContext: () =>
			context
				? {
						set fillStyle( value: string ) {
							fill = value;
						},
						fillRect: ( ...args: number[] ) =>
							calls.push( [ fill, ...args ] ),
					}
				: null,
		toBlob: (
			done: ( value: Blob | null ) => void,
			type: string,
			quality: number
		) => {
			calls.push( [ `toBlob ${ type }`, quality ] );
			done( blob ? new Blob( [ 'x' ], { type } ) : null );
		},
	};
	const create = document.createElement.bind( document );
	vi.spyOn( document, 'createElement' ).mockImplementation(
		( tag: string ) =>
			tag === 'canvas'
				? ( fake as unknown as HTMLCanvasElement )
				: create( tag )
	);
	return { fake, calls };
};

afterEach( () => vi.restoreAllMocks() );

test( 'a JPEG is encoded as JPEG, on white, with sharp modules', async () => {
	const { fake, calls } = canvas( true, true );
	const blob = await qrImage( 'https://example.com/go/x', 'image/jpeg' );
	expect( blob.type ).toBe( 'image/jpeg' );
	const size = qrModules( 'https://example.com/go/x' ).length;
	const scale = Math.floor( 1000 / size );
	expect( fake.width ).toBe( size * scale );
	// White over the whole image first, so a JPEG has no black background.
	expect( calls[ 0 ] ).toEqual( [ '#fff', 0, 0, fake.width, fake.height ] );
	expect(
		calls.slice( 1, -1 ).every( ( call ) => call[ 0 ] === '#000' )
	).toBe( true );
	expect( calls[ calls.length - 1 ] ).toEqual( [
		'toBlob image/jpeg',
		0.95,
	] );
} );

test( 'PNG is the default; no canvas or no image rejects, so the dialog can say so', async () => {
	const { calls } = canvas( true, true );
	expect( ( await qrImage( 'https://example.com/go/x' ) ).type ).toBe(
		'image/png'
	);
	expect( calls[ calls.length - 1 ][ 0 ] ).toBe( 'toBlob image/png' );
	vi.restoreAllMocks();
	canvas( false, true );
	await expect( qrImage( 'https://example.com/go/x' ) ).rejects.toThrow();
	vi.restoreAllMocks();
	canvas( true, false );
	await expect(
		qrImage( 'https://example.com/go/x', 'image/jpeg' )
	).rejects.toThrow();
} );
