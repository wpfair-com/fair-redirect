// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeAll, expect, test, vi } from 'vitest';
import {
	HIGHLIGHT_MS,
	highlight,
	PluginPage,
	SettingsGroup,
	useGoToTab,
} from '../src/patterns';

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

test( 'a link to a group opens its tab and jumps to it, also on load', async () => {
	const jumped = vi.fn();
	Element.prototype.scrollIntoView = jumped;
	function Back() {
		const goTo = useGoToTab();
		return (
			<button onClick={ () => goTo( 'tools', 'export' ) }>
				Open the export
			</button>
		);
	}
	const tools = [ 'Trace', 'Test', 'Check', 'Plugins', 'File' ]
		.map( ( title ) => (
			<SettingsGroup key={ title } title={ title }>
				<p>{ title }</p>
			</SettingsGroup>
		) )
		.concat(
			<SettingsGroup key="export" id="export" title="Export">
				<p>Export rows</p>
			</SettingsGroup>
		);
	const page = (
		<PluginPage
			title="Fair Test"
			tabs={ [
				{ id: 'overview', label: 'Overview', content: <Back /> },
				{ id: 'tools', label: 'Tools', content: tools },
			] }
		/>
	);
	window.history.replaceState( null, '', '/?page=fair-test' );
	render( page );
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Open the export' } )
	);
	await screen.findByText( 'Export rows' );
	expect( window.location.search ).toBe( '?page=fair-test&tab=tools' );
	expect( window.location.hash ).toBe( '#export' );
	const target = document.getElementById( 'export' )!;
	expect( jumped.mock.contexts[ 0 ] ).toBe( target );
	expect( target.ownerDocument.activeElement ).toBe( target );
	// Arrived from elsewhere: the group is marked for a moment.
	expect( target.classList.contains( 'is-highlighted' ) ).toBe( true );
	expect(
		screen
			.getByRole( 'navigation', { name: 'Sections' } )
			.querySelector( '[aria-current]' )?.textContent
	).toBe( 'Export' );

	// A reload with the link opens the group again; switching tabs drops it.
	cleanup();
	jumped.mockClear();
	render( page );
	await screen.findByText( 'Export rows' );
	expect( jumped ).toHaveBeenCalledTimes( 1 );
	fireEvent.click( screen.getByRole( 'tab', { name: 'Overview' } ) );
	expect( window.location.hash ).toBe( '' );
} );

test( 'a malformed hash does not break the page', async () => {
	window.history.replaceState( null, '', '/?page=fair-test#100%' );
	render( <Page count={ 5 } /> );
	expect(
		await screen.findByRole( 'navigation', { name: 'Sections' } )
	).toBeTruthy();
	expect( screen.getByText( 'Row 5' ) ).toBeTruthy();
	window.history.replaceState( null, '', '/?page=fair-test' );
} );

test( 'highlight marks an element for a moment', () => {
	vi.useFakeTimers();
	const el = document.createElement( 'section' );
	highlight( el );
	expect( el.classList.contains( 'is-highlighted' ) ).toBe( true );
	vi.advanceTimersByTime( HIGHLIGHT_MS );
	expect( el.classList.contains( 'is-highlighted' ) ).toBe( false );
	vi.useRealTimers();
} );

test( 'every item of the contents list carries its title for the bold width the CSS reserves', async () => {
	render( <Page count={ 5 } /> );
	const nav = await screen.findByRole( 'navigation', { name: 'Sections' } );
	expect(
		[ ...nav.querySelectorAll( 'a' ) ].map( ( a ) => a.dataset.label )
	).toEqual( [ 'Group 1', 'Group 2', 'Group 3', 'Group 4', 'Group 5' ] );
} );
