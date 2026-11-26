// @vitest-environment jsdom
// Pick list (#141): suggestions without a search, posts while searching, a pick marks the row, "nothing
// found" only once the answer is there, and an older answer never replaces a newer one.
import apiFetch from '@wordpress/api-fetch';
import type { APIFetchOptions } from '@wordpress/api-fetch';
import {
	act,
	cleanup,
	fireEvent,
	render,
	screen,
	waitFor,
} from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { PickList } from '../src/patterns';
import type { PickItem } from '../src/patterns';

const handler = vi.fn< ( options: APIFetchOptions ) => Promise< unknown > >();
apiFetch.setFetchHandler( ( options ) => handler( options ) );

afterEach( () => {
	cleanup();
	handler.mockReset();
} );

const suggestion: PickItem = {
	id: 1,
	title: 'New page',
	url: 'https://example.com/new-page/',
	badge: '90 % similar',
};

const searchOf = ( options: APIFetchOptions ) =>
	new URLSearchParams( String( options.path ).split( '?' )[ 1 ] ).get(
		'search'
	);

const type = ( value: string ) =>
	fireEvent.change(
		screen.getByRole( 'textbox', { name: 'Search posts and pages' } ),
		{ target: { value } }
	);

test( 'without a search the suggestions are listed with title, path and badge', () => {
	render(
		<PickList
			picked={ 0 }
			onPick={ () => {} }
			suggestions={ [ suggestion ] }
		/>
	);
	expect( screen.getByText( 'New page' ) ).toBeTruthy();
	expect( screen.getByText( '/new-page/' ) ).toBeTruthy();
	expect( screen.getByText( '90 % similar' ) ).toBeTruthy();
	expect( handler ).not.toHaveBeenCalled();
} );

test( 'typing searches posts and pages instead of the suggestions', async () => {
	handler.mockResolvedValue( [
		{
			id: 7,
			title: 'Apple pie &amp; It&#8217;s',
			url: 'https://example.com/apple-pie/',
		},
	] );
	render(
		<PickList
			picked={ 0 }
			onPick={ () => {} }
			suggestions={ [ suggestion ] }
		/>
	);
	type( 'a' );
	// One letter is no search yet.
	expect( screen.getByText( 'New page' ) ).toBeTruthy();
	type( 'apple' );
	// Titles come with HTML entities and show as text.
	expect( await screen.findByText( 'Apple pie & It’s' ) ).toBeTruthy();
	expect( handler ).toHaveBeenCalledTimes( 1 );
	expect( searchOf( handler.mock.calls[ 0 ][ 0 ] ) ).toBe( 'apple' );
	expect( screen.queryByText( 'New page' ) ).toBe( null );
	expect( screen.getByRole( 'status' ).textContent ).toBe(
		'1 post or page found.'
	);
} );

test( 'choosing an item hands it over and marks it', () => {
	const onPick = vi.fn();
	const { rerender } = render(
		<PickList
			picked={ 0 }
			onPick={ onPick }
			suggestions={ [ suggestion ] }
		/>
	);
	const row = screen.getByRole( 'button', { name: /New page/ } );
	expect( row.getAttribute( 'aria-pressed' ) ).toBe( 'false' );
	fireEvent.click( row );
	expect( onPick ).toHaveBeenCalledWith( suggestion );
	rerender(
		<PickList
			picked={ 1 }
			onPick={ onPick }
			suggestions={ [ suggestion ] }
		/>
	);
	expect(
		screen
			.getByRole( 'button', { name: /New page/ } )
			.getAttribute( 'aria-pressed' )
	).toBe( 'true' );
} );

test( 'nothing found shows only after the search answered', async () => {
	let answer: ( rows: PickItem[] ) => void = () => {};
	handler.mockImplementation(
		() =>
			new Promise( ( resolve ) => {
				answer = resolve;
			} )
	);
	render( <PickList picked={ 0 } onPick={ () => {} } /> );
	type( 'nothing' );
	await waitFor( () => expect( handler ).toHaveBeenCalled() );
	expect( screen.queryByText( 'No post or page matches the search.' ) ).toBe(
		null
	);
	await act( async () => answer( [] ) );
	expect(
		screen.getByText( 'No post or page matches the search.' )
	).toBeTruthy();
} );

test( 'loading suggestions show a skeleton; none give the caller’s reason', () => {
	const { rerender, container } = render(
		<PickList picked={ 0 } onPick={ () => {} } suggestions={ null } />
	);
	expect( container.querySelector( '.fair-skeleton' ) ).toBeTruthy();
	rerender(
		<PickList
			picked={ 0 }
			onPick={ () => {} }
			suggestions={ [] }
			noSuggestions="No similar post."
		/>
	);
	expect( screen.getByText( 'No similar post.' ) ).toBeTruthy();
} );

test( 'an older search answer does not replace a newer one', async () => {
	let answerOld: ( rows: PickItem[] ) => void = () => {};
	handler.mockImplementation( ( options ) =>
		searchOf( options ) === 'old'
			? new Promise( ( resolve ) => {
					answerOld = resolve;
				} )
			: Promise.resolve( [
					{
						id: 3,
						title: 'Newer result',
						url: 'https://example.com/newer/',
					},
				] )
	);
	render( <PickList picked={ 0 } onPick={ () => {} } /> );
	type( 'old' );
	await waitFor( () => expect( handler ).toHaveBeenCalled() );
	type( 'newer' );
	expect( await screen.findByText( 'Newer result' ) ).toBeTruthy();
	await act( async () =>
		answerOld( [
			{ id: 2, title: 'Older result', url: 'https://example.com/older/' },
		] )
	);
	expect( screen.queryByText( 'Older result' ) ).toBe( null );
	expect( screen.getByText( 'Newer result' ) ).toBeTruthy();
} );

test( 'a failed search says so with the reason and a retry, not "nothing found"', async () => {
	handler.mockRejectedValueOnce( {
		code: 'internal_server_error',
		message: 'There has been a critical error on this website.',
	} );
	handler.mockResolvedValueOnce( [
		{ id: 4, title: 'Apple', url: 'https://example.com/apple/' },
	] );
	render( <PickList picked={ 0 } onPick={ () => {} } /> );
	type( 'apple' );
	expect(
		await screen.findByText( 'Posts and pages could not be searched.' )
	).toBeTruthy();
	expect(
		screen.getByText( 'There has been a critical error on this website.' )
	).toBeTruthy();
	expect( screen.queryByText( 'No post or page matches the search.' ) ).toBe(
		null
	);
	fireEvent.click( screen.getByRole( 'button', { name: 'Try again' } ) );
	expect( await screen.findByText( 'Apple' ) ).toBeTruthy();
	expect( handler ).toHaveBeenCalledTimes( 2 );
	expect(
		screen.queryByText( 'Posts and pages could not be searched.' )
	).toBe( null );
} );

test( 'while a new search runs, a skeleton replaces the last answers', async () => {
	let answerBanana: ( rows: PickItem[] ) => void = () => {};
	handler.mockImplementation( ( options ) =>
		searchOf( options ) === 'apple'
			? Promise.resolve( [
					{ id: 5, title: 'Apple', url: 'https://example.com/a/' },
				] )
			: new Promise( ( resolve ) => {
					answerBanana = resolve;
				} )
	);
	const { container } = render(
		<PickList picked={ 0 } onPick={ () => {} } />
	);
	type( 'apple' );
	// A slow first search shows the skeleton, not a blank area.
	expect( container.querySelector( '.fair-skeleton' ) ).toBeTruthy();
	expect( await screen.findByText( 'Apple' ) ).toBeTruthy();
	expect( container.querySelector( '.fair-skeleton' ) ).toBe( null );
	type( 'banana' );
	expect( screen.queryByText( 'Apple' ) ).toBe( null );
	expect( screen.queryByRole( 'button', { name: /Apple/ } ) ).toBe( null );
	expect( container.querySelector( '.fair-skeleton' ) ).toBeTruthy();
	await waitFor( () => expect( handler ).toHaveBeenCalledTimes( 2 ) );
	await act( async () =>
		answerBanana( [
			{ id: 6, title: 'Banana', url: 'https://example.com/b/' },
		] )
	);
	expect( screen.getByText( 'Banana' ) ).toBeTruthy();
	expect( container.querySelector( '.fair-skeleton' ) ).toBe( null );
} );
