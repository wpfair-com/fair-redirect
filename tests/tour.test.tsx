// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { select } from '@wordpress/data';
import { store as preferencesStore } from '@wordpress/preferences';
import { afterEach, expect, test } from 'vitest';
import { Tour, visibleSteps } from '../src/patterns';

afterEach( cleanup );

const STEPS = [
	{ target: '#one', title: 'First', description: 'Points at one.' },
	{ target: '#missing', title: 'Gone', description: 'Never shown.' },
	{ target: '#two', title: 'Second', description: 'Points at two.' },
];

function Page( { id }: { id: string } ) {
	return (
		<>
			<p id="one">One</p>
			<p id="two">Two</p>
			<Tour id={ id } steps={ STEPS } />
		</>
	);
}

test( 'visibleSteps skips steps whose target is missing', () => {
	document.body.innerHTML = '<p id="one"></p><p id="two"></p>';
	expect( visibleSteps( STEPS ).map( ( s ) => s.title ) ).toEqual( [
		'First',
		'Second',
	] );
} );

test( 'Next, Back and Finish walk the steps and end the tour for good', async () => {
	render( <Page id="walk" /> );
	expect( await screen.findByText( 'First' ) ).toBeTruthy();
	expect( screen.getByText( 'Step 1 of 2' ) ).toBeTruthy();
	expect( screen.queryByRole( 'button', { name: 'Back' } ) ).toBeNull();

	fireEvent.click( screen.getByRole( 'button', { name: 'Next' } ) );
	expect( await screen.findByText( 'Second' ) ).toBeTruthy();
	fireEvent.click( screen.getByRole( 'button', { name: 'Back' } ) );
	expect( await screen.findByText( 'First' ) ).toBeTruthy();

	fireEvent.click( screen.getByRole( 'button', { name: 'Next' } ) );
	fireEvent.click(
		await screen.findByRole( 'button', { name: 'Finish tour' } )
	);
	expect( screen.queryByText( 'Second' ) ).toBeNull();
	expect(
		select( preferencesStore ).get( 'wpfair-redirect', 'tour-walk' )
	).toBe( true );

	// Done for this user: a new page load shows nothing.
	cleanup();
	render( <Page id="walk" /> );
	expect( screen.queryByText( 'First' ) ).toBeNull();
} );

test( 'Skip ends the tour on the first step; the page behind is hidden while it runs', async () => {
	render( <Page id="skip" /> );
	await screen.findByText( 'First' );
	// Modal: the page behind the tour is hidden from screen readers while it runs.
	expect(
		document
			.getElementById( 'one' )
			?.closest( '[aria-hidden="true"], [inert]' )
	).not.toBeNull();
	fireEvent.click(
		await screen.findByRole( 'button', { name: 'Skip tour' } )
	);
	expect( screen.queryByText( 'First' ) ).toBeNull();
	expect(
		select( preferencesStore ).get( 'wpfair-redirect', 'tour-skip' )
	).toBe( true );
} );
