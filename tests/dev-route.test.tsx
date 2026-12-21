// @vitest-environment jsdom
import {
	cleanup,
	fireEvent,
	render,
	screen,
	within,
} from '@testing-library/react';
import { afterEach, beforeAll, expect, test } from 'vitest';
import pkg from '../package.json';
import { stage as Development } from '../routes/dev/stage';

beforeAll( () => {
	// jsdom has no ResizeObserver; the @wordpress/ui tab list measures itself with one.
	globalThis.ResizeObserver ??= class {
		observe() {}
		unobserve() {}
		disconnect() {}
	};
} );
afterEach( cleanup );

// Renders the whole page with all icons; slow on a busy machine, so it gets more than the 5 s default.
test( 'the Development page shows Foundation, Components and Patterns', async () => {
	window.history.replaceState(
		null,
		'',
		'/wp-admin/admin.php?page=wpfair-redirect-dev-wp-admin'
	);
	render( <Development /> );
	expect( screen.getByText( '--fair-canvas' ) ).toBeTruthy();
	for ( const title of [
		'Error strong',
		'Font families',
		'Focus',
		'Breakpoints',
	] ) {
		// The contents list repeats the group titles, so look inside the tab only.
		expect(
			within( screen.getByRole( 'tabpanel' ) ).getByText( title )
		).toBeTruthy();
	}
	// The list follows once the groups have their anchors.
	expect(
		within(
			await screen.findByRole( 'navigation', { name: 'Sections' } )
		).getByRole( 'link', { name: 'Error strong' } )
	).toBeTruthy();

	fireEvent.click( screen.getByRole( 'tab', { name: 'Icons' } ) );
	expect( screen.getByText( 'moreVertical' ) ).toBeTruthy();
	fireEvent.change(
		screen.getByRole( 'searchbox', { name: 'Search icons' } ),
		{
			target: { value: 'trash' },
		}
	);
	expect( screen.getByText( 'trash' ) ).toBeTruthy();
	expect( screen.queryByText( 'moreVertical' ) ).toBeNull();

	fireEvent.click( screen.getByRole( 'tab', { name: 'Components' } ) );
	expect( screen.getByRole( 'button', { name: 'Export log' } ) ).toBeTruthy();

	fireEvent.click( screen.getByRole( 'tab', { name: 'Patterns' } ) );
	expect( screen.getByText( 'StatGrid, Stat' ) ).toBeTruthy();
}, 30000 );

test( 'only stylesheets count as side effects, so unused patterns stay out of the build', () => {
	expect( pkg.sideEffects ).toEqual( [ '*.scss', '*.css' ] );
} );
