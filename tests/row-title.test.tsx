// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, expect, test } from 'vitest';
import { RowTitle } from '../src/patterns';

afterEach( cleanup );

test( 'a click on the title runs the main action and stays with the title', () => {
	let opened = 0;
	let rowClicks = 0;
	render(
		// The wrapper stands for the DataViews row, which a click would also select.
		// eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-static-element-interactions
		<div onClick={ () => rowClicks++ }>
			<RowTitle onOpen={ () => opened++ }>Item 1</RowTitle>
		</div>
	);
	fireEvent.click( screen.getByRole( 'button', { name: 'Item 1' } ) );
	expect( opened ).toBe( 1 );
	expect( rowClicks ).toBe( 0 );
} );

test( 'a URL gets a link icon that opens it in a new tab, named after the title', () => {
	render(
		<RowTitle onOpen={ () => {} } href="https://example.org/sample-page/">
			Sample page
		</RowTitle>
	);
	const link = screen.getByRole( 'link', {
		name: 'Open Sample page in a new tab',
	} );
	expect( link.getAttribute( 'href' ) ).toBe(
		'https://example.org/sample-page/'
	);
	expect( link.getAttribute( 'target' ) ).toBe( '_blank' );
	expect( link.getAttribute( 'rel' ) ).toContain( 'noopener' );
	// Two controls side by side: the link is not inside the title's button.
	expect(
		screen.getByRole( 'button', { name: 'Sample page' } ).contains( link )
	).toBe( false );
} );

test( 'a title that is not plain text names the link by its URL, or by hrefLabel', () => {
	const { rerender } = render(
		<RowTitle href="https://example.org/a/">
			<code>/a/</code>
		</RowTitle>
	);
	expect(
		screen.getByRole( 'link', {
			name: 'Open https://example.org/a/ in a new tab',
		} )
	).toBeTruthy();
	rerender(
		<RowTitle
			href="https://example.org/a/"
			hrefLabel="Open /a/ in a new tab"
		>
			<code>/a/</code>
		</RowTitle>
	);
	expect(
		screen.getByRole( 'link', { name: 'Open /a/ in a new tab' } )
	).toBeTruthy();
} );

test( 'without a URL there is no icon, without a main action the title is plain text', () => {
	render( <RowTitle>Item 2</RowTitle> );
	expect( screen.queryByRole( 'link' ) ).toBeNull();
	expect( screen.queryByRole( 'button' ) ).toBeNull();
	expect( screen.getByText( 'Item 2' ) ).toBeTruthy();
} );

test( 'a further icon runs its own action under its label', () => {
	let clicked = 0;
	render(
		<RowTitle
			icon={ {
				icon: <svg />,
				label: 'QR code for /a/',
				onClick: () => clicked++,
			} }
		>
			/a/
		</RowTitle>
	);
	fireEvent.click(
		screen.getByRole( 'button', { name: 'QR code for /a/' } )
	);
	expect( clicked ).toBe( 1 );
} );
