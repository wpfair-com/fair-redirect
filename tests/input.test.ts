import { expect, test } from 'vitest';
import {
	cleanSource,
	cleanTarget,
	detectMatchType,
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
