// @vitest-environment jsdom
// Helpers backported from Fair Redirect (#104): loadAll, runBatches, download, useCached, Select, EditDrawer.
import {
	cleanup,
	fireEvent,
	render,
	screen,
	waitFor,
	within,
} from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import type { APIFetchOptions } from '@wordpress/api-fetch';
import { useState } from '@wordpress/element';
import { afterEach, expect, test, vi } from 'vitest';
import {
	EditDrawer,
	Select,
	clearCache,
	download,
	loadAll,
	runBatches,
	useCached,
} from '../src/patterns';

afterEach( () => {
	cleanup();
	clearCache();
} );

test( 'loadAll reads pages until a short one', async () => {
	const paths: string[] = [];
	apiFetch.setFetchHandler( async ( options: APIFetchOptions ) => {
		paths.push( options.path ?? '' );
		const page = Number(
			/[&?]page=(\d+)/.exec( options.path ?? '' )?.[ 1 ]
		);
		return page < 3 ? [ page, page ] : [ page ];
	} );
	expect( await loadAll< number >( '/x/v1/items?status=draft', 2 ) ).toEqual(
		[ 1, 1, 2, 2, 3 ]
	);
	expect( paths[ 0 ] ).toMatch(
		/^\/x\/v1\/items\?status=draft&per_page=2&page=1/
	);
	expect( paths ).toHaveLength( 3 );
} );

test( 'runBatches runs until done, passes the offset on and reports each batch', async () => {
	const offsets: number[] = [];
	const progress = vi.fn();
	const all = await runBatches( async ( offset ) => {
		offsets.push( offset );
		return { next: offset + 10, done: offset >= 20, items: offset };
	}, progress );
	expect( offsets ).toEqual( [ 0, 10, 20 ] );
	expect( all.map( ( batch ) => batch.items ) ).toEqual( [ 0, 10, 20 ] );
	expect( progress ).toHaveBeenCalledTimes( 3 );
	// A job that never says done, or does not move on, is an error, not a result.
	await expect(
		runBatches(
			async ( offset ) => ( { next: offset + 1, done: false } ),
			undefined,
			4
		)
	).rejects.toThrow( 'The job did not finish.' );
	await expect(
		runBatches( async () => ( { next: 0, done: false } ) )
	).rejects.toThrow( 'The job did not move on.' );
} );

test( 'download saves through a temporary link', () => {
	const createObjectURL = vi.fn( () => 'blob:x' );
	const revokeObjectURL = vi.fn();
	Object.assign( URL, { createObjectURL, revokeObjectURL } );
	const click = vi
		.spyOn( HTMLAnchorElement.prototype, 'click' )
		.mockImplementation( () => {} );
	vi.useFakeTimers();
	download( 'items.csv', 'text/csv', 'a,b\n' );
	expect( click ).toHaveBeenCalled();
	expect( revokeObjectURL ).not.toHaveBeenCalled();
	vi.runAllTimers();
	vi.useRealTimers();
	expect( revokeObjectURL ).toHaveBeenCalledWith( 'blob:x' );
	expect( document.querySelector( 'a[download]' ) ).toBeNull();
	click.mockRestore();
} );

function Cached( { loader }: { loader: () => Promise< string > } ) {
	const { data, loading, error } = useCached( 'demo', loader );
	return <p>{ loading ? 'loading' : error || data }</p>;
}

test( 'useCached shows cached data at once on the next mount and refreshes quietly', async () => {
	let value = 'first';
	const loader = vi.fn( async () => value );
	render( <Cached loader={ loader } /> );
	expect( screen.getByText( 'loading' ) ).toBeTruthy();
	await screen.findByText( 'first' );
	cleanup();

	value = 'second';
	render( <Cached loader={ loader } /> );
	// No skeleton: the cached value shows while the refresh runs.
	expect( screen.getByText( 'first' ) ).toBeTruthy();
	await screen.findByText( 'second' );
} );

test( 'useCached shows the error of a failed load', async () => {
	render(
		<Cached
			loader={ async () => {
				throw { code: 'x', message: 'The server did not answer.' };
			} }
		/>
	);
	await screen.findByText( 'The server did not answer.' );
} );

function Drawer( {
	onSave,
	dirty,
}: {
	onSave: () => Promise< void >;
	dirty?: boolean;
} ) {
	const [ open, setOpen ] = useState( true );
	// Changed through a button, like a select of `@wordpress/ui` that fires no change event.
	const [ status, setStatus ] = useState( 'draft' );
	return (
		<>
			<p>{ open ? 'open' : 'closed' }</p>
			<EditDrawer
				open={ open }
				title="Edit item"
				saveLabel="Save item"
				dirty={ dirty }
				values={ { status } }
				onClose={ () => setOpen( false ) }
				onSave={ onSave }
			>
				<input aria-label="Title" />
				<button type="button" onClick={ () => setStatus( 'active' ) }>
					Activate
				</button>
			</EditDrawer>
		</>
	);
}

test( 'EditDrawer keeps a failed save open with its message and closes after a good one', async () => {
	const onSave = vi
		.fn()
		.mockRejectedValueOnce( {
			code: 'x',
			message: 'The title is missing.',
		} )
		.mockResolvedValueOnce( undefined );
	render( <Drawer onSave={ onSave } /> );
	fireEvent.click(
		await screen.findByRole( 'button', { name: 'Save item' } )
	);
	await screen.findByText( 'The title is missing.' );
	expect( screen.getByText( 'open' ) ).toBeTruthy();
	fireEvent.click( screen.getByRole( 'button', { name: 'Save item' } ) );
	await waitFor( () => expect( screen.getByText( 'closed' ) ).toBeTruthy() );
} );

test( "EditDrawer focuses a failed save's message and clears it on the next change (#193)", async () => {
	const onSave = vi.fn().mockRejectedValue( {
		code: 'x',
		message: 'The title is missing.',
	} );
	render( <Drawer onSave={ onSave } /> );
	fireEvent.click(
		await screen.findByRole( 'button', { name: 'Save item' } )
	);
	const focused = () => {
		const alert = screen.getByRole( 'alert' );
		return !! alert.ownerDocument.activeElement?.contains( alert );
	};
	await screen.findByRole( 'alert' );
	await waitFor( () => expect( focused() ).toBe( true ) );
	// The same message again still takes focus back from the button.
	const save = screen.getByRole( 'button', { name: 'Save item' } );
	save.focus();
	fireEvent.click( save );
	await waitFor( () => expect( focused() ).toBe( true ) );
	fireEvent.change( screen.getByLabelText( 'Title' ), {
		target: { value: 'Hello' },
	} );
	expect( screen.queryByRole( 'alert' ) ).toBeNull();
	// A new object with the same values on every render keeps the message.
	fireEvent.click( save );
	await screen.findByRole( 'alert' );
	fireEvent.click( screen.getByRole( 'button', { name: 'Activate' } ) );
	await waitFor( () => expect( screen.queryByRole( 'alert' ) ).toBeNull() );
} );

function Keyed( { name }: { name: string } ) {
	const { data } = useCached( name, () =>
		name === 'slow'
			? new Promise< string >( ( resolve ) =>
					setTimeout( () => resolve( 'slow rows' ), 50 )
				)
			: Promise.resolve( 'fast rows' )
	);
	return <p>{ data ?? 'nothing' }</p>;
}

test( 'useCached ignores a slower answer for a key that is no longer shown', async () => {
	const { rerender } = render( <Keyed name="slow" /> );
	rerender( <Keyed name="fast" /> );
	await screen.findByText( 'fast rows' );
	await new Promise( ( resolve ) => setTimeout( resolve, 80 ) );
	expect( screen.getByText( 'fast rows' ) ).toBeTruthy();
} );

function SaveDuringRefresh() {
	const { data, setData, loading } = useCached(
		'items',
		() =>
			new Promise< string >( ( resolve ) =>
				setTimeout( () => resolve( 'before the save' ), 50 )
			)
	);
	return (
		<>
			<p>{ loading ? 'loading' : data }</p>
			<button onClick={ () => setData( 'saved' ) }>save</button>
		</>
	);
}

test( 'useCached keeps a save made while a refresh runs', async () => {
	render( <SaveDuringRefresh /> );
	fireEvent.click( screen.getByText( 'save' ) );
	expect( screen.getByText( 'saved' ) ).toBeTruthy();
	await new Promise( ( resolve ) => setTimeout( resolve, 80 ) );
	expect( screen.getByText( 'saved' ) ).toBeTruthy();
} );

test( 'EditDrawer cannot be closed while it saves', async () => {
	let finish: () => void = () => {};
	const onSave = vi.fn(
		() => new Promise< void >( ( resolve ) => ( finish = resolve ) )
	);
	render( <Drawer onSave={ onSave } /> );
	fireEvent.click(
		await screen.findByRole( 'button', { name: 'Save item' } )
	);
	const cancel = screen.getByRole( 'button', { name: 'Cancel' } );
	expect(
		cancel.hasAttribute( 'disabled' ) ||
			cancel.getAttribute( 'aria-disabled' ) === 'true'
	).toBe( true );
	fireEvent.keyDown( cancel.ownerDocument.activeElement ?? cancel, {
		key: 'Escape',
	} );
	expect( screen.getByText( 'open' ) ).toBeTruthy();
	finish();
	await waitFor( () => expect( screen.getByText( 'closed' ) ).toBeTruthy() );
} );

function Pick() {
	const [ value, setValue ] = useState( 'b' );
	return (
		<>
			<p>value: { value }</p>
			<Select
				label="Letter"
				value={ value }
				onChange={ setValue }
				items={ [
					{ value: 'a', label: 'A' },
					{ value: 'b', label: 'B' },
				] }
			/>
		</>
	);
}

test( 'Select shows the item of a string value', () => {
	render( <Pick /> );
	expect(
		screen.getByRole( 'combobox', { name: 'Letter' } ).textContent
	).toContain( 'B' );
	expect( screen.getByText( 'value: b' ) ).toBeTruthy();
} );

// True when the browser would warn before the page is left.
const leaves = () => {
	const event = new Event( 'beforeunload', { cancelable: true } );
	window.dispatchEvent( event );
	return event.defaultPrevented;
};

test( 'EditDrawer without changes closes at once on Escape and Cancel (#136)', async () => {
	render( <Drawer onSave={ vi.fn() } /> );
	expect( leaves() ).toBe( false );
	fireEvent.keyDown( await screen.findByRole( 'dialog' ), {
		key: 'Escape',
	} );
	await waitFor( () => expect( screen.getByText( 'closed' ) ).toBeTruthy() );
	expect( screen.queryByRole( 'alertdialog' ) ).toBeNull();
	cleanup();
	render( <Drawer onSave={ vi.fn() } /> );
	fireEvent.click( await screen.findByRole( 'button', { name: 'Cancel' } ) );
	await waitFor( () => expect( screen.getByText( 'closed' ) ).toBeTruthy() );
	expect( screen.queryByRole( 'alertdialog' ) ).toBeNull();
} );

test( 'EditDrawer with changes asks on Escape and the X; Keep editing stays, Discard closes (#136)', async () => {
	const onSave = vi.fn();
	render( <Drawer onSave={ onSave } dirty /> );
	expect( leaves() ).toBe( true );
	fireEvent.keyDown( await screen.findByRole( 'dialog' ), {
		key: 'Escape',
	} );
	const ask = await screen.findByRole( 'alertdialog' );
	expect( ask.textContent ).toContain( 'Discard changes?' );
	expect( ask.textContent ).toContain(
		'Your changes are not saved and will be lost.'
	);
	fireEvent.click(
		within( ask ).getByRole( 'button', { name: 'Keep editing' } )
	);
	await waitFor( () =>
		expect( screen.queryByRole( 'alertdialog' ) ).toBeNull()
	);
	expect( screen.getByText( 'open' ) ).toBeTruthy();

	fireEvent.click(
		within( screen.getByRole( 'dialog' ) ).getByRole( 'button', {
			name: 'Close',
		} )
	);
	fireEvent.click(
		within( await screen.findByRole( 'alertdialog' ) ).getByRole(
			'button',
			{ name: 'Discard changes' }
		)
	);
	await waitFor( () => expect( screen.getByText( 'closed' ) ).toBeTruthy() );
	expect( onSave ).not.toHaveBeenCalled();
	expect( leaves() ).toBe( false );
} );
