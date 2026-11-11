import { expect, test } from 'vitest';
import {
	cleanSource,
	cleanTarget,
	detectMatchType,
	foreignHost,
	isPaste,
	unanchored,
} from '../routes/main/input';

test( 'a pasted URL of another domain becomes its path; this site keeps its URL for the server', () => {
	expect(
		cleanSource(
			'https://old-site.com/blog/post?x=1',
			'exact',
			'example.org'
		)
	).toBe( '/blog/post?x=1' );
	expect( cleanSource( 'http://old.example', 'exact', 'example.org' ) ).toBe(
		'/'
	);
	expect(
		cleanSource( 'https://example.org/blog/old', 'exact', 'example.org' )
	).toBe( 'https://example.org/blog/old' );
	expect( cleanSource( '/already/a/path' ) ).toBe( '/already/a/path' );
	expect( cleanSource( '^https?://x/(.*)$', 'regex' ) ).toBe(
		'^https?://x/(.*)$'
	);
} );

test( 'targets are only trimmed; the server makes URLs of this site relative', () => {
	expect( cleanTarget( '  https://example.org/blog/new ' ) ).toBe(
		'https://example.org/blog/new'
	);
} );

test( 'the match type follows the source', () => {
	expect( detectMatchType( '/old' ) ).toBe( 'exact' );
	expect( detectMatchType( '/blog/*' ) ).toBe( 'wildcard' );
	expect( detectMatchType( '^/product/(\\d+)$' ) ).toBe( 'regex' );
	expect( detectMatchType( '/x$' ) ).toBe( 'regex' );
} );

test( 'a URL typed letter by letter is not cut while the domain is still being typed', () => {
	// Typing changes one character at a time; only a paste (or leaving the field) cleans.
	expect( isPaste( 'https://', 'https://o' ) ).toBe( false );
	expect( isPaste( '', 'https://old.example/menu.html' ) ).toBe( true );
	// Leaving the field after typing the whole URL takes the domain away and names it.
	const typed = 'https://old-shop.example/menu-card.html';
	expect( cleanSource( typed, 'exact', 'example.org' ) ).toBe(
		'/menu-card.html'
	);
	expect( foreignHost( typed, 'exact', 'example.org' ) ).toBe(
		'old-shop.example'
	);
	expect( foreignHost( '/menu-card.html', 'exact', 'example.org' ) ).toBe(
		''
	);
	expect(
		foreignHost( 'https://example.org/a', 'exact', 'example.org' )
	).toBe( '' );
	expect( foreignHost( typed, 'regex', 'example.org' ) ).toBe( '' );
} );

test( 'a regular expression without ^/ is flagged, other match types never (#117)', () => {
	expect( unanchored( '(a+)+$', 'regex' ) ).toBe( true );
	expect( unanchored( 'old/(.*)', 'regex' ) ).toBe( true );
	expect( unanchored( '^/old/(.*)$', 'regex' ) ).toBe( false );
	expect( unanchored( '', 'regex' ) ).toBe( false );
	expect( unanchored( 'old', 'exact' ) ).toBe( false );
	expect( unanchored( '/old/*', 'wildcard' ) ).toBe( false );
} );
