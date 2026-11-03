// @vitest-environment jsdom
import {
	cleanup,
	fireEvent,
	render,
	screen,
	waitFor,
} from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import type { APIFetchOptions } from '@wordpress/api-fetch';
import { select } from '@wordpress/data';
import { store as noticesStore } from '@wordpress/notices';
import { afterEach, beforeEach, expect, test } from 'vitest';
import { stage as Main } from '../routes/main/stage';
import type { StoredSettings } from '../routes/main/settings';

const ADMIN_URL = '/wp-admin/admin.php?page=fair-boilerplate-wp-admin';

// jsdom has no ResizeObserver; the @wordpress/ui tab list measures itself with one.
globalThis.ResizeObserver ??= class {
	observe() {}
	unobserve() {}
	disconnect() {}
};

// @wordpress/ui buttons may mark the disabled state with aria-disabled instead of the attribute.
const isDisabled = ( element: HTMLElement ) =>
	element.hasAttribute( 'disabled' ) ||
	element.getAttribute( 'aria-disabled' ) === 'true';

// A fake /wp/v2/settings: `stored` is the option, `fail` makes the next requests of a method fail.
let stored: StoredSettings;
let fail: { GET?: boolean; POST?: boolean };
let posted: unknown[];
const handler = async ( options: APIFetchOptions ) => {
	const method = ( options.method ?? 'GET' ) as 'GET' | 'POST';
	if ( fail[ method ] ) {
		throw {
			code: 'rest_invalid_param',
			message: 'Invalid parameter(s): fair_boilerplate_settings',
		};
	}
	if ( method === 'POST' ) {
		const data = options.data as {
			fair_boilerplate_settings: StoredSettings;
		};
		posted.push( data );
		stored = data.fair_boilerplate_settings;
	}
	return { fair_boilerplate_settings: stored };
};

const save = () => screen.getByRole( 'button', { name: 'Save changes' } );
const discard = () => screen.getByRole( 'button', { name: 'Discard changes' } );
const perPage = () =>
	screen.getByRole( 'spinbutton', {
		name: 'Items per page',
	} ) as HTMLInputElement;
const status = () =>
	screen
		.getAllByRole( 'status' )
		.map( ( node ) => node.textContent )
		.find( ( text ) => /unsaved/.test( text ?? '' ) );
const snackbars = () =>
	select( noticesStore )
		.getNotices()
		.map( ( notice ) => notice.content );

beforeEach( async () => {
	stored = { show_stats: true, per_page: 20 };
	fail = {};
	posted = [];
	apiFetch.setFetchHandler( handler );
	window.history.replaceState( null, '', `${ ADMIN_URL }&tab=settings` );
	render( <Main /> );
	await screen.findByRole( 'spinbutton', { name: 'Items per page' } );
} );
afterEach( cleanup );

test( 'the form shows what WordPress stored', async () => {
	cleanup();
	stored = { show_stats: false, per_page: 35 };
	render( <Main /> );
	await waitFor( () => expect( perPage().value ).toBe( '35' ) );
	expect(
		screen
			.getByRole( 'switch', { name: 'Show stats' } )
			.getAttribute( 'aria-checked' )
	).toBe( 'false' );
} );

test( 'Save stores the option, reports it and Discard restores the saved state', async () => {
	fireEvent.change( perPage(), { target: { value: '50' } } );
	fireEvent.click( save() );
	await waitFor( () => expect( status() ).toBe( 'No unsaved changes.' ) );
	expect( posted ).toEqual( [
		{ fair_boilerplate_settings: { show_stats: true, per_page: 50 } },
	] );
	expect( snackbars() ).toContain( 'Settings saved.' );

	fireEvent.change( perPage(), { target: { value: '30' } } );
	fireEvent.click( discard() );
	expect( status() ).toBe( 'No unsaved changes.' );
	expect( perPage().value ).toBe( '50' );
} );

test( 'a failed save keeps the changes and says what happened', async () => {
	fail.POST = true;
	fireEvent.change( perPage(), { target: { value: '50' } } );
	fireEvent.click( save() );
	expect(
		( await screen.findByText( 'The settings were not saved.' ) )
			.textContent
	).toBeTruthy();
	expect(
		screen.getByText( 'Invalid parameter(s): fair_boilerplate_settings' )
	).toBeTruthy();
	expect( status() ).toBe( '1 unsaved change' );
	expect( perPage().value ).toBe( '50' );

	fail.POST = false;
	fireEvent.click( screen.getByRole( 'button', { name: 'Try again' } ) );
	await waitFor( () => expect( status() ).toBe( 'No unsaved changes.' ) );
	expect( screen.queryByText( 'The settings were not saved.' ) ).toBeNull();
} );

test( 'Try again after a failed save does not send an invalid value', async () => {
	fail.POST = true;
	fireEvent.change( perPage(), { target: { value: '50' } } );
	fireEvent.click( save() );
	await screen.findByText( 'The settings were not saved.' );
	fail.POST = false;
	fireEvent.change( perPage(), { target: { value: '1e2' } } );
	fireEvent.click( screen.getByRole( 'button', { name: 'Try again' } ) );
	await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
	expect( posted ).toEqual( [] );
	expect( stored.per_page ).toBe( 20 );
} );

test( 'typing while a save runs keeps the newer input', async () => {
	let release = () => {};
	const reply = new Promise< void >( ( resolve ) => ( release = resolve ) );
	apiFetch.setFetchHandler( async ( options: APIFetchOptions ) => {
		if ( options.method === 'POST' ) {
			await reply;
			stored = (
				options.data as { fair_boilerplate_settings: StoredSettings }
			 ).fair_boilerplate_settings;
		}
		return { fair_boilerplate_settings: stored };
	} );
	fireEvent.change( perPage(), { target: { value: '50' } } );
	fireEvent.click( save() );
	fireEvent.change( perPage(), { target: { value: '60' } } );
	release();
	await waitFor( () => expect( status() ).toBe( '1 unsaved change' ) );
	expect( perPage().value ).toBe( '60' );
	fireEvent.click( discard() );
	expect( perPage().value ).toBe( '50' );
} );

test( 'a failed load offers to try again', async () => {
	cleanup();
	fail.GET = true;
	render( <Main /> );
	expect(
		await screen.findByText(
			'The settings could not be loaded. Check your connection and try again.'
		)
	).toBeTruthy();
	fail.GET = false;
	fireEvent.click( screen.getByRole( 'button', { name: 'Try again' } ) );
	await waitFor( () => expect( perPage().value ).toBe( '20' ) );
} );

test( 'an invalid value disables Save, keeps Discard and explains the error', () => {
	fireEvent.change( perPage(), { target: { value: '0' } } );
	expect( screen.getByRole( 'alert' ).textContent ).toBe(
		'Enter a whole number from 1 to 100.'
	);
	expect( isDisabled( save() ) ).toBe( true );
	expect( isDisabled( discard() ) ).toBe( false );

	fireEvent.click( discard() );
	expect( screen.queryByRole( 'alert' ) ).toBeNull();
	expect( perPage().value ).toBe( '20' );
} );

test( 'selecting a tab writes it to the URL', () => {
	fireEvent.click( screen.getByRole( 'tab', { name: 'Overview' } ) );
	expect( new URLSearchParams( window.location.search ).get( 'tab' ) ).toBe(
		'overview'
	);
} );

test( 'Documentation and Support open in a new tab and say so', () => {
	for ( const name of [ 'Documentation', 'Support' ] ) {
		// The accessible name carries the new-tab notice of @wordpress/ui Link.
		const link = screen.getByRole( 'link', {
			name: new RegExp( `^${ name }\\s*\\(opens in a new tab\\)$` ),
		} );
		expect( link.getAttribute( 'target' ) ).toBe( '_blank' );
	}
} );

test( 'tab clicks move the highlighted admin submenu entry', () => {
	document.body.insertAdjacentHTML(
		'beforeend',
		`<ul id="adminmenu"><li><ul class="wp-submenu">
			<li><a href="${ ADMIN_URL }">Overview</a></li>
			<li class="current"><a class="current" href="${ ADMIN_URL }&tab=settings">Settings</a></li>
		</ul></li></ul>`
	);
	const current = () =>
		document.querySelector( '#adminmenu a.current' )?.textContent;

	fireEvent.click( screen.getByRole( 'tab', { name: 'Overview' } ) );
	expect( current() ).toBe( 'Overview' );
	fireEvent.click( screen.getByRole( 'tab', { name: 'Settings' } ) );
	expect( current() ).toBe( 'Settings' );
	document.getElementById( 'adminmenu' )?.remove();
} );
