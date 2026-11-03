/**
 * `pnpm dist`: the release ZIP, dist/<slug>-<version>.zip, and its unpacked folder dist/<slug>/ for Plugin
 * Check (#12). Builds a copy of the plugin without its local-only pages (page IDs ending in `-dev`, see
 * fair_boilerplate_menu_pages()), compiles the translations and leaves out everything in .distignore.
 * Needs Docker for WP-CLI, like `pnpm i18n`.
 */
import { execFileSync } from 'node:child_process';
import {
	cpSync,
	existsSync,
	lstatSync,
	mkdirSync,
	readFileSync,
	readdirSync,
	rmSync,
	symlinkSync,
	writeFileSync,
} from 'node:fs';
import { dirname, join, relative } from 'node:path';
import { forbidden, planRelease } from './dist-plan.mts';

type Pkg = { name: string; version: string; wpPlugin: { pages: string[] } };

const root = process.cwd();
const pkg = JSON.parse( readFileSync( 'package.json', 'utf8' ) ) as Pkg;
const stage = join( root, 'dist', 'stage' );
const out = join( root, 'dist', pkg.name );
const zip = `${ pkg.name }-${ pkg.version }.zip`;
const run = ( cmd: string, args: string[], cwd: string ) =>
	execFileSync( cmd, args, { cwd, stdio: 'inherit' } );

rmSync( 'dist', { recursive: true, force: true } );

// Tracked and new, not ignored files, without the rules and the routes of local-only pages.
const plan = planRelease(
	execFileSync(
		'git',
		[ 'ls-files', '-z', '--cached', '--others', '--exclude-standard' ],
		{ encoding: 'utf8' }
	)
		.split( '\0' )
		.filter(
			( file ) => file && existsSync( file ) && lstatSync( file ).isFile()
		),
	pkg.wpPlugin.pages,
	( file ) => JSON.parse( readFileSync( file, 'utf8' ) ).route?.page
);
for ( const file of plan.copy ) {
	mkdirSync( join( stage, dirname( file ) ), { recursive: true } );
	cpSync( file, join( stage, file ) );
}
writeFileSync(
	join( stage, 'package.json' ),
	JSON.stringify(
		{ ...pkg, wpPlugin: { ...pkg.wpPlugin, pages: plan.pages } },
		null,
		'\t'
	)
);

// Build in the copy with this checkout's packages.
symlinkSync(
	join( root, 'node_modules' ),
	join( stage, 'node_modules' ),
	'dir'
);
run( join( root, 'node_modules', '.bin', 'wp-build' ), [], stage );
run( 'node', [ join( root, 'bin', 'patch-build.mts' ) ], stage );

// MO, PHP and JSON translation files from the PO files, as the current user so CI can delete them.
run(
	'docker',
	[
		'run',
		'--rm',
		'--user',
		`${ process.getuid?.() ?? 0 }:${ process.getgid?.() ?? 0 }`,
		'-v',
		`${ stage }:/plugin`,
		'-w',
		'/plugin',
		'-e',
		'HOME=/tmp',
		'-e',
		'WP_CLI_CACHE_DIR=/tmp/wp-cli-cache',
		'wordpress:cli-php8.2',
		'sh',
		'bin/i18n.sh',
		'compile',
	],
	stage
);

run(
	'rsync',
	[ '-a', '--exclude-from=.distignore', `${ stage }/`, `${ out }/` ],
	stage
);
rmSync( stage, { recursive: true } );

// What must never ship (#12); a pattern missing from .distignore fails here, not on WordPress.org.
const shipped = readdirSync( out, { recursive: true, encoding: 'utf8' } );
const leaks = forbidden( shipped, plan.devRoutes );
const missing = [
	`${ pkg.name }.php`,
	'build/build.php',
	'build/routes/registry.php',
].filter( ( file ) => ! shipped.includes( file ) );
if ( leaks.length || missing.length ) {
	console.error(
		[
			...leaks.map( ( file ) => `Would ship: ${ file }` ),
			...missing.map( ( file ) => `Missing: ${ file }` ),
		].join( '\n' )
	);
	process.exit( 1 );
}
run( 'zip', [ '-qr', zip, pkg.name ], join( root, 'dist' ) );
console.log(
	`${ relative( root, join( root, 'dist', zip ) ) }: ${ shipped.length } files and folders.`
);
