// @vitest-environment jsdom
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, expect, test } from 'vitest';
import { QrDialog } from '../routes/main/qr-dialog';
import type { Redirect } from '../routes/main/api';

afterEach( cleanup );

const link = ( url: string ) =>
	( { source: '/go/x', source_url: url } ) as Redirect;

const isDisabled = ( element: HTMLElement ) =>
	element.hasAttribute( 'disabled' ) ||
	element.getAttribute( 'aria-disabled' ) === 'true';

test( 'the dialog shows the code and both downloads', () => {
	render(
		<QrDialog
			link={ link( 'https://example.com/go/x' ) }
			onClose={ () => {} }
		/>
	);
	expect(
		screen.getByAltText( 'QR code for https://example.com/go/x' )
	).toBeTruthy();
	expect(
		isDisabled( screen.getByRole( 'button', { name: 'Download SVG' } ) )
	).toBe( false );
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
		isDisabled( screen.getByRole( 'button', { name: 'Download SVG' } ) )
	).toBe( true );
	expect(
		isDisabled( screen.getByRole( 'button', { name: 'Download PNG' } ) )
	).toBe( true );
} );
