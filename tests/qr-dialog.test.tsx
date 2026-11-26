// @vitest-environment jsdom
import {
	cleanup,
	fireEvent,
	render,
	screen,
	waitFor,
} from '@testing-library/react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { QrDialog } from '../routes/main/qr-dialog';
import type { Redirect } from '../routes/main/api';

const downloads: { name: string; type: string; content: unknown }[] = [];

vi.mock( '../src/patterns', async ( original ) => ( {
	...( await original< typeof import( '../src/patterns' ) >() ),
	download: ( name: string, type: string, content: unknown ) =>
		downloads.push( { name, type, content } ),
} ) );

// jsdom has no canvas: the raster image is made by a stand-in with the type asked for.
vi.mock( '../routes/main/qr', async ( original ) => ( {
	...( await original< typeof import( '../routes/main/qr' ) >() ),
	qrImage: async ( _url: string, type: string ) =>
		new Blob( [ 'x' ], { type } ),
} ) );

beforeEach( () => {
	downloads.length = 0;
} );
afterEach( cleanup );

const link = ( url: string ) =>
	( { source: '/go/x', source_url: url } ) as Redirect;

const isDisabled = ( element: HTMLElement ) =>
	element.hasAttribute( 'disabled' ) ||
	element.getAttribute( 'aria-disabled' ) === 'true';

function pick( option: HTMLElement ) {
	fireEvent.pointerDown( option );
	fireEvent.mouseDown( option );
	fireEvent.pointerUp( option );
	fireEvent.mouseUp( option );
	fireEvent.click( option );
}

const choose = async ( name: string ) => {
	fireEvent.click( screen.getByRole( 'combobox', { name: 'File format' } ) );
	pick( await screen.findByRole( 'option', { name } ) );
	await waitFor( () =>
		expect(
			screen.getByRole( 'combobox', { name: 'File format' } ).textContent
		).toContain( name )
	);
};

test( 'the dialog shows the code and downloads PNG by default, JPEG and SVG on choice (#142)', async () => {
	render(
		<QrDialog
			link={ link( 'https://example.com/go/x' ) }
			onClose={ () => {} }
		/>
	);
	expect(
		screen.getByAltText( 'QR code for https://example.com/go/x' )
	).toBeTruthy();
	const button = screen.getByRole( 'button', { name: 'Download QR code' } );
	expect( isDisabled( button ) ).toBe( false );
	fireEvent.click( button );
	await waitFor( () => expect( downloads ).toHaveLength( 1 ) );
	await choose( 'JPEG' );
	fireEvent.click( button );
	await waitFor( () => expect( downloads ).toHaveLength( 2 ) );
	await choose( 'SVG' );
	fireEvent.click( button );
	await waitFor( () => expect( downloads ).toHaveLength( 3 ) );
	expect(
		downloads.map( ( d ) => [
			d.name,
			d.type,
			d.content instanceof Blob ? d.content.type : 'text',
		] )
	).toEqual( [
		[ 'qr-go-x.png', 'image/png', 'image/png' ],
		[ 'qr-go-x.jpg', 'image/jpeg', 'image/jpeg' ],
		[ 'qr-go-x.svg', 'image/svg+xml', 'text' ],
	] );
	expect( String( downloads[ 2 ].content ) ).toContain( '<svg' );
} );

test( 'a link too long for any QR code gets a message instead of a crash', () => {
	render(
		<QrDialog
			link={ link( `https://example.com/go/${ 'a'.repeat( 5000 ) }` ) }
			onClose={ () => {} }
		/>
	);
	expect(
		screen.getByText(
			'This short link is too long for a QR code. Choose a shorter name for it.'
		)
	).toBeTruthy();
	expect(
		isDisabled( screen.getByRole( 'button', { name: 'Download QR code' } ) )
	).toBe( true );
} );

test( 'closing gives the focus back to the QR button of the row, also when the row was drawn anew (#181)', async () => {
	const url = 'http://example.org/go/x';
	const { rerender } = render(
		<>
			<button aria-label={ `QR code for ${ url }` } />
			<QrDialog link={ link( url ) } onClose={ () => {} } />
		</>
	);
	await screen.findByRole( 'dialog' );
	// The list draws its rows anew: the button that opened the dialog is a new element now.
	rerender(
		<>
			<button key="new" aria-label={ `QR code for ${ url }` } />
			<QrDialog link={ null } onClose={ () => {} } />
		</>
	);
	const button = screen.getByRole( 'button', {
		name: `QR code for ${ url }`,
	} );
	await waitFor( () =>
		expect( button.ownerDocument.activeElement ).toBe( button )
	);
} );
