// @vitest-environment jsdom
import {
	cleanup,
	fireEvent,
	render,
	screen,
	waitFor,
} from '@testing-library/react';
import { useState } from '@wordpress/element';
import { afterEach, expect, test } from 'vitest';
import {
	HierarchyList,
	moveHierarchyItem,
	reorderAtGap,
} from '../src/patterns';
import type { HierarchyGroup } from '../src/patterns';

afterEach( cleanup );

// @wordpress/ui buttons may mark the disabled state with aria-disabled instead of the attribute.
const isDisabled = ( element: HTMLElement ) =>
	element.hasAttribute( 'disabled' ) ||
	element.getAttribute( 'aria-disabled' ) === 'true';

const groups: HierarchyGroup[] = [
	{
		id: 'a',
		label: 'A',
		items: [
			{ id: '1', label: 'One' },
			{ id: '2', label: 'Two' },
		],
	},
	{ id: 'b', label: 'B', items: [] },
];

test( 'moveHierarchyItem sorts within a group and moves across groups without mutation', () => {
	expect(
		moveHierarchyItem( groups, '1', 'a', 2 )[ 0 ].items.map( ( x ) => x.id )
	).toEqual( [ '2', '1' ] );
	const moved = moveHierarchyItem( groups, '1', 'b', 0 );
	expect( moved.map( ( g ) => g.items.map( ( x ) => x.id ) ) ).toEqual( [
		[ '2' ],
		[ '1' ],
	] );
	expect( groups[ 0 ].items.length ).toBe( 2 );
} );

test.each( [
	[ '1', 'a', 0 ],
	[ '1', 'a', 1 ],
	[ '9', 'a', 0 ],
	[ '1', 'b', 1 ],
	[ '1', 'b', -1 ],
	[ '1', 'x', 0 ],
] )(
	'moveHierarchyItem(%s, %s, %d) changes nothing and keeps the reference for undo',
	( id, target, gap ) => {
		expect(
			moveHierarchyItem(
				groups,
				id as string,
				target as string,
				gap as number
			)
		).toBe( groups );
	}
);

test( 'reorderAtGap moves before and after a target and to both ends', () => {
	const items = [ 'a', 'b', 'c', 'd' ];
	expect( reorderAtGap( items, 0, 3 ) ).toEqual( [ 'b', 'c', 'a', 'd' ] );
	expect( reorderAtGap( items, 0, 4 ) ).toEqual( [ 'b', 'c', 'd', 'a' ] );
	expect( reorderAtGap( items, 3, 1 ) ).toEqual( [ 'a', 'd', 'b', 'c' ] );
	expect( reorderAtGap( items, 3, 0 ) ).toEqual( [ 'd', 'a', 'b', 'c' ] );
	expect( items ).toEqual( [ 'a', 'b', 'c', 'd' ] );
} );

test.each( [
	[ 1, 1 ],
	[ 1, 2 ],
	[ -1, 1 ],
	[ 3, 0 ],
	[ 1, 4 ],
	[ 1, -1 ],
	[ 1, 1.5 ],
] )( 'reorderAtGap(from %d, gap %d) changes nothing', ( from, gap ) => {
	const items = [ 'a', 'b', 'c' ];
	expect( reorderAtGap( items, from, gap ) ).toBe( items );
} );

function List() {
	const [ state, setState ] = useState( groups );
	return (
		<HierarchyList
			groups={ state }
			onMove={ ( id, target, gap ) =>
				setState( ( g ) => moveHierarchyItem( g, id, target, gap ) )
			}
		/>
	);
}

test( 'the arrow buttons move an item, are disabled at the edges and announce the move', () => {
	render( <List /> );
	expect(
		isDisabled( screen.getByRole( 'button', { name: 'Move One up' } ) )
	).toBe( true );
	expect(
		isDisabled( screen.getByRole( 'button', { name: 'Move Two down' } ) )
	).toBe( true );
	fireEvent.click( screen.getByRole( 'button', { name: 'Move One down' } ) );
	const labels = screen
		.getAllByText( /^(One|Two)$/ )
		.map( ( n ) => n.textContent );
	expect( labels ).toEqual( [ 'Two', 'One' ] );
	expect( screen.getByRole( 'status' ).textContent ).toBe(
		'One moved to position 2 in A.'
	);
} );

test( 'consecutive moves announce the new position each time', () => {
	render( <List /> );
	fireEvent.click( screen.getByRole( 'button', { name: 'Move One down' } ) );
	expect( screen.getByRole( 'status' ).textContent ).toBe(
		'One moved to position 2 in A.'
	);
	fireEvent.click( screen.getByRole( 'button', { name: 'Move One up' } ) );
	expect( screen.getByRole( 'status' ).textContent ).toBe(
		'One moved to position 1 in A.'
	);
} );

test( 'the menu moves an item into another group without dragging', async () => {
	render( <List /> );
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Move Two to another group' } )
	);
	fireEvent.click(
		await screen.findByRole( 'menuitem', { name: 'Move to B' } )
	);
	const groupB = screen.getByRole( 'list', { name: 'B' } );
	expect( groupB.textContent ).toContain( 'Two' );
	expect( screen.getByRole( 'status' ).textContent ).toBe(
		'Two moved to position 1 in B.'
	);
	await waitFor( () =>
		expect(
			groupB.ownerDocument.activeElement?.getAttribute( 'aria-label' )
		).toBe( 'Move Two to another group' )
	);
	expect( groupB.contains( groupB.ownerDocument.activeElement ) ).toBe(
		true
	);
} );
