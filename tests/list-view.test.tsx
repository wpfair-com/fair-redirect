// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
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

test( 'a search without match offers to clear it', () => {
	render(
		<ListView< Row >
			items={ ROWS }
			{ ...props }
			defaultView={ { ...VIEW, search: 'nothing like this' } }
		/>
	);
	expect( screen.getByText( 'No items match' ) ).toBeTruthy();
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
