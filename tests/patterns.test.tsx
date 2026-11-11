// @vitest-environment jsdom
import {
	cleanup,
	fireEvent,
	render,
	screen,
	waitFor,
} from '@testing-library/react';
import { useState } from '@wordpress/element';
import { afterEach, beforeAll, expect, test, vi } from 'vitest';
import {
	CopyField,
	DangerAction,
	FactList,
	PluginPage,
	ViewState,
	useConfirmAction,
	useGoToTab,
} from '../src/patterns';
import type { ViewStateKind } from '../src/patterns';

beforeAll( () => {
	// jsdom has no ResizeObserver; the @wordpress/ui tab list measures itself with one.
	globalThis.ResizeObserver ??= class {
		observe() {}
		unobserve() {}
		disconnect() {}
	};
} );
afterEach( cleanup );

function States() {
	const [ state, setState ] = useState< ViewStateKind >( 'loading' );
	return (
		<>
			<button onClick={ () => setState( 'empty' ) }>to empty</button>
			<button onClick={ () => setState( 'error' ) }>to error</button>
			<ViewState state={ state } onRecover={ () => setState( 'ready' ) }>
				<p>Content</p>
			</ViewState>
		</>
	);
}

test( 'ViewState shows loading, empty and error in place of the content and recovers', () => {
	render( <States /> );
	expect( screen.getByRole( 'status' ).textContent ).toBe( 'Loading…' );
	expect(
		screen.getByText( 'Content' ).closest( '[hidden]' )
	).not.toBeNull();

	fireEvent.click( screen.getByText( 'to empty' ) );
	fireEvent.click( screen.getByRole( 'button', { name: 'Create item' } ) );
	expect( screen.getByText( 'Content' ).closest( '[hidden]' ) ).toBeNull();

	fireEvent.click( screen.getByText( 'to error' ) );
	expect( screen.getByRole( 'alert' ) ).toBeTruthy();
	fireEvent.click( screen.getByRole( 'button', { name: 'Try again' } ) );
	expect( screen.queryByRole( 'alert' ) ).toBeNull();
} );

test( 'DangerAction confirms only after the word is typed', async () => {
	const onConfirm = vi.fn();
	render(
		<DangerAction
			title="Reset settings"
			actionLabel="Reset settings"
			confirmWord="RESET"
			onConfirm={ onConfirm }
		/>
	);
	fireEvent.click( screen.getByRole( 'button', { name: 'Reset settings' } ) );
	const dialog = await screen.findByRole( 'alertdialog' );
	const confirm = () =>
		fireEvent.click(
			[ ...dialog.querySelectorAll( 'button' ) ].find(
				( b ) => b.textContent === 'Reset settings'
			) as HTMLButtonElement
		);

	confirm();
	await screen.findByText( 'Type RESET to confirm.' );
	expect( onConfirm ).not.toHaveBeenCalled();

	const field = screen.getByRole( 'textbox', {
		name: 'Type “RESET” to confirm',
	} );
	// Another word is refused; the same word in any case and with spaces around it counts (#107).
	fireEvent.change( field, { target: { value: 'RESETS' } } );
	confirm();
	await waitFor( () =>
		expect(
			screen.getAllByText( 'Type RESET to confirm.' ).length
		).toBeGreaterThan( 0 )
	);
	expect( onConfirm ).not.toHaveBeenCalled();
	fireEvent.change( field, { target: { value: ' Reset ' } } );
	confirm();
	await waitFor( () => expect( onConfirm ).toHaveBeenCalledTimes( 1 ) );
} );

function GoToSecond() {
	const goTo = useGoToTab();
	return <button onClick={ () => goTo( 'second' ) }>Go to second</button>;
}

test( 'useGoToTab switches the tab from inside the content', () => {
	window.history.replaceState( null, '', '/wp-admin/admin.php?page=x' );
	render(
		<PluginPage
			title="Title"
			tabs={ [
				{ id: 'first', label: 'First', content: <GoToSecond /> },
				{ id: 'second', label: 'Second', content: 'Second content' },
			] }
		/>
	);
	fireEvent.click( screen.getByRole( 'button', { name: 'Go to second' } ) );
	expect( screen.getByRole( 'tab', { selected: true } ).textContent ).toBe(
		'Second'
	);
	expect( new URLSearchParams( window.location.search ).get( 'tab' ) ).toBe(
		'second'
	);
} );

test( 'FactList renders each pair as term and value', () => {
	const { container } = render(
		<FactList
			items={ [
				[ 'Items', '128' ],
				[ 'Version', '0.1.0' ],
			] }
		/>
	);
	expect(
		[ ...container.querySelectorAll( 'dt' ) ].map( ( n ) => n.textContent )
	).toEqual( [ 'Items', 'Version' ] );
	expect(
		[ ...container.querySelectorAll( 'dd' ) ].map( ( n ) => n.textContent )
	).toEqual( [ '128', '0.1.0' ] );
} );

test( 'CopyField copies its value and says so', async () => {
	const writeText = vi.fn().mockResolvedValue( undefined );
	Object.assign( navigator, { clipboard: { writeText } } );
	render(
		<CopyField label="Webhook URL" value="https://example.com/hook" />
	);
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Copy Webhook URL' } )
	);
	await waitFor( () =>
		expect( screen.getByRole( 'status' ).textContent ).toBe( 'Copied.' )
	);
	expect( writeText ).toHaveBeenCalledWith( 'https://example.com/hook' );
} );

type Row = { id: number };

function RowActions( { onDelete }: { onDelete: ( items: Row[] ) => void } ) {
	const del = useConfirmAction< Row >(
		{
			id: 'delete',
			label: 'Delete',
			isDestructive: true,
			supportsBulk: true,
		},
		( items ) => ( {
			title: `Delete ${ items.length } items?`,
			confirmLabel: 'Delete items',
			irreversible: true,
			onConfirm: () => onDelete( items ),
		} )
	);
	return (
		<>
			<button onClick={ () => del.action.callback( [ { id: 1 } ] ) }>
				one
			</button>
			<button
				onClick={ () =>
					del.action.callback( [ { id: 2 }, { id: 3 } ] )
				}
			>
				two
			</button>
			{ del.element }
		</>
	);
}

test( 'useConfirmAction asks for the selected items and passes them on', async () => {
	const onDelete = vi.fn();
	render( <RowActions onDelete={ onDelete } /> );

	fireEvent.click( screen.getByText( 'one' ) );
	let dialog = await screen.findByRole( 'alertdialog' );
	expect( dialog.textContent ).toContain( 'Delete 1 items?' );
	fireEvent.click( screen.getByRole( 'button', { name: 'Cancel' } ) );
	await waitFor( () =>
		expect( screen.queryByRole( 'alertdialog' ) ).toBeNull()
	);
	expect( onDelete ).not.toHaveBeenCalled();

	fireEvent.click( screen.getByText( 'two' ) );
	dialog = await screen.findByRole( 'alertdialog' );
	expect( dialog.textContent ).toContain( 'Delete 2 items?' );
	fireEvent.click( screen.getByRole( 'button', { name: 'Delete items' } ) );
	await waitFor( () =>
		expect( onDelete ).toHaveBeenCalledWith( [ { id: 2 }, { id: 3 } ] )
	);
} );
