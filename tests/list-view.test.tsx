// @vitest-environment jsdom
import {
	cleanup,
	fireEvent,
	render,
	screen,
	waitFor,
	within,
} from '@testing-library/react';
import { useState } from '@wordpress/element';
import { afterEach, beforeAll, expect, test } from 'vitest';
import { ListView } from '../src/patterns';
import { ListDemo } from '../routes/dev/list-demo';
import type { Field, View } from '../src/patterns';

beforeAll( () => {
	globalThis.ResizeObserver ??= class {
		observe() {}
		unobserve() {}
		disconnect() {}
	};
} );
afterEach( cleanup );

type Row = { id: number; title: string };
const ROWS: Row[] = Array.from( { length: 25 }, ( _, i ) => ( {
	id: i + 1,
	title: `Row ${ i + 1 }`,
} ) );
const FIELDS: Field< Row >[] = [
	{ id: 'title', label: 'Title', type: 'text', enableGlobalSearch: true },
];
const VIEW: View = {
	type: 'table',
	titleField: 'title',
	fields: [],
	page: 1,
	perPage: 10,
	filters: [],
};
const props = {
	fields: FIELDS,
	defaultView: VIEW,
	getItemId: ( r: Row ) => String( r.id ),
	emptyActionLabel: 'Create item',
	onEmptyAction: () => {},
};

test( 'ListView pages the items', () => {
	render( <ListView< Row > items={ ROWS } { ...props } /> );
	expect( screen.getByText( 'Row 1' ) ).toBeTruthy();
	expect( screen.queryByText( 'Row 11' ) ).toBeNull();
} );

test( 'without items it says why and offers the one action', () => {
	let clicked = 0;
	render(
		<ListView< Row >
			items={ [] }
			{ ...props }
			onEmptyAction={ () => clicked++ }
		/>
	);
	expect( screen.getByText( 'No items yet' ) ).toBeTruthy();
	fireEvent.click( screen.getByRole( 'button', { name: 'Create item' } ) );
	expect( clicked ).toBe( 1 );
} );

test( 'a search without match offers to clear it', async () => {
	render( <ListView< Row > items={ ROWS } { ...props } /> );
	fireEvent.change( screen.getByRole( 'searchbox' ), {
		target: { value: 'nothing like this' },
	} );
	expect( await screen.findByText( 'No items match' ) ).toBeTruthy();
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Clear search and filters' } )
	);
	expect( screen.getByText( 'Row 1' ) ).toBeTruthy();
} );

test( 'while loading it shows a skeleton instead of the table', () => {
	const { container } = render(
		<ListView< Row > items={ ROWS } { ...props } isLoading />
	);
	expect( container.querySelector( '.fair-skeleton' ) ).not.toBeNull();
	expect( container.querySelector( 'table' ) ).toBeNull();
} );

test( 'the demo recovers from an empty list with its one action', () => {
	window.history.replaceState( null, '', '/wp-admin/admin.php?page=x' );
	render( <ListDemo /> );
	fireEvent.click( screen.getByRole( 'radio', { name: 'No items' } ) );
	expect( screen.getByText( 'No items yet' ) ).toBeTruthy();
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Add sample items' } )
	);
	expect( screen.queryByText( 'No items yet' ) ).toBeNull();
	expect( screen.getAllByText( /^Item \d+$/ ).length ).toBeGreaterThan( 0 );
} );

test( 'a controlled selection keeps the choices of other pages', () => {
	const changes: string[][] = [];
	const bulk = [
		{
			id: 'pick',
			label: 'Pick',
			supportsBulk: true,
			callback: () => {},
		},
	];
	function Chosen() {
		const [ selection, setSelection ] = useState< string[] >( [] );
		return (
			<ListView< Row >
				items={ ROWS }
				{ ...props }
				actions={ bulk }
				selection={ selection }
				onChangeSelection={ ( next ) => {
					changes.push( next );
					setSelection( next );
				} }
			/>
		);
	}
	render( <Chosen /> );
	const check = ( title: string ) =>
		fireEvent.click(
			within( screen.getByText( title ).closest( 'tr' )! ).getByRole(
				'checkbox'
			)
		);
	check( 'Row 1' );
	check( 'Row 2' );
	fireEvent.click( screen.getByRole( 'button', { name: 'Next page' } ) );
	check( 'Row 11' );
	expect( changes.at( -1 ) ).toEqual( [ '1', '2', '11' ] );
	// Unchecking on page 2 leaves the choices of page 1 alone.
	check( 'Row 11' );
	expect( changes.at( -1 ) ).toEqual( [ '1', '2' ] );
	fireEvent.click( screen.getByRole( 'button', { name: 'Previous page' } ) );
	check( 'Row 1' );
	expect( changes.at( -1 ) ).toEqual( [ '2' ] );
} );

test( 'rows that are gone leave the controlled selection', () => {
	const changes: string[][] = [];
	const bulk = [
		{ id: 'pick', label: 'Pick', supportsBulk: true, callback: () => {} },
	];
	const list = ( items: Row[] ) => (
		<ListView< Row >
			items={ items }
			{ ...props }
			actions={ bulk }
			selection={ [ '1', '12' ] }
			onChangeSelection={ ( next ) => changes.push( next ) }
		/>
	);
	const { rerender } = render( list( ROWS ) );
	expect( changes ).toEqual( [] );
	rerender( list( ROWS.filter( ( r ) => r.id !== 12 ) ) );
	expect( changes.at( -1 ) ).toEqual( [ '1' ] );
	rerender( list( [] ) );
	expect( changes.at( -1 ) ).toEqual( [] );
} );

test( 'rows hidden only by the default view show the empty state, not "No items match"', () => {
	render(
		<ListView< Row >
			items={ ROWS }
			{ ...props }
			defaultView={ { ...VIEW, search: 'nothing like this' } }
		/>
	);
	expect( screen.queryByText( 'No items match' ) ).toBeNull();
} );

test( 'pinned rows come first on the first page; another sort lets them go for good', async () => {
	const sorted: View = {
		...VIEW,
		sort: { field: 'title', direction: 'asc' },
	};
	function Pinning() {
		const [ pinned, setPinned ] = useState< string[] >( [ '25', '17' ] );
		return (
			<>
				<button onClick={ () => setPinned( [ '24', ...pinned ] ) }>
					Pin another
				</button>
				<ListView< Row >
					items={ ROWS }
					{ ...props }
					defaultView={ sorted }
					pinned={ pinned }
					onUnpin={ () => setPinned( [] ) }
				/>
			</>
		);
	}
	render( <Pinning /> );
	const titles = () =>
		[ ...document.querySelectorAll( 'tbody tr' ) ].map(
			( row ) => row.textContent ?? ''
		);
	// Row 25 and Row 17 would sit on later pages in title order.
	expect( titles()[ 0 ] ).toContain( 'Row 25' );
	expect( titles()[ 1 ] ).toContain( 'Row 17' );
	expect( titles() ).toHaveLength( 10 );
	// A new pin made on a later page shows on the first page.
	fireEvent.click( screen.getByRole( 'button', { name: 'Next page' } ) );
	expect( titles()[ 0 ] ).not.toContain( 'Row 24' );
	fireEvent.click( screen.getByRole( 'button', { name: 'Pin another' } ) );
	expect( titles()[ 0 ] ).toContain( 'Row 24' );
	// Another sort lets them go, also when the user sorts back.
	const sortBy = async ( direction: RegExp ) => {
		fireEvent.click( screen.getByRole( 'button', { name: /Title/ } ) );
		const item = await screen.findByRole( 'menuitemradio', {
			name: direction,
		} );
		fireEvent.click( item );
		// The column menu stays open after a choice; close it like a user would.
		fireEvent.keyDown( item, { key: 'Escape' } );
		await waitFor( () =>
			expect( screen.queryAllByRole( 'menuitemradio' ) ).toHaveLength( 0 )
		);
	};
	await sortBy( /Sort descending/ );
	expect( titles()[ 0 ] ).toContain( 'Row 9' );
	await sortBy( /Sort ascending/ );
	expect( titles()[ 0 ] ).toContain( 'Row 1' );
	expect( titles()[ 0 ] ).not.toContain( 'Row 25' );
} );
