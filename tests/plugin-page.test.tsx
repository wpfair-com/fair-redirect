// @vitest-environment jsdom
import { cleanup, render } from '@testing-library/react';
import { ThemeProvider } from '@wordpress/theme';
import { afterEach, expect, test, vi } from 'vitest';
import { Panel, PluginPage, SettingRow } from '../src/patterns';

// WordPress 7.0 has no public ThemeProvider (#54); a test switches it off.
const theme = vi.hoisted( () => ( { available: true } ) );
vi.mock( '@wordpress/theme', () => {
	const provider = vi.fn( ( { children } ) => children );
	return {
		get ThemeProvider() {
			return theme.available ? provider : undefined;
		},
	};
} );

afterEach( () => {
	cleanup();
	theme.available = true;
} );

test( 'PluginPage themes every page with WordPress 7 blue', () => {
	render(
		<PluginPage
			title="Title"
			tabs={ [ { id: 'only', label: 'Only', content: 'Content' } ] }
		/>
	);
	expect( vi.mocked( ThemeProvider ).mock.calls[ 0 ][ 0 ].color ).toEqual( {
		primary: '#3858e9',
	} );
} );

test( 'PluginPage renders on WordPress 7.0, where ThemeProvider is missing', () => {
	theme.available = false;
	const { getByText } = render(
		<PluginPage
			title="Title"
			tabs={ [ { id: 'only', label: 'Only', content: 'Content' } ] }
		/>
	);
	expect( getByText( 'Content' ) ).toBeTruthy();
} );

test( 'a page with one tab shows its content without an orphaned tab panel', () => {
	const { container, getByText } = render(
		<PluginPage
			title="Title"
			tabs={ [ { id: 'only', label: 'Only', content: 'Content' } ] }
		/>
	);
	expect( getByText( 'Content' ) ).toBeTruthy();
	expect( container.querySelector( '[role="tabpanel"]' ) ).toBeNull();
} );

test( 'Panel shows its title, description, action and content', () => {
	const { getByText, getByRole } = render(
		<Panel
			title="Import"
			description="What the last import did."
			actions={ <button>Export log</button> }
		>
			Content
		</Panel>
	);
	expect( getByText( 'Import' ) ).toBeTruthy();
	expect( getByText( 'What the last import did.' ) ).toBeTruthy();
	expect( getByRole( 'button', { name: 'Export log' } ) ).toBeTruthy();
	expect( getByText( 'Content' ) ).toBeTruthy();
} );

test( 'a locked SettingRow says that it is locked and why', () => {
	const { getByText, getByRole } = render(
		<>
			<SettingRow
				label="Delete data on uninstall"
				locked="Turned on by your host for all sites."
				control={
					<input
						type="checkbox"
						aria-label="Delete data on uninstall"
						disabled
					/>
				}
			/>
			<SettingRow
				label="Keep a log"
				control={ <input type="checkbox" aria-label="Keep a log" /> }
			/>
		</>
	);
	expect( getByText( 'Locked' ) ).toBeTruthy();
	expect( getByText( 'Turned on by your host for all sites.' ) ).toBeTruthy();
	expect(
		(
			getByRole( 'checkbox', {
				name: 'Delete data on uninstall',
			} ) as HTMLInputElement
		 ).disabled
	).toBe( true );
	expect(
		( getByRole( 'checkbox', { name: 'Keep a log' } ) as HTMLInputElement )
			.disabled
	).toBe( false );
	expect( document.querySelectorAll( '.fair-setting__lock' ).length ).toBe(
		1
	);
} );
