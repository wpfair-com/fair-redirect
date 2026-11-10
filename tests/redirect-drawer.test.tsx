// @vitest-environment jsdom
// The "Redirect this URL" drawer (#113): suggestions without a search, posts while searching, a pick
// fills the target URL.
import {
	cleanup,
	fireEvent,
	render,
	screen,
	waitFor,
} from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { api } from '../routes/main/api';
import { RedirectDrawer } from '../routes/main/redirect-drawer';

vi.mock( '../routes/main/api', async ( original ) => ( {
	...( await original< typeof import( '../routes/main/api' ) >() ),
	api: { searchPosts: vi.fn() },
} ) );

afterEach( () => {
	cleanup();
	vi.mocked( api.searchPosts ).mockReset();
} );

const suggestion = {
	id: 1,
	title: 'New page',
	url: 'https://example.com/new-page/',
	type: 'page',
	score: 90,
};

const open = ( onRedirect = vi.fn( async () => {} ) ) => {
	render(
		<RedirectDrawer
			urls={ [ '/old-page' ] }
			loadSuggestions={ async () => [ suggestion ] }
			onClose={ () => {} }
			onRedirect={ onRedirect }
		/>
	);
	return onRedirect;
};

const field = ( name: string ) =>
	screen.getByRole( 'textbox', { name } ) as HTMLInputElement;

test( 'without a search the suggestions are listed with their similarity', async () => {
	open();
	expect( await screen.findByText( 'New page' ) ).toBeTruthy();
	expect( screen.getByText( '/new-page/' ) ).toBeTruthy();
	expect( screen.getByText( '90 % similar' ) ).toBeTruthy();
	expect( screen.queryByRole( 'button', { name: /Redirect here/ } ) ).toBe(
		null
	);
} );

test( 'typing searches posts and pages instead of the suggestions', async () => {
	vi.mocked( api.searchPosts ).mockResolvedValue( [
		{
			id: 7,
			title: 'Apple pie',
			url: 'https://example.com/apple-pie/',
			subtype: 'post',
		},
	] );
	open();
	await screen.findByText( 'New page' );
	fireEvent.change( field( 'Search posts and pages' ), {
		target: { value: 'apple' },
	} );
	expect( await screen.findByText( 'Apple pie' ) ).toBeTruthy();
	expect( api.searchPosts ).toHaveBeenCalledWith( 'apple' );
	expect( screen.queryByText( 'New page' ) ).toBe( null );
	// Search results have no similarity.
	expect( screen.queryByText( /% similar/ ) ).toBe( null );
} );

test( 'a search without results says so', async () => {
	vi.mocked( api.searchPosts ).mockResolvedValue( [] );
	open();
	fireEvent.change( field( 'Search posts and pages' ), {
		target: { value: 'nothing' },
	} );
	expect(
		await screen.findByText( 'No post or page matches the search.' )
	).toBeTruthy();
} );

test( 'a picked post fills the target URL and the redirect follows the post', async () => {
	const onRedirect = open();
	fireEvent.click( await screen.findByText( 'New page' ) );
	expect( field( 'Target URL' ).value ).toBe( '/new-page/' );
	expect(
		screen
			.getByRole( 'button', { name: /New page/ } )
			.getAttribute( 'aria-pressed' )
	).toBe( 'true' );
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Create redirect' } )
	);
	await waitFor( () =>
		expect( onRedirect ).toHaveBeenCalledWith( '/new-page/', 1 )
	);
} );

test( 'a target typed after a pick is a plain URL', async () => {
	const onRedirect = open();
	fireEvent.click( await screen.findByText( 'New page' ) );
	fireEvent.change( field( 'Target URL' ), {
		target: { value: '/somewhere-else' },
	} );
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Create redirect' } )
	);
	await waitFor( () =>
		expect( onRedirect ).toHaveBeenCalledWith( '/somewhere-else', 0 )
	);
} );

type Row = { id: number; title: string; url: string; subtype: string };

test( 'an older search answer does not replace a newer one', async () => {
	let answerOld: ( rows: Row[] ) => void = () => {};
	vi.mocked( api.searchPosts ).mockImplementation( ( search: string ) =>
		search === 'old'
			? new Promise< Row[] >( ( resolve ) => {
					answerOld = resolve;
				} )
			: Promise.resolve( [
					{
						id: 3,
						title: 'Newer result',
						url: 'https://example.com/newer/',
						subtype: 'page',
					},
				] )
	);
	open();
	fireEvent.change( field( 'Search posts and pages' ), {
		target: { value: 'old' },
	} );
	await waitFor( () =>
		expect( api.searchPosts ).toHaveBeenCalledWith( 'old' )
	);
	fireEvent.change( field( 'Search posts and pages' ), {
		target: { value: 'newer' },
	} );
	expect( await screen.findByText( 'Newer result' ) ).toBeTruthy();
	answerOld( [
		{
			id: 2,
			title: 'Older result',
			url: 'https://example.com/older/',
			subtype: 'page',
		},
	] );
	await new Promise( ( resolve ) => setTimeout( resolve, 50 ) );
	expect( screen.queryByText( 'Older result' ) ).toBe( null );
	expect( screen.getByText( 'Newer result' ) ).toBeTruthy();
} );
