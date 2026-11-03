// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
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
test( 'the Development page shows Foundation, Components and Patterns', () => {
	window.history.replaceState(
		null,
		'',
		'/wp-admin/admin.php?page=fair-boilerplate-dev-wp-admin'
	);
	render( <Development /> );
	expect( screen.getByText( '--fair-canvas' ) ).toBeTruthy();
	for ( const title of [
		'Error strong',
		'Font families',
		'Focus',
		'Breakpoints',
	] ) {
		expect( screen.getByText( title ) ).toBeTruthy();
	}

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
