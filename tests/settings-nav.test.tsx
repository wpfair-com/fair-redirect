// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import type { ReactNode } from 'react';
import {
	cleanup,
	fireEvent,
	render,
	screen,
	waitFor,
} from '@testing-library/react';
import { afterEach, beforeAll, expect, test, vi } from 'vitest';
import {
	HIGHLIGHT_MS,
	highlight,
	PluginPage,
	SettingsGroup,
	toSlug,
	useGoToTab,
	ViewState,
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
	// Its own jumps do not mark the group; only a link from elsewhere does.
	expect( target.classList.contains( 'is-highlighted' ) ).toBe( false );
	window.history.replaceState( null, '', '/' );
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
	// The groups settle their anchors in a second render (#138), so the mark can follow a tick later.
	await waitFor( () =>
		expect( nav.querySelector( '[aria-current]' )?.textContent ).toBe(
			'Group 3'
		)
	);
} );

test( 'at the end of the page the group that fills most of the view is marked, not simply the last (#183)', async () => {
	render( <Page count={ 5 } /> );
	const nav = await screen.findByRole( 'navigation', { name: 'Sections' } );
	const body = nav.parentElement!;
	Object.defineProperties( body, {
		scrollTop: { value: 4100, configurable: true },
		clientHeight: { value: 900, configurable: true },
		scrollHeight: { value: 5000, configurable: true },
	} );
	body.getBoundingClientRect = () => ( { top: 0 } ) as DOMRect;
	const place = ( boxes: [ number, number ][] ) =>
		document
			.querySelectorAll< HTMLElement >( '[data-fair-settings-group]' )
			.forEach( ( el, i ) => {
				el.getBoundingClientRect = () =>
					( {
						top: boxes[ i ][ 0 ],
						bottom: boxes[ i ][ 1 ],
					} ) as DOMRect;
			} );
	// Group 4 fills the view, the short group 5 sits at the bottom.
	place( [
		[ -2000, -1500 ],
		[ -1500, -1000 ],
		[ -1000, -100 ],
		[ 100, 700 ],
		[ 720, 880 ],
	] );
	fireEvent( window, new Event( 'resize' ) );
	await waitFor( () =>
		expect( nav.querySelector( '[aria-current]' )?.textContent ).toBe(
			'Group 4'
		)
	);
	// The last group fills most of the view although its top never reached the upper third.
	place( [
		[ -2000, -1500 ],
		[ -1500, -1000 ],
		[ -1000, -500 ],
		[ -500, 250 ],
		[ 350, 900 ],
	] );
	fireEvent( window, new Event( 'resize' ) );
	await waitFor( () =>
		expect( nav.querySelector( '[aria-current]' )?.textContent ).toBe(
			'Group 5'
		)
	);
} );

test( 'a SettingsGroup takes a fixed id and one action in its head', () => {
	render(
		<SettingsGroup
			id="danger-zone"
			title="Danger zone"
			actions={ <button>Reset</button> }
		>
			<p>Rows</p>
		</SettingsGroup>
	);
	const group = document.getElementById( 'danger-zone' )!;
	expect( group.dataset.fairSettingsGroup ).toBe( 'Danger zone' );
	expect(
		group.contains( screen.getByRole( 'button', { name: 'Reset' } ) )
	).toBe( true );
} );

test( 'a link to a group opens its tab and jumps to it, also on load', async () => {
	const jumped = vi.fn();
	Element.prototype.scrollIntoView = jumped;
	function Back() {
		const goTo = useGoToTab();
		return (
			<button onClick={ () => goTo( 'settings', 'danger-zone' ) }>
				Open settings
			</button>
		);
	}
	const settings = [ 'General', 'Access', 'Email', 'Log' ]
		.map( ( title ) => (
			<SettingsGroup key={ title } title={ title }>
				<p>{ title }</p>
			</SettingsGroup>
		) )
		.concat(
			<SettingsGroup key="danger" id="danger-zone" title="Danger zone">
				<p>Danger rows</p>
			</SettingsGroup>
		);
	const page = (
		<PluginPage
			title="Fair Test"
			tabs={ [
				{ id: 'overview', label: 'Overview', content: <Back /> },
				{ id: 'settings', label: 'Settings', content: settings },
			] }
		/>
	);
	window.history.replaceState( null, '', '/?page=fair-test' );
	render( page );
	fireEvent.click( screen.getByRole( 'button', { name: 'Open settings' } ) );
	await screen.findByText( 'Danger rows' );
	expect( window.location.search ).toBe( '?page=fair-test&tab=settings' );
	expect( window.location.hash ).toBe( '#danger-zone' );
	const target = document.getElementById( 'danger-zone' )!;
	expect( jumped.mock.contexts[ 0 ] ).toBe( target );
	expect( target.ownerDocument.activeElement ).toBe( target );
	// Arrived from elsewhere: the group is marked for a moment.
	expect( target.classList.contains( 'is-highlighted' ) ).toBe( true );
	expect(
		screen
			.getByRole( 'navigation', { name: 'Sections' } )
			.querySelector( '[aria-current]' )?.textContent
	).toBe( 'Danger zone' );

	// A reload with the link opens the group again; switching tabs drops it.
	cleanup();
	jumped.mockClear();
	render( page );
	await screen.findByText( 'Danger rows' );
	expect( jumped ).toHaveBeenCalledTimes( 1 );
	fireEvent.click( screen.getByRole( 'tab', { name: 'Overview' } ) );
	expect( window.location.hash ).toBe( '' );
	window.history.replaceState( null, '', '/' );
} );

test( 'a link jumps to a group also when the tab has fewer than 5 groups', async () => {
	window.history.replaceState( null, '', '/?page=fair-test#group-b' );
	Element.prototype.scrollIntoView = vi.fn();
	render(
		<PluginPage
			title="Fair Test"
			tabs={ [
				{
					id: 'settings',
					label: 'Settings',
					content: [ 'a', 'b' ].map( ( key ) => (
						<SettingsGroup
							key={ key }
							id={ `group-${ key }` }
							title={ key }
						>
							<p>Rows { key }</p>
						</SettingsGroup>
					) ),
				},
			] }
		/>
	);
	await screen.findByText( 'Rows b' );
	expect(
		document
			.getElementById( 'group-b' )!
			.classList.contains( 'is-highlighted' )
	).toBe( true );
	expect(
		screen.queryByRole( 'navigation', { name: 'Sections' } )
	).toBeNull();
	window.history.replaceState( null, '', '/' );
} );

test( 'a link waits for groups that are still loading', async () => {
	window.history.replaceState( null, '', '/?page=fair-test#group-b' );
	const jumped = vi.fn();
	Element.prototype.scrollIntoView = jumped;
	const groups = [ 'a', 'b' ].map( ( key ) => (
		<SettingsGroup key={ key } id={ `group-${ key }` } title={ key }>
			<p>Rows { key }</p>
		</SettingsGroup>
	) );
	const page = ( state: 'loading' | 'ready' ) => (
		<PluginPage
			title="Fair Test"
			tabs={ [
				{
					id: 'settings',
					label: 'Settings',
					content: (
						<ViewState state={ state } onRecover={ () => {} }>
							{ groups }
						</ViewState>
					),
				},
			] }
		/>
	);
	const { rerender } = render( page( 'loading' ) );
	await screen.findByText( 'Loading…' );
	expect( jumped ).not.toHaveBeenCalled();
	rerender( page( 'ready' ) );
	await waitFor( () => expect( jumped ).toHaveBeenCalledTimes( 1 ) );
	expect( jumped.mock.contexts[ 0 ] ).toBe(
		document.getElementById( 'group-b' )
	);
	window.history.replaceState( null, '', '/' );
} );

test( 'a malformed hash does not break the page', async () => {
	window.history.replaceState( null, '', '/?page=fair-test#100%' );
	render( <Page count={ 5 } /> );
	expect(
		await screen.findByRole( 'navigation', { name: 'Sections' } )
	).toBeTruthy();
	expect( screen.getByText( 'Row 5' ) ).toBeTruthy();
	window.history.replaceState( null, '', '/' );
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

// jsdom lays nothing out, so the width itself is measured in the live check (#140). This guards the CSS that
// reserves the bold width: without it the column widens again when an item turns bold.
test( 'the contents list reserves the bold width of every title', () => {
	const scss = readFileSync(
		resolve( process.cwd(), 'src/patterns/patterns.scss' ),
		'utf8'
	);
	const rule = scss.match(
		/&::after\s*\{[^}]*content:\s*attr\(\s*data-label\s*\)[^}]*\}/
	);
	expect( rule ).not.toBeNull();
	expect( rule?.[ 0 ] ).toMatch(
		/font-weight:\s*var\(--wpds-typography-font-weight-emphasis\)/
	);
	expect( rule?.[ 0 ] ).toMatch( /height:\s*0/ );
	expect( rule?.[ 0 ] ).toMatch( /visibility:\s*hidden/ );
} );

test( 'a group title becomes an ASCII slug', () => {
	expect( toSlug( 'Danger zone' ) ).toBe( 'danger-zone' );
	expect( toSlug( '  System information: PHP & WordPress ' ) ).toBe(
		'system-information-php-wordpress'
	);
	expect( toSlug( 'Zugriff für Rollen' ) ).toBe( 'zugriff-fur-rollen' );
	// Nothing Latin left (e.g. Russian): a neutral slug, made unique like any other.
	expect( toSlug( 'Доступ' ) ).toBe( 'section' );
} );

test( 'groups without an id get readable anchors, unique on the page; a fixed id wins', async () => {
	render(
		<PluginPage
			title="Fair Test"
			tabs={ [
				{
					id: 'settings',
					label: 'Settings',
					content: [
						<SettingsGroup key="1" title="General">
							<p>1</p>
						</SettingsGroup>,
						<SettingsGroup key="2" title="Email">
							<p>2</p>
						</SettingsGroup>,
						<SettingsGroup key="3" title="Email">
							<p>3</p>
						</SettingsGroup>,
						<SettingsGroup key="4" title="Email 2">
							<p>4</p>
						</SettingsGroup>,
						<SettingsGroup key="5" id="general" title="Basics">
							<p>5</p>
						</SettingsGroup>,
					],
				},
			] }
		/>
	);
	const nav = await screen.findByRole( 'navigation', { name: 'Sections' } );
	expect(
		[ ...nav.querySelectorAll( 'a' ) ].map( ( a ) =>
			a.getAttribute( 'href' )
		)
	).toEqual( [
		'#general-2',
		'#email',
		'#email-2',
		// Its own slug is taken by the second "Email", so it moves on.
		'#email-2-2',
		'#general',
	] );
	// The jump writes the readable anchor into the URL.
	const link = nav.querySelectorAll( 'a' )[ 1 ];
	Element.prototype.scrollIntoView = vi.fn();
	fireEvent.click( link );
	expect( window.location.hash ).toBe( '#email' );
	const email = document.getElementById( 'email' )!;
	expect( email.ownerDocument.activeElement ).toBe( email );
	window.history.replaceState( null, '', '/' );
} );

test( 'a group added later re-anchors the groups already on the page', () => {
	const ids = () =>
		[ ...document.querySelectorAll( '[data-fair-settings-group]' ) ].map(
			( el ) => el.id
		);
	const page = ( groups: ReactNode[] ) => (
		<PluginPage
			title="Fair Test"
			tabs={ [ { id: 'settings', label: 'Settings', content: groups } ] }
		/>
	);
	const general = (
		<SettingsGroup key="general" title="General">
			<p>1</p>
		</SettingsGroup>
	);
	const { rerender } = render( page( [ general ] ) );
	expect( ids() ).toEqual( [ 'general' ] );
	// A fixed id wins: the earlier automatic slug moves out of the way.
	rerender(
		page( [
			general,
			<SettingsGroup key="basics" id="general" title="Basics">
				<p>2</p>
			</SettingsGroup>,
		] )
	);
	expect( ids() ).toEqual( [ 'general-2', 'general' ] );

	const email = (
		<SettingsGroup key="email" title="Email">
			<p>1</p>
		</SettingsGroup>
	);
	rerender( page( [ email ] ) );
	expect( ids() ).toEqual( [ 'email' ] );
	// A same-title group in front takes the slug in page order; the later one becomes `-2`.
	rerender(
		page( [
			<SettingsGroup key="first" title="Email">
				<p>0</p>
			</SettingsGroup>,
			email,
		] )
	);
	expect( ids() ).toEqual( [ 'email', 'email-2' ] );
} );

// jsdom applies no media queries, so the narrow layout is seen in the live check. This guards the CSS: below
// 1280 px the list stays (as a wrapping row above the groups) instead of disappearing.
test( 'below 1280 px the contents list sits above the groups as a wrapping row', () => {
	const scss = readFileSync(
		resolve( process.cwd(), 'src/patterns/patterns.scss' ),
		'utf8'
	);
	const nav = scss.slice( scss.indexOf( '.fair-settings-nav {' ) );
	const narrow = nav.slice(
		nav.indexOf( '@media (max-width: 1280px)' ),
		nav.indexOf( '.fair-settings-group {' )
	);
	expect( narrow ).not.toMatch( /display:\s*none/ );
	expect( narrow ).toMatch( /flex-basis:\s*100%/ );
	expect( narrow ).toMatch( /flex-direction:\s*row/ );
	expect( narrow ).toMatch( /flex-wrap:\s*wrap/ );
	expect( scss ).toMatch(
		/\.fair-plugin__body \{[^}]*@media \(max-width: 1280px\) \{\s*flex-wrap: wrap;/
	);
} );
