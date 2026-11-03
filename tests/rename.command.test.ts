/// <reference types="node" />
// Runs `pnpm rename` (bin/rename.mts) on a small git repository in a temp folder; no network.
import { execFileSync, spawnSync } from 'node:child_process';
import {
	existsSync,
	mkdirSync,
	mkdtempSync,
	readFileSync,
	rmSync,
	writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { afterEach, beforeEach, expect, test } from 'vitest';

const SCRIPT = join( import.meta.dirname, '../bin/rename.mts' );
let dir = '';

const files: Record< string, string > = {
	'fair-boilerplate.php':
		"Plugin Name: Fair Boilerplate\nfair_boilerplate_init( 'fair-boilerplate' );\n",
	'readme.txt': '=== Fair Boilerplate ===\n',
	'languages/fair-boilerplate-de_DE.po': 'msgid "Fair Boilerplate"\n',
	'.wpfair/AGENTS.md': 'Rules for fair-boilerplate.\n',
	'bin/rename-names.mts':
		"export const TEMPLATE_SLUG = 'fair-boilerplate';\n",
	'tests/rename.test.ts': "'fair-boilerplate'\n",
};

const read = ( file: string ) => readFileSync( join( dir, file ), 'utf8' );
const rename = ( ...args: string[] ) =>
	spawnSync( process.execPath, [ SCRIPT, ...args ], {
		cwd: dir,
		encoding: 'utf8',
	} );

beforeEach( () => {
	dir = mkdtempSync( join( tmpdir(), 'fair-rename-' ) );
	for ( const [ file, text ] of Object.entries( files ) ) {
		mkdirSync( dirname( join( dir, file ) ), { recursive: true } );
		writeFileSync( join( dir, file ), text );
	}
	execFileSync( 'git', [ 'init', '-q' ], { cwd: dir } );
	execFileSync( 'git', [ 'add', '-A' ], { cwd: dir } );
} );
afterEach( () => rmSync( dir, { recursive: true, force: true } ) );

test( 'renames the main file and the names in tracked files, keeps rules and the script', () => {
	const result = rename( 'fair-redirect', 'Fair Redirect' );
	expect( result.status ).toBe( 0 );
	expect( existsSync( join( dir, 'fair-boilerplate.php' ) ) ).toBe( false );
	expect( read( 'fair-redirect.php' ) ).toBe(
		"Plugin Name: Fair Redirect\nfair_redirect_init( 'fair-redirect' );\n"
	);
	expect( read( 'readme.txt' ) ).toBe( '=== Fair Redirect ===\n' );
	expect( read( 'languages/fair-redirect-de_DE.po' ) ).toBe(
		'msgid "Fair Redirect"\n'
	);
	expect(
		existsSync( join( dir, 'languages/fair-boilerplate-de_DE.po' ) )
	).toBe( false );
	for ( const file of [
		'.wpfair/AGENTS.md',
		'bin/rename-names.mts',
		'tests/rename.test.ts',
	] ) {
		expect( read( file ) ).toBe( files[ file ] );
	}
	expect( result.stdout ).toContain(
		'fair-boilerplate.php → fair-redirect.php'
	);
} );

test( 'a second run and invalid names change nothing', () => {
	expect( rename( 'fair-2fa', 'Fair 2FA' ).status ).toBe( 1 );
	expect( read( 'fair-boilerplate.php' ) ).toBe(
		files[ 'fair-boilerplate.php' ]
	);
	expect( rename( 'fair-redirect', 'Fair Redirect' ).status ).toBe( 0 );
	const second = rename( 'fair-other', 'Fair Other' );
	expect( second.status ).toBe( 1 );
	expect( second.stderr ).toContain( 'already renamed' );
	expect( existsSync( join( dir, 'fair-other.php' ) ) ).toBe( false );
	expect( read( 'readme.txt' ) ).toBe( '=== Fair Redirect ===\n' );
} );
