// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeAll, expect, test, vi } from 'vitest';
import { PluginPage, SettingsGroup } from '../src/patterns';

beforeAll( () => {
	globalThis.ResizeObserver ??= class {
		observe() {}
		unobserve() {}
		disconnect() {}
	};
} );
afterEach( cleanup );

function Page( { count }: { count: number } ) {
	const groups = Array.from( { length: count }, ( _, i ) => (
		<SettingsGroup key={ i } title={ `Group ${ i + 1 }` }>
			<p>Row { i + 1 }</p>
		</SettingsGroup>
	) );
	return (
		<PluginPage
			title="Fair Test"
			tabs={ [ { id: 'settings', label: 'Settings', content: groups } ] }
		/>
	);
}

test( 'four groups get no contents list', async () => {
	render( <Page count={ 4 } /> );
	await screen.findByText( 'Row 4' );
	expect(
		screen.queryByRole( 'navigation', { name: 'Sections' } )
	).toBeNull();
} );

test( 'five groups get a contents list that jumps to a group and marks it', async () => {
	render( <Page count={ 5 } /> );
	const nav = await screen.findByRole( 'navigation', { name: 'Sections' } );
	const links = nav.querySelectorAll( 'a' );
	expect( [ ...links ].map( ( a ) => a.textContent ) ).toEqual( [
		'Group 1',
		'Group 2',
		'Group 3',
		'Group 4',
		'Group 5',
	] );

	const target = document.getElementById(
		links[ 3 ].getAttribute( 'href' )!.slice( 1 )
	)!;
	target.scrollIntoView = vi.fn();
	fireEvent.click( links[ 3 ] );
	expect( target.scrollIntoView ).toHaveBeenCalled();
	expect( target.ownerDocument.activeElement ).toBe( target );
	expect( links[ 3 ].getAttribute( 'aria-current' ) ).toBe( 'location' );
} );

test( 'a resize marks the group that is now in the upper third', async () => {
	render( <Page count={ 5 } /> );
	const nav = await screen.findByRole( 'navigation', { name: 'Sections' } );
	const body = nav.parentElement!;
	Object.defineProperties( body, {
		scrollTop: { value: 100, configurable: true },
		clientHeight: { value: 900, configurable: true },
		scrollHeight: { value: 5000, configurable: true },
	} );
	// Groups 1 to 3 have reached the line at a third of the body height, 4 and 5 not.
	document
		.querySelectorAll< HTMLElement >( '[data-fair-settings-group]' )
		.forEach( ( el, i ) => {
			el.getBoundingClientRect = () =>
				( { top: i < 3 ? 0 : 800 } ) as DOMRect;
		} );
	fireEvent( window, new Event( 'resize' ) );
	expect( nav.querySelector( '[aria-current]' )?.textContent ).toBe(
		'Group 3'
	);
} );
