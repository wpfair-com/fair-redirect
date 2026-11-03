// @vitest-environment jsdom
import { beforeEach, expect, test } from 'vitest';
import { markSubmenu } from '../src/patterns/tabs';

const PAGE = '/wp-admin/admin.php?page=fair-boilerplate-wp-admin';

beforeEach( () => {
	window.history.replaceState( null, '', `${ PAGE }&tab=overview` );
	document.body.innerHTML = `
		<ul id="adminmenu"><li><ul class="wp-submenu">
			<li class="current"><a class="current" aria-current="page" href="${ PAGE }">Overview</a></li>
			<li><a href="${ PAGE }&tab=settings">Settings</a></li>
			<li><a href="/wp-admin/admin.php?page=other">Other</a></li>
		</ul></li></ul>`;
} );

const current = () =>
	[ ...document.querySelectorAll( 'a[aria-current="page"]' ) ].map(
		( link ) => link.textContent
	);

test( 'markSubmenu moves the current entry to the active tab', () => {
	markSubmenu( 'settings', 'overview' );
	expect( current() ).toEqual( [ 'Settings' ] );
	expect(
		document.querySelector( 'a[href$="tab=settings"]' )?.parentElement
			?.className
	).toBe( 'current' );

	markSubmenu( 'overview', 'overview' );
	expect( current() ).toEqual( [ 'Overview' ] );
} );

test( 'markSubmenu leaves the menu alone for a tab without an entry', () => {
	markSubmenu( 'logs', 'overview' );
	expect( current() ).toEqual( [ 'Overview' ] );
} );
