import { expect, test } from 'vitest';
import {
	cleanSource,
	cleanTarget,
	detectMatchType,
} from '../routes/main/input';

test( 'a pasted source URL becomes its path, from any domain', () => {
	expect( cleanSource( 'https://old-site.com/blog/post?x=1' ) ).toBe(
		'/blog/post?x=1'
	);
	expect( cleanSource( 'http://example.org' ) ).toBe( '/' );
	expect( cleanSource( '//cdn.example.org/a' ) ).toBe( '/a' );
	expect( cleanSource( '/already/a/path' ) ).toBe( '/already/a/path' );
	expect( cleanSource( '^https?://x/(.*)$', 'regex' ) ).toBe(
		'^https?://x/(.*)$'
	);
} );

test( 'only targets of this site become a path', () => {
	expect( cleanTarget( 'https://example.org/new', 'example.org' ) ).toBe(
		'/new'
	);
	expect( cleanTarget( 'https://other.com/new', 'example.org' ) ).toBe(
		'https://other.com/new'
	);
} );

test( 'the match type follows the source', () => {
	expect( detectMatchType( '/old' ) ).toBe( 'exact' );
	expect( detectMatchType( '/blog/*' ) ).toBe( 'wildcard' );
	expect( detectMatchType( '^/product/(\\d+)$' ) ).toBe( 'regex' );
	expect( detectMatchType( '/x$' ) ).toBe( 'regex' );
} );
