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
	( window as any ).wpfairRedirectLinkJump = {
		url,
		found: 'Marked.',
		named: 'Marked: "%s".',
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
		'/wp-admin/post.php?post=1&action=edit&wpfair-redirect-link=x'
	);
	document.body.innerHTML = '';
} );

afterEach( () => vi.useRealTimers() );

test( 'selects the innermost block with the link, also relative, and marks the link until the next click', () => {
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
	expect( notices ).toEqual( [
		{ status: 'info', message: 'Marked: "here".' },
	] );
	// The parameter is gone, so a reload does not jump again.
	expect( window.location.search ).toBe( '?post=1&action=edit' );
	const link = document.querySelector( 'a' )!;
	Element.prototype.scrollIntoView = vi.fn();
	vi.advanceTimersByTime( 300 );
	expect( link.style.outline ).toContain( '2px solid' );
	vi.advanceTimersByTime( 10000 );
	expect( link.style.outline ).toContain( '2px solid' );
	// A key press removes it before the editor reads the text, and leaves no empty style attribute behind.
	document.dispatchEvent( new KeyboardEvent( 'keydown' ) );
	expect( link.hasAttribute( 'style' ) ).toBe( false );
} );

test( 'in a block with several links, outlines and names the broken one; a style of its own stays', () => {
	document.body.innerHTML =
		'<p data-block="text"><a href="https://wordpress.org/">WordPress</a>, ' +
		'<a style="color: red" href="/lost-page/">our  $& price\n list</a> and <a href="/sample-page/">sample</a></p>';
	run(
		[
			{
				clientId: 'text',
				html: document.body.innerHTML,
				innerBlocks: [],
			},
		],
		'http://example.org/lost-page/'
	);
	// The text as it reads, with its spaces collapsed; a `$&` in it stays as it is.
	expect( notices ).toEqual( [
		{ status: 'info', message: 'Marked: "our $& price list".' },
	] );
	Element.prototype.scrollIntoView = vi.fn();
	vi.advanceTimersByTime( 300 );
	const links = document.querySelectorAll( 'a' );
	expect( links[ 1 ].style.outline ).toContain( '2px solid' );
	expect( links[ 0 ].style.outline + links[ 2 ].style.outline ).toBe( '' );
	document.dispatchEvent( new Event( 'pointerdown' ) );
	expect( links[ 1 ].getAttribute( 'style' ) ).toBe( 'color: red' );
} );

test( 'an image link is named by its alt; without text or alt the message names nothing', () => {
	run(
		[
			{
				clientId: 'image',
				html: '<a href="/lost/"><img src="/a.jpg" alt="Price list"></a><img src="/old.jpg">',
				innerBlocks: [],
			},
		],
		'http://example.org/lost/'
	);
	expect( notices[ 0 ].message ).toBe( 'Marked: "Price list".' );
	selected = [];
	notices = [];
	run(
		[
			{
				clientId: 'image',
				html: '<img src="/old.jpg">',
				innerBlocks: [],
			},
		],
		'http://example.org/old.jpg'
	);
	expect( notices[ 0 ].message ).toBe( 'Marked.' );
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

// The Classic Editor and Elementor (#163) get the URL, the editor, the post and its permalink from PHP.
const start = ( editor: string, url: string ) => {
	( window as any ).wpfairRedirectLinkJump = {
		url,
		editor,
		post: '7',
		base: 'http://example.org/hello/',
		missing: 'Not in the content.',
	};
	new Function( SCRIPT )();
};

test( 'Classic Editor, visual tab: selects the link in TinyMCE and scrolls to it', () => {
	const body = document.createElement( 'div' );
	body.innerHTML =
		'<p><a href="https://working.example/">ok</a> <a href="../lost-page/">here</a></p>';
	const select = vi.fn();
	( window as any ).tinymce = {
		get: () => ( {
			initialized: true,
			isHidden: () => false,
			getBody: () => body,
			focus: vi.fn(),
			selection: { select },
		} ),
	};
	Element.prototype.scrollIntoView = vi.fn();
	start( 'classic', 'http://example.org/lost-page/' );
	vi.advanceTimersByTime( 200 );
	expect( select ).toHaveBeenCalledWith( body.querySelectorAll( 'a' )[ 1 ] );
	expect( window.location.search ).toBe( '?post=1&action=edit' );
	delete ( window as any ).tinymce;
} );

test( 'Classic Editor, text tab: selects the opening tag of the link; a missing link gets a notice', () => {
	document.body.innerHTML =
		'<hr class="wp-header-end"><div id="wp-content-wrap" class="html-active">' +
		'<textarea id="content"><p><a href="/other/">a</a> <a class="x" href="/lost-page/#top">b</a></p></textarea></div>';
	window.scrollTo = vi.fn();
	start( 'classic', 'http://example.org/lost-page/' );
	vi.advanceTimersByTime( 200 );
	const area = document.getElementById( 'content' ) as HTMLTextAreaElement;
	expect( area.value.slice( area.selectionStart, area.selectionEnd ) ).toBe(
		'<a class="x" href="/lost-page/#top">'
	);
	expect( area.ownerDocument.activeElement ).toBe( area );

	start( 'classic', 'http://example.org/elsewhere/' );
	vi.advanceTimersByTime( 200 );
	expect(
		document.querySelector( '.wp-header-end + .notice-warning' )!
			.textContent
	).toBe( 'Not in the content.' );
} );

test( 'Classic Editor, text tab: a > in a quoted attribute stays in the tag; a commented-out link is skipped', () => {
	document.body.innerHTML =
		'<div id="wp-content-wrap" class="html-active"><textarea id="content"></textarea></div>';
	const area = document.getElementById( 'content' ) as HTMLTextAreaElement;
	const tag = '<a title="Read > details" href="/lost-page/">';
	area.value =
		'<!-- old: <a href="/lost-page/">x</a> --><p>Hi ' + tag + 'b</a></p>';
	window.scrollTo = vi.fn();
	start( 'classic', 'http://example.org/lost-page/' );
	vi.advanceTimersByTime( 200 );
	expect( area.selectionStart ).toBe( area.value.indexOf( tag ) );
	expect( area.value.slice( area.selectionStart, area.selectionEnd ) ).toBe(
		tag
	);
} );

test( 'Elementor: waits for the editor, selects the widget that holds the link and outlines it', () => {
	document.body.innerHTML = '<iframe id="elementor-preview-iframe"></iframe>';
	const preview = (
		document.getElementById(
			'elementor-preview-iframe'
		) as HTMLIFrameElement
	 ).contentDocument!;
	// The header around the post links the URL too; only the post's own content counts.
	preview.body.innerHTML =
		'<header><a href="/lost/">menu</a></header>' +
		'<div data-elementor-id="7"><div data-id="outer"><div data-id="widget"><p><a href="/lost/">x</a></p></div></div></div>';
	const command = vi.fn();
	const elementor = {
		loaded: false,
		getContainer: ( id: string ) => ( { id } ),
		notifications: { showToast: vi.fn() },
	};
	( window as any ).elementor = elementor;
	( window as any ).$e = { run: command };
	// The preview is its own window with its own Element.
	( preview.defaultView as any ).Element.prototype.scrollIntoView = vi.fn();
	start( 'elementor', 'http://example.org/lost/' );
	vi.advanceTimersByTime( 1000 );
	expect( command ).not.toHaveBeenCalled();
	elementor.loaded = true;
	vi.advanceTimersByTime( 200 );
	expect( command ).toHaveBeenCalledWith( 'document/elements/select', {
		container: { id: 'widget' },
	} );
	vi.advanceTimersByTime( 300 );
	expect(
		( preview.querySelector( '[data-id="widget"] a' ) as HTMLElement ).style
			.outline
	).toContain( '2px solid' );

	command.mockClear();
	start( 'elementor', 'http://example.org/elsewhere/' );
	vi.advanceTimersByTime( 200 );
	expect( command ).not.toHaveBeenCalled();
	expect( elementor.notifications.showToast ).toHaveBeenCalledWith( {
		message: 'Not in the content.',
	} );
	delete ( window as any ).elementor;
	delete ( window as any ).$e;
} );
