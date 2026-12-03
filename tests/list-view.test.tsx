// @vitest-environment jsdom
import {
	act,
	cleanup,
	fireEvent,
	render,
	screen,
	waitFor,
	within,
} from '@testing-library/react';
import { dispatch, select } from '@wordpress/data';
import { useState } from '@wordpress/element';
import { store as noticesStore } from '@wordpress/notices';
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

// DataViews (usePageClamp, in @wordpress/dataviews 21.0.0) moves the view back through onChangeView; this
// guards that ListView keeps passing that change on (#197).
test( 'deleting the last row of the last page shows the page before, not the empty state (#197)', () => {
	const { rerender } = render(
		<ListView< Row > items={ ROWS } { ...props } />
	);
	fireEvent.click( screen.getByRole( 'button', { name: 'Next page' } ) );
	fireEvent.click( screen.getByRole( 'button', { name: 'Next page' } ) );
	expect( screen.getByText( 'Row 21' ) ).toBeTruthy();
	// Page 3 held rows 21 to 25; all of them are gone.
	rerender( <ListView< Row > items={ ROWS.slice( 0, 20 ) } { ...props } /> );
	expect( screen.queryByText( 'No items yet' ) ).toBeNull();
	expect( screen.getByText( 'Row 20' ) ).toBeTruthy();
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
	expect( screen.getByText( 'No items yet' ) ).toBeTruthy();
} );

// The demo's snackbar: its text and a click on its Undo, as the snackbar list would do it.
const snackbar = () => {
	const notice = select( noticesStore )
		.getNotices()
		.find( ( n ) => String( n.id ).startsWith( 'fair-list-demo-' ) );
	return {
		text: notice?.content,
		undo: () =>
			act( () => {
				const action = notice?.actions?.find(
					( a ) => a.label === 'Undo'
				);
				( action?.onClick as () => void )();
			} ),
	};
};
const checkRow = ( title: string ) =>
	fireEvent.click(
		within( screen.getByText( title ).closest( 'tr' )! ).getByRole(
			'checkbox'
		)
	);

test( 'the demo deletes checked rows with count, object and an Undo that brings them back (#159)', async () => {
	dispatch( noticesStore ).removeAllNotices( 'snackbar' );
	render( <ListDemo /> );
	checkRow( 'Item 1' );
	checkRow( 'Item 2' );
	fireEvent.click( screen.getByRole( 'button', { name: 'Delete' } ) );
	const ask = await screen.findByRole( 'alertdialog' );
	expect( ask.textContent ).toContain( 'Delete 2 items?' );
	fireEvent.click( within( ask ).getByRole( 'button', { name: 'Delete' } ) );
	await waitFor( () => expect( screen.queryByText( 'Item 1' ) ).toBeNull() );
	expect( screen.queryByText( 'Item 2' ) ).toBeNull();
	expect( snackbar().text ).toBe( '2 items deleted.' );
	snackbar().undo();
	expect( screen.getByText( 'Item 1' ) ).toBeTruthy();
	expect( screen.getByText( 'Item 2' ) ).toBeTruthy();
} );

test( 'the demo deactivates checked items and Undo makes them active again (#159)', () => {
	dispatch( noticesStore ).removeAllNotices( 'snackbar' );
	render( <ListDemo /> );
	const status = ( title: string ) =>
		screen.getByText( title ).closest( 'tr' )!.textContent;
	checkRow( 'Item 1' );
	checkRow( 'Item 2' );
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Deactivate checked items' } )
	);
	expect( status( 'Item 1' ) ).toContain( 'Inactive' );
	expect( status( 'Item 2' ) ).toContain( 'Inactive' );
	expect( snackbar().text ).toBe( '2 items deactivated.' );
	snackbar().undo();
	expect( status( 'Item 1' ) ).not.toContain( 'Inactive' );
	expect( status( 'Item 2' ) ).not.toContain( 'Inactive' );
} );

test( 'each demo snackbar replaces the previous one with a fresh id, so its timer starts anew (#159)', () => {
	dispatch( noticesStore ).removeAllNotices( 'snackbar' );
	render( <ListDemo /> );
	const demo = () =>
		select( noticesStore )
			.getNotices()
			.filter( ( n ) => String( n.id ).startsWith( 'fair-list-demo-' ) );
	checkRow( 'Item 1' );
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Deactivate checked items' } )
	);
	const first = demo()[ 0 ].id;
	checkRow( 'Item 2' );
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Deactivate checked items' } )
	);
	// One snackbar left, under a new id: the snackbar list mounts it new instead of keeping the old timer.
	expect( demo() ).toHaveLength( 1 );
	expect( demo()[ 0 ].id ).not.toBe( first );
} );

test( 'the demo drawer asks before it drops changes (#159)', async () => {
	render( <ListDemo /> );
	fireEvent.click( screen.getByText( 'Item 1' ) );
	const drawer = await screen.findByRole( 'dialog' );
	fireEvent.change(
		within( drawer ).getByRole( 'textbox', { name: 'Title' } ),
		{
			target: { value: 'Renamed' },
		}
	);
	fireEvent.click(
		within( drawer ).getByRole( 'button', { name: 'Cancel' } )
	);
	const ask = await screen.findByRole( 'alertdialog' );
	expect( ask.textContent ).toContain( 'Discard changes?' );
	fireEvent.click(
		within( ask ).getByRole( 'button', { name: 'Keep editing' } )
	);
	fireEvent.click(
		within( screen.getByRole( 'dialog' ) ).getByRole( 'button', {
			name: 'Save changes',
		} )
	);
	expect( await screen.findByText( 'Renamed' ) ).toBeTruthy();
	expect( screen.queryByText( 'Item 1' ) ).toBeNull();
} );

const titles = () =>
	[ ...document.querySelectorAll( 'tbody tr' ) ].map(
		( row ) => row.textContent ?? ''
	);
const byTitle: View = { ...VIEW, sort: { field: 'title', direction: 'asc' } };

test( 'pinned rows come first on the first page; another sort lets them go for good', async () => {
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
					defaultView={ byTitle }
					pinned={ pinned }
					onUnpin={ () => setPinned( [] ) }
				/>
			</>
		);
	}
	render( <Pinning /> );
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

test( 'pinned rows respect the search and leave page 2 to the rest, without repeats', async () => {
	render(
		<ListView< Row >
			items={ ROWS }
			{ ...props }
			defaultView={ byTitle }
			pinned={ [ '25', '3' ] }
		/>
	);
	// Page 2 continues the title order behind the pins; neither pin shows again.
	fireEvent.click( screen.getByRole( 'button', { name: 'Next page' } ) );
	const second = titles();
	expect( second ).toHaveLength( 10 );
	expect( second.some( ( t ) => /Row (25|3)$/.test( t ) ) ).toBe( false );
	// "Row 2" matches Row 2 and Row 20 to 25: the pinned Row 25 leads, the unmatched pinned Row 3 is not shown.
	fireEvent.change( screen.getByRole( 'searchbox' ), {
		target: { value: 'Row 2' },
	} );
	await waitFor( () => expect( titles() ).toHaveLength( 7 ) );
	expect( titles()[ 0 ] ).toContain( 'Row 25' );
	expect( titles()[ 1 ] ).toContain( 'Row 2' );
	expect( titles().some( ( t ) => /Row 3$/.test( t ) ) ).toBe( false );
} );

test( 'a pin passed twice shows its row once (#148)', () => {
	render(
		<ListView< Row >
			items={ ROWS }
			{ ...props }
			defaultView={ byTitle }
			pinned={ [ '25', '25' ] }
		/>
	);
	expect( titles() ).toHaveLength( 10 );
	expect( titles().filter( ( t ) => /Row 25$/.test( t ) ) ).toHaveLength( 1 );
} );

test( 'the demo never reuses a deleted id: duplicate, delete the copy, duplicate again shows one copy (#148)', async () => {
	render( <ListDemo /> );
	const duplicate = async ( title: string ) => {
		fireEvent.click(
			within( screen.getByText( title ).closest( 'tr' )! ).getByRole(
				'button',
				{
					name: 'Actions',
				}
			)
		);
		fireEvent.click(
			await screen.findByRole( 'menuitem', { name: 'Duplicate' } )
		);
		await waitFor( () =>
			expect( screen.queryAllByRole( 'menuitem' ) ).toHaveLength( 0 )
		);
	};
	await duplicate( 'Item 1' );
	fireEvent.click(
		within(
			screen.getByText( 'Item 1 (copy)' ).closest( 'tr' )!
		).getByRole( 'checkbox' )
	);
	fireEvent.click( screen.getByRole( 'button', { name: 'Delete' } ) );
	const ask = await screen.findByRole( 'alertdialog' );
	fireEvent.click( within( ask ).getByRole( 'button', { name: 'Delete' } ) );
	await waitFor( () =>
		expect( screen.queryByText( 'Item 1 (copy)' ) ).toBeNull()
	);
	await duplicate( 'Item 1' );
	expect( screen.getAllByText( 'Item 1 (copy)' ) ).toHaveLength( 1 );
	expect( titles() ).toHaveLength( 5 );
} );

test( 'in the demo a title opens the drawer and a page gets the icon to open it (#156)', async () => {
	render( <ListDemo /> );
	// Item 1 is a page, Item 2 a post.
	expect(
		screen
			.getByRole( 'link', { name: 'Open Item 1 in a new tab' } )
			.getAttribute( 'href' )
	).toBe( window.location.origin + '/?page_id=2' );
	expect(
		screen.queryByRole( 'link', { name: 'Open Item 2 in a new tab' } )
	).toBeNull();
	fireEvent.click( screen.getByRole( 'button', { name: 'Item 2' } ) );
	const drawer = await screen.findByRole( 'dialog' );
	expect(
		(
			within( drawer ).getByRole( 'textbox', {
				name: 'Title',
			} ) as HTMLInputElement
		 ).value
	).toBe( 'Item 2' );
} );

// A table "wider than its card": jsdom has no layout, so each column counts 100 px in a card of 350 px.
const narrowCard = () => {
	const box = ( element: HTMLElement ) =>
		element.classList.contains( 'dataviews-layout__container' );
	Object.defineProperties( HTMLElement.prototype, {
		scrollWidth: {
			configurable: true,
			get() {
				return box( this )
					? this.querySelectorAll( 'thead th' ).length * 100
					: 0;
			},
		},
		clientWidth: {
			configurable: true,
			get() {
				return box( this ) ? 350 : 0;
			},
		},
	} );
	return () => {
		// Back to jsdom's own getters on Element.prototype.
		delete ( HTMLElement.prototype as { scrollWidth?: number } )
			.scrollWidth;
		delete ( HTMLElement.prototype as { clientWidth?: number } )
			.clientWidth;
	};
};

type Wide = {
	id: number;
	title: string;
	status: string;
	path: string;
	created: string;
};
const WIDE: Wide[] = [
	{
		id: 1,
		title: 'First',
		status: 'open',
		path: '/old-page',
		created: '1.11.',
	},
	{
		id: 2,
		title: 'Second',
		status: 'done',
		path: '/new-page',
		created: '2.11.',
	},
];
const WIDE_FIELDS: Field< Wide >[] = [
	{ id: 'title', label: 'Title', type: 'text', enableHiding: false },
	{
		id: 'status',
		label: 'Status',
		type: 'text',
		elements: [
			{ value: 'open', label: 'Open' },
			{ value: 'done', label: 'Done' },
		],
		filterBy: { operators: [ 'isAny' ] },
	},
	{ id: 'path', label: 'Path', type: 'text' },
	{ id: 'created', label: 'Created', type: 'text' },
];
const WIDE_VIEW: View = {
	type: 'table',
	titleField: 'title',
	fields: [ 'status', 'path', 'created' ],
	page: 1,
	perPage: 10,
	filters: [],
};
// The view options' toggle of a field, not the column header button of the same name.
const option = async ( name: string ) =>
	( await screen.findAllByRole( 'button', { name } ) ).find(
		( button ) => ! button.closest( 'thead' )
	)!;
const headers = () =>
	[ ...document.querySelectorAll( 'thead th' ) ].map(
		( th ) => th.textContent
	);

test( 'a table wider than its card hides the optional columns, the first first, and the user can show one again (#194)', async () => {
	const restore = narrowCard();
	try {
		render(
			<ListView< Wide >
				items={ WIDE }
				fields={ WIDE_FIELDS }
				defaultView={ WIDE_VIEW }
				getItemId={ ( row ) => String( row.id ) }
				emptyActionLabel="Create item"
				onEmptyAction={ () => {} }
				hideWhenNarrow={ [ 'created', 'path' ] }
			/>
		);
		// 4 columns need 400 px: Created goes, Path fits; title and status always stay.
		expect( headers() ).toEqual( [ 'Title', 'Status', 'Path' ] );
		// The view options still list Created; showing it hides the next optional column instead.
		fireEvent.click(
			screen.getByRole( 'button', { name: 'View options' } )
		);
		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Created' } )
		);
		await waitFor( () =>
			expect( headers() ).toEqual( [ 'Title', 'Status', 'Created' ] )
		);
	} finally {
		restore();
	}
} );

test( 'without hideWhenNarrow every column stays, however narrow the card', () => {
	const restore = narrowCard();
	try {
		render(
			<ListView< Wide >
				items={ WIDE }
				fields={ WIDE_FIELDS }
				defaultView={ WIDE_VIEW }
				getItemId={ ( row ) => String( row.id ) }
				emptyActionLabel="Create item"
				onEmptyAction={ () => {} }
			/>
		);
		expect( headers() ).toEqual( [ 'Title', 'Status', 'Path', 'Created' ] );
	} finally {
		restore();
	}
} );

test( 'a default filter shows as a filter chip the user can reset, not only as a count on the filter button (#194)', async () => {
	render(
		<ListView< Wide >
			items={ WIDE }
			fields={ WIDE_FIELDS }
			defaultView={ {
				...WIDE_VIEW,
				filters: [
					{ field: 'status', operator: 'isAny', value: [ 'open' ] },
				],
			} }
			getItemId={ ( row ) => String( row.id ) }
			emptyActionLabel="Create item"
			onEmptyAction={ () => {} }
		/>
	);
	expect( screen.queryByText( 'Second' ) ).toBeNull();
	const chip = document.querySelector( '.dataviews-filters__summary-chip' );
	expect( chip?.textContent ).toContain( 'Status' );
	expect( chip?.textContent ).toContain( 'Open' );
	fireEvent.click(
		within( chip!.parentElement! ).getByRole( 'button', { name: 'Reset' } )
	);
	expect( await screen.findByText( 'Second' ) ).toBeTruthy();
} );

test( 'hiding a column by hand brings back an optional one that fits again; other layouts show every field (#194)', async () => {
	const restore = narrowCard();
	try {
		render(
			<ListView< Wide >
				items={ WIDE }
				fields={ WIDE_FIELDS }
				defaultView={ WIDE_VIEW }
				getItemId={ ( row ) => String( row.id ) }
				emptyActionLabel="Create item"
				onEmptyAction={ () => {} }
				hideWhenNarrow={ [ 'created', 'path' ] }
			/>
		);
		expect( headers() ).toEqual( [ 'Title', 'Status', 'Path' ] );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'View options' } )
		);
		fireEvent.click( await option( 'Path' ) );
		await waitFor( () =>
			expect( headers() ).toEqual( [ 'Title', 'Status', 'Created' ] )
		);
		// Path back on: the table is too wide again and Created, the first optional column, goes again.
		fireEvent.click( await option( 'Path' ) );
		await waitFor( () =>
			expect( headers() ).toEqual( [ 'Title', 'Status', 'Path' ] )
		);
		// The list layout has no columns: every field shows.
		fireEvent.click( screen.getByRole( 'button', { name: 'Layout' } ) );
		fireEvent.click(
			await screen.findByRole( 'menuitemradio', { name: 'List' } )
		);
		await waitFor( () =>
			expect( screen.getAllByText( '1.11.' ).length ).toBeGreaterThan( 0 )
		);
		expect( screen.getAllByText( '/old-page' ).length ).toBeGreaterThan(
			0
		);
	} finally {
		restore();
	}
} );

// A screen below 600 px that widen() turns into a wide one, as `usePhone` reads it.
function phoneScreen() {
	const own = window.matchMedia;
	const listeners = new Set< () => void >();
	let phone = true;
	window.matchMedia = ( query: string ) =>
		( {
			get matches() {
				return phone && query === '(max-width: 599px)';
			},
			media: query,
			addEventListener: ( _: string, listener: () => void ) =>
				listeners.add( listener ),
			removeEventListener: ( _: string, listener: () => void ) =>
				listeners.delete( listener ),
		} ) as unknown as MediaQueryList;
	return {
		widen: () =>
			act( () => {
				phone = false;
				listeners.forEach( ( listener ) => listener() );
			} ),
		restore: () => {
			window.matchMedia = own;
		},
	};
}

test( 'below 600 px the table becomes the list layout with every field and the row actions; wider it is a table again (#203)', async () => {
	const screenSize = phoneScreen();
	try {
		render(
			<ListView< Wide >
				items={ WIDE }
				fields={ WIDE_FIELDS }
				defaultView={ WIDE_VIEW }
				getItemId={ ( row ) => String( row.id ) }
				emptyActionLabel="Create item"
				onEmptyAction={ () => {} }
				hideWhenNarrow={ [ 'created', 'path' ] }
				actions={ [
					{
						id: 'delete',
						label: 'Delete',
						supportsBulk: true,
						callback: () => {},
					},
				] }
			/>
		);
		expect( document.querySelector( 'table' ) ).toBeNull();
		expect(
			document.querySelector( '.dataviews-view-list' )
		).not.toBeNull();
		// Title, status and the optional fields stacked, the actions menu per row, no checkboxes.
		expect( screen.getByText( 'First' ) ).toBeTruthy();
		expect( screen.getByText( '/old-page' ) ).toBeTruthy();
		expect( screen.getByText( '1.11.' ) ).toBeTruthy();
		expect(
			screen.getAllByRole( 'button', { name: 'Actions' } )
		).toHaveLength( 2 );
		expect( screen.queryByRole( 'checkbox' ) ).toBeNull();
		// The view options offer no table that would not fit.
		expect( screen.queryByRole( 'button', { name: 'Layout' } ) ).toBeNull();
		// A change in the view options stays when the screen gets wide: the table without Path.
		fireEvent.click(
			screen.getByRole( 'button', { name: 'View options' } )
		);
		fireEvent.click( await option( 'Path' ) );
		await waitFor( () =>
			expect( screen.queryByText( '/old-page' ) ).toBeNull()
		);
		// Back to the table, its checkboxes for the bulk action included.
		screenSize.widen();
		await waitFor( () =>
			expect( headers() ).toEqual( [
				'',
				'Title',
				'Status',
				'Created',
				'Actions',
			] )
		);
	} finally {
		screenSize.restore();
	}
} );

test( 'on phones a list with a controlled selection or without a title field stays a table (#203)', () => {
	const screenSize = phoneScreen();
	try {
		const { unmount } = render(
			<ListView< Wide >
				items={ WIDE }
				fields={ WIDE_FIELDS }
				defaultView={ WIDE_VIEW }
				getItemId={ ( row ) => String( row.id ) }
				emptyActionLabel="Create item"
				onEmptyAction={ () => {} }
				selection={ [] }
				onChangeSelection={ () => {} }
				actions={ [
					{
						id: 'pick',
						label: 'Pick',
						supportsBulk: true,
						callback: () => {},
					},
				] }
			/>
		);
		expect( document.querySelector( 'table' ) ).not.toBeNull();
		unmount();
		render(
			<ListView< Wide >
				items={ WIDE }
				fields={ WIDE_FIELDS }
				defaultView={ {
					...WIDE_VIEW,
					titleField: undefined,
					fields: [ 'title', 'status' ],
				} }
				getItemId={ ( row ) => String( row.id ) }
				emptyActionLabel="Create item"
				onEmptyAction={ () => {} }
			/>
		);
		expect( document.querySelector( 'table' ) ).not.toBeNull();
	} finally {
		screenSize.restore();
	}
} );
