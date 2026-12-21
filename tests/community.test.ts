/// <reference types="node" />
// The community files (bin/community-files.mts, bin/community.mts): the drift check of the committed copies
// against conventions `community/`, and the copy step on a small folder in a temp directory; no network.
import { spawnSync } from 'node:child_process';
import {
	existsSync,
	mkdirSync,
	symlinkSync,
	mkdtempSync,
	readFileSync,
	readdirSync,
	rmSync,
	writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { afterEach, beforeEach, describe, expect, it, test } from 'vitest';
import {
	COMMUNITY_OWNED,
	COMMUNITY_SOURCE,
	communityValues,
	listFiles,
	renderCommunity,
} from '../bin/community-files.mjs';
import type { CommunityValues } from '../bin/community-files.mjs';

const ROOT = join( import.meta.dirname, '..' );
const SOURCE = join( ROOT, COMMUNITY_SOURCE );
const SCRIPT = join( ROOT, 'bin/community.mts' );

const HEADER =
	'<?php\n/**\n * Plugin Name:       wpfair Redirect\n * Plugin URI:        https://wpfair.com/plugins/wpfair-redirect/\n * Version:           0.1.0\n */\n';

test( 'a free plugin asks in its WordPress.org forum', () => {
	expect( communityValues( 'wpfair-redirect', HEADER ) ).toEqual( {
		slug: 'wpfair-redirect',
		name: 'wpfair Redirect',
		support_url: 'https://wordpress.org/support/plugin/wpfair-redirect/',
	} );
} );

test( 'the name is the part of the directory title before the en dash', () => {
	const titled = HEADER.replace(
		'wpfair Redirect\n',
		'wpfair Redirect – 404 Errors, Broken Link Checker, URL Shortener\n'
	);
	expect( communityValues( 'wpfair-redirect', titled ) ).toMatchObject( {
		name: 'wpfair Redirect',
	} );
} );

test( 'a plugin with an Update URI asks on its Plugin URI', () => {
	const paid = HEADER.replace(
		' * Version',
		' * Update URI:        https://wpfair.com/updates/wpfair-redirect/\n * Version'
	);
	expect( communityValues( 'wpfair-redirect', paid ) ).toMatchObject( {
		support_url: 'https://wpfair.com/plugins/wpfair-redirect/',
	} );
	expect(
		communityValues(
			'wpfair-redirect',
			paid.replace( / \* Plugin URI:.*\n/, '' )
		)
	).toContain( 'Plugin URI: not found in wpfair-redirect.php' );
} );

test( 'missing values are reported, not guessed', () => {
	expect( communityValues( 'wpfair-redirect', '<?php\n' ) ).toContain(
		'Plugin Name: not found in wpfair-redirect.php'
	);
	expect( typeof communityValues( '', HEADER ) ).toBe( 'string' );
} );

test( 'renderCommunity fills the three placeholders and nothing else', () => {
	const values: CommunityValues = {
		slug: 'fair-x',
		name: 'Fair $& X',
		support_url: 'https://example.org/',
	};
	expect(
		renderCommunity(
			'{{name}} ({{slug}}): {{support_url}}\r\n{ {name} }\n',
			values,
			'a.md'
		)
	).toBe( 'Fair $& X (fair-x): https://example.org/\r\n{ {name} }\n' );
	expect( () =>
		renderCommunity( 'Hi {{ name }} {{owner}}', values, 'b.yml' )
	).toThrow( 'b.yml: unknown placeholder {{ name }}' );
} );

const sources = existsSync( SOURCE ) ? listFiles( SOURCE ) : [];

describe.skipIf( ! existsSync( SOURCE ) )(
	'the committed community files match conventions community/',
	() => {
		const slug = (
			JSON.parse(
				readFileSync( join( ROOT, 'package.json' ), 'utf8' )
			) as {
				name: string;
			}
		 ).name;
		const values = communityValues(
			slug,
			readFileSync( join( ROOT, `${ slug }.php` ), 'utf8' )
		) as CommunityValues;
		const hint =
			'differs from wpfair-com/conventions community/: run pnpm rules, and change the text in conventions, not here.';

		it.each( sources )( '%s', ( file ) => {
			const want = renderCommunity(
				readFileSync( join( SOURCE, file ), 'utf8' ),
				values,
				file
			);
			const have = existsSync( join( ROOT, file ) )
				? readFileSync( join( ROOT, file ), 'utf8' )
				: null;
			expect( have === want, `${ file } ${ hint }` ).toBe( true );
		} );

		it.each( COMMUNITY_OWNED )( '%s holds no other file', ( dir ) => {
			const extra = listFiles( join( ROOT, dir ) )
				.map( ( file ) => `${ dir }/${ file }` )
				.filter( ( file ) => ! sources.includes( file ) );
			expect(
				extra,
				`${ extra.join( ', ' ) }: not in conventions community/; run pnpm rules.`
			).toEqual( [] );
		} );
	}
);

describe( 'bin/community.mts', () => {
	let dir = '';
	const put = ( file: string, text: string ) => {
		mkdirSync( dirname( join( dir, file ) ), { recursive: true } );
		writeFileSync( join( dir, file ), text );
	};
	const read = ( file: string ) => readFileSync( join( dir, file ), 'utf8' );
	const run = () =>
		spawnSync( process.execPath, [ SCRIPT ], {
			cwd: dir,
			encoding: 'utf8',
		} );

	beforeEach( () => {
		dir = mkdtempSync( join( tmpdir(), 'fair-community-' ) );
		put( 'package.json', '{ "name": "wpfair-redirect" }\n' );
		put( 'wpfair-redirect.php', HEADER );
		put( '.wpfair/community/CONTRIBUTING.md', '# {{name}}\r\n' );
		put(
			'.wpfair/community/.github/ISSUE_TEMPLATE/config.yml',
			'url: "{{support_url}}"\n'
		);
		put( '.github/ISSUE_TEMPLATE/old.yml', 'gone\n' );
		put( '.github/workflows/ci.yml', 'own\n' );
	} );
	afterEach( () => rmSync( dir, { recursive: true, force: true } ) );

	it( 'writes the copies, removes what the source dropped, then changes nothing', () => {
		const first = run();
		expect( first.status ).toBe( 0 );
		expect( read( 'CONTRIBUTING.md' ) ).toBe( '# wpfair Redirect\r\n' );
		expect( read( '.github/ISSUE_TEMPLATE/config.yml' ) ).toBe(
			'url: "https://wordpress.org/support/plugin/wpfair-redirect/"\n'
		);
		expect(
			existsSync( join( dir, '.github/ISSUE_TEMPLATE/old.yml' ) )
		).toBe( false );
		expect( read( '.github/workflows/ci.yml' ) ).toBe( 'own\n' );
		const second = run();
		expect( second.status ).toBe( 0 );
		expect( second.stdout ).toBe( '' );
	} );

	it( 'fails and writes nothing when a placeholder is left', () => {
		put( '.wpfair/community/SECURITY.md', '{{owner}}\n' );
		const result = run();
		expect( result.status ).toBe( 1 );
		expect( result.stderr ).toContain(
			'SECURITY.md: unknown placeholder {{owner}}'
		);
		expect( existsSync( join( dir, 'CONTRIBUTING.md' ) ) ).toBe( false );
	} );

	it( 'compares nested folders file by file', () => {
		put( '.wpfair/community/.github/ISSUE_TEMPLATE/sub/a.yml', 'a\n' );
		put( '.github/ISSUE_TEMPLATE/sub/old.yml', 'gone\n' );
		expect( run().status ).toBe( 0 );
		expect( read( '.github/ISSUE_TEMPLATE/sub/a.yml' ) ).toBe( 'a\n' );
		expect(
			existsSync( join( dir, '.github/ISSUE_TEMPLATE/sub/old.yml' ) )
		).toBe( false );
		expect( run().stdout ).toBe( '' );
	} );

	it( 'refuses symlinked targets and changes nothing outside', () => {
		const outside = mkdtempSync( join( tmpdir(), 'fair-outside-' ) );
		writeFileSync( join( outside, 'private.md' ), 'keep\n' );
		rmSync( join( dir, '.github/ISSUE_TEMPLATE' ), { recursive: true } );
		symlinkSync( outside, join( dir, '.github/ISSUE_TEMPLATE' ) );
		const result = run();
		expect( result.status ).toBe( 1 );
		expect( result.stderr ).toContain(
			'.github/ISSUE_TEMPLATE is a symlink'
		);
		expect( readdirSync( outside ) ).toEqual( [ 'private.md' ] );
		expect( existsSync( join( dir, 'CONTRIBUTING.md' ) ) ).toBe( false );

		rmSync( join( dir, '.github/ISSUE_TEMPLATE' ) );
		symlinkSync(
			join( outside, 'private.md' ),
			join( dir, 'CONTRIBUTING.md' )
		);
		expect( run().stderr ).toContain( 'CONTRIBUTING.md is a symlink' );
		expect( readFileSync( join( outside, 'private.md' ), 'utf8' ) ).toBe(
			'keep\n'
		);

		// A link to a file that does not exist yet would create it outside.
		rmSync( join( dir, 'CONTRIBUTING.md' ) );
		symlinkSync(
			join( outside, 'new.md' ),
			join( dir, 'CONTRIBUTING.md' )
		);
		expect( run().stderr ).toContain( 'CONTRIBUTING.md is a symlink' );
		expect( readdirSync( outside ) ).toEqual( [ 'private.md' ] );
		rmSync( outside, { recursive: true, force: true } );
	} );

	it( 'skips quietly without conventions community/', () => {
		rmSync( join( dir, '.wpfair' ), { recursive: true } );
		const result = run();
		expect( result.status ).toBe( 0 );
		expect( result.stdout + result.stderr ).toBe( '' );
		expect( read( '.github/ISSUE_TEMPLATE/old.yml' ) ).toBe( 'gone\n' );
	} );
} );
