// @vitest-environment jsdom
/**
 * assets/link-jump.js (#120): a plain script, run here against a stand-in for the block editor's stores.
 */
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';

const SCRIPT = readFileSync(
	resolve( __dirname, '../assets/link-jump.js' ),
	'utf8'
);

type Block = { clientId: string; html: string; innerBlocks: Block[] };

let selected: string[];
let notices: { status: string; message: string }[];

const run = ( blocks: Block[], url: string ) => {
	( window as any ).fairRedirectLinkJump = {
		url,
		found: 'Marked.',
		missing: 'Not in the blocks.',
	};
	( window as any ).wp = {
		data: {
			select: ( store: string ) =>
				store === 'core/editor'
					? {
							getCurrentPostId: () => 1,
							getPermalink: () => 'http://example.org/hello/',
						}
					: { getBlocks: () => blocks },
			dispatch: ( store: string ) =>
				store === 'core/block-editor'
					? { selectBlock: ( id: string ) => selected.push( id ) }
					: {
							createNotice: ( status: string, message: string ) =>
								notices.push( { status, message } ),
						},
		},
		blocks: {
			// Like core: a parent's content holds its children's.
			getBlockContent: ( block: Block ): string =>
				block.html +
				block.innerBlocks
					.map( ( inner ) =>
						( window as any ).wp.blocks.getBlockContent( inner )
					)
					.join( '' ),
		},
	};

	new Function( SCRIPT )();
	// The script waits until the blocks stayed the same for 3 checks of 200 ms.
	vi.advanceTimersByTime( 400 );
	expect( selected.length + notices.length ).toBe( 0 );
	vi.advanceTimersByTime( 400 );
};

beforeEach( () => {
	vi.useFakeTimers();
	selected = [];
	notices = [];
	window.history.replaceState(
		null,
		'',
		'/wp-admin/post.php?post=1&action=edit&fair-redirect-link=x'
	);
	document.body.innerHTML = '';
} );

afterEach( () => vi.useRealTimers() );

test( 'selects the innermost block with the link, also relative, and marks the link for 2 seconds', () => {
	document.body.innerHTML =
		'<div data-block="inner"><p><a href="../lost-page/#part">here</a></p></div>';
	run(
		[
			{ clientId: 'intro', html: '<p>Hi</p>', innerBlocks: [] },
			{
				clientId: 'group',
				html: '<div>',
				innerBlocks: [
					{
						clientId: 'inner',
						html: '<p><a href="../lost-page/#part">here</a></p>',
						innerBlocks: [],
					},
				],
			},
		],
		'http://example.org/lost-page/'
	);
	expect( selected ).toEqual( [ 'inner' ] );
	expect( notices ).toEqual( [ { status: 'info', message: 'Marked.' } ] );
	// The parameter is gone, so a reload does not jump again.
	expect( window.location.search ).toBe( '?post=1&action=edit' );
	const link = document.querySelector( 'a' )!;
	Element.prototype.scrollIntoView = vi.fn();
	vi.advanceTimersByTime( 300 );
	expect( link.style.outline ).toContain( '2px solid' );
	vi.advanceTimersByTime( 2000 );
	expect( link.style.outline ).toBe( '' );
} );

test( 'a protocol-relative link matches the https URL the scan stored for it', () => {
	run(
		[
			{
				clientId: 'text',
				html: '<p><a href="//external.example/missing">gone</a></p>',
				innerBlocks: [],
			},
		],
		'https://external.example/missing'
	);
	expect( selected ).toEqual( [ 'text' ] );
	// On the site's own host it takes the site's scheme, like the scan.
	selected = [];
	notices = [];
	run(
		[
			{
				clientId: 'own',
				html: '<p><a href="//example.org/gone/">gone</a></p>',
				innerBlocks: [],
			},
		],
		'http://example.org/gone/'
	);
	expect( selected ).toEqual( [ 'own' ] );
	// The host name decides, not the port.
	selected = [];
	notices = [];
	run(
		[
			{
				clientId: 'port',
				html: '<p><a href="//example.org:8080/gone/">gone</a></p>',
				innerBlocks: [],
			},
		],
		'http://example.org:8080/gone/'
	);
	expect( selected ).toEqual( [ 'port' ] );
} );

test( 'an explicit scheme counts: the broken http link, not the working https one before it', () => {
	run(
		[
			{
				clientId: 'working',
				html: '<p><a href="https://external.example/page">ok</a></p>',
				innerBlocks: [],
			},
			{
				clientId: 'broken',
				html: '<p><a href="http://external.example/page">old</a></p>',
				innerBlocks: [],
			},
		],
		'http://external.example/page'
	);
	expect( selected ).toEqual( [ 'broken' ] );
} );

test( 'an image counts by its src; a link the blocks do not hold gets a notice', () => {
	run(
		[
			{
				clientId: 'image',
				html: '<img src="http://example.org/old.jpg">',
				innerBlocks: [],
			},
		],
		'http://example.org/old.jpg'
	);
	expect( selected ).toEqual( [ 'image' ] );
	selected = [];
	notices = [];
	run(
		[ { clientId: 'text', html: '<p>No link</p>', innerBlocks: [] } ],
		'http://example.org/elsewhere/'
	);
	expect( selected ).toEqual( [] );
	expect( notices ).toEqual( [
		{ status: 'warning', message: 'Not in the blocks.' },
	] );
} );
