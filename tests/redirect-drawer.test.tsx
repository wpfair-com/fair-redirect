// @vitest-environment jsdom
// The "Redirect this URL" drawer (#113): suggestions without a search, posts while searching, a pick
// fills the target URL. Search states (nothing found, error, older answers) are tested with PickList.
import apiFetch from '@wordpress/api-fetch';
import type { APIFetchOptions } from '@wordpress/api-fetch';
import {
	cleanup,
	fireEvent,
	render,
	screen,
	waitFor,
} from '@testing-library/react';
import { afterEach, expect, test, vi } from 'vitest';
import { RedirectDrawer } from '../routes/main/redirect-drawer';

const handler = vi.fn< ( options: APIFetchOptions ) => Promise< unknown > >();
apiFetch.setFetchHandler( ( options ) => handler( options ) );

afterEach( () => {
	cleanup();
	handler.mockReset();
} );

const suggestion = {
	id: 1,
	title: 'New page',
	url: 'https://example.com/new-page/',
	type: 'page',
	score: 90,
};

const open = (
	onRedirect = vi.fn<
		( target: string, postId: number, anyway: boolean ) => Promise< void >
	>( async () => {} )
) => {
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
	expect( screen.getByText( '90% similar' ) ).toBeTruthy();
	expect( screen.queryByRole( 'button', { name: /Redirect here/ } ) ).toBe(
		null
	);
} );

test( 'typing searches posts and pages instead of the suggestions', async () => {
	handler.mockResolvedValue( [
		{
			id: 7,
			title: 'Apple pie',
			url: 'https://example.com/apple-pie/',
		},
	] );
	open();
	await screen.findByText( 'New page' );
	fireEvent.change( field( 'Search posts and pages' ), {
		target: { value: 'apple' },
	} );
	expect( await screen.findByText( 'Apple pie' ) ).toBeTruthy();
	expect( String( handler.mock.calls[ 0 ][ 0 ].path ) ).toContain(
		'search=apple'
	);
	expect( screen.queryByText( 'New page' ) ).toBe( null );
	// Search results have no similarity.
	expect( screen.queryByText( /% similar/ ) ).toBe( null );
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
		expect( onRedirect ).toHaveBeenCalledWith( '/new-page/', 1, false )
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
		expect( onRedirect ).toHaveBeenCalledWith( '/somewhere-else', 0, false )
	);
} );

test( 'a failed redirect focuses its message and the next change of the target clears it (#184)', async () => {
	open(
		vi.fn( async () => {
			throw { code: 'x', message: 'The target does not exist.' };
		} )
	);
	fireEvent.change( field( 'Target URL' ), {
		target: { value: '/missing' },
	} );
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Create redirect' } )
	);
	const alert = await screen.findByRole( 'alert' );
	await waitFor( () =>
		expect( alert.ownerDocument.activeElement?.contains( alert ) ).toBe(
			true
		)
	);
	fireEvent.change( field( 'Target URL' ), {
		target: { value: '/found' },
	} );
	expect( screen.queryByRole( 'alert' ) ).toBeNull();
} );

test( 'a target that does not exist is named before saving, and Create anyway saves it (#181)', async () => {
	const onRedirect = vi.fn(
		async ( _t: string, _p: number, anyway: boolean ) => {
			if ( ! anyway ) {
				throw {
					code: 'wpfair_redirect_target_not_found',
					message:
						'/menu does not exist on this site, so visitors would land on an error page. Pick a post or page in the list, or create the redirect anyway.',
				};
			}
		}
	);
	open( onRedirect );
	await screen.findByText( 'New page' );
	fireEvent.change( field( 'Target URL' ), { target: { value: '/menu' } } );
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Create redirect' } )
	);
	expect( ( await screen.findByRole( 'alert' ) ).textContent ).toContain(
		'/menu does not exist on this site'
	);
	fireEvent.click( screen.getByRole( 'button', { name: 'Create anyway' } ) );
	await waitFor( () =>
		expect( onRedirect ).toHaveBeenLastCalledWith( '/menu', 0, true )
	);
} );

test( 'another target clears the warning, so Create anyway never saves an unchecked one (#181)', async () => {
	open(
		vi.fn( async () => {
			throw {
				code: 'wpfair_redirect_target_not_found',
				message: '/menu does not exist on this site.',
			};
		} )
	);
	await screen.findByText( 'New page' );
	fireEvent.change( field( 'Target URL' ), { target: { value: '/menu' } } );
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Create redirect' } )
	);
	await screen.findByRole( 'button', { name: 'Create anyway' } );
	fireEvent.change( field( 'Target URL' ), { target: { value: '/menus' } } );
	expect( screen.queryByRole( 'button', { name: 'Create anyway' } ) ).toBe(
		null
	);
	expect( screen.queryByRole( 'alert' ) ).toBe( null );
} );

// The save button waits for an answer; `@wordpress/ui` marks that with aria-disabled.
const busy = () =>
	screen
		.getByRole( 'button', { name: 'Create redirect' } )
		.getAttribute( 'aria-disabled' ) === 'true';

test( 'an answer that arrives after the target changed is dropped, so Create anyway saves only the checked target (#181)', async () => {
	let refuse: ( error: unknown ) => void = () => {};
	const onRedirect = vi.fn( ( _t: string, _p: number, anyway: boolean ) =>
		anyway
			? Promise.resolve()
			: new Promise< void >( ( _resolve, reject ) => {
					refuse = reject;
				} )
	);
	open( onRedirect );
	await screen.findByText( 'New page' );
	fireEvent.change( field( 'Target URL' ), {
		target: { value: '/missing-first' },
	} );
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Create redirect' } )
	);
	fireEvent.change( field( 'Target URL' ), {
		target: { value: '/missing-second' },
	} );
	expect( busy() ).toBe( true );
	refuse( {
		code: 'wpfair_redirect_target_not_found',
		message: '/missing-first does not exist on this site.',
	} );
	await waitFor( () => expect( busy() ).toBe( false ) );
	expect( screen.queryByRole( 'alert' ) ).toBe( null );
	expect( screen.queryByRole( 'button', { name: 'Create anyway' } ) ).toBe(
		null
	);

	// The answer for the current target binds Create anyway to the target that was checked.
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Create redirect' } )
	);
	refuse( {
		code: 'wpfair_redirect_target_not_found',
		message: '/missing-second does not exist on this site.',
	} );
	fireEvent.click(
		await screen.findByRole( 'button', { name: 'Create anyway' } )
	);
	await waitFor( () =>
		expect( onRedirect ).toHaveBeenLastCalledWith(
			'/missing-second',
			0,
			true
		)
	);
	expect( onRedirect ).toHaveBeenCalledTimes( 3 );
} );
