/**
 * `pnpm rename <slug> "<Display Name>"`: turns a fresh copy of the boilerplate into a new plugin.
 * Replaces the boilerplate's name in every tracked file, renames the files named after it (main file,
 * translations) and prints what it changed.
 * Runs once: it stops when fair-boilerplate.php is gone.
 */
import { execFileSync } from 'node:child_process';
import {
	existsSync,
	lstatSync,
	readFileSync,
	renameSync,
	writeFileSync,
} from 'node:fs';
import { TEMPLATE_SLUG, namesFor, renameText } from './rename-names.mts';

// Rules, the agent symlink and this script with its test keep their text.
const SKIP = [
	/^\.wpfair(\/|$)/,
	/^\.claude$/,
	/^bin\/rename/,
	/^tests\/rename\./,
	/^pnpm-lock\.yaml$/,
];

const [ slug = '', display = '' ] = process.argv.slice( 2 );
const names = namesFor( slug, display );
if ( typeof names === 'string' ) {
	console.error( `${ names }\nUsage: pnpm rename fair-<name> "Fair <Name>"` );
	process.exit( 1 );
}
const main = `${ TEMPLATE_SLUG }.php`;
if ( ! existsSync( main ) ) {
	console.error(
		`${ main } is missing, so this copy is already renamed. Nothing changed.`
	);
	process.exit( 1 );
}

const files = execFileSync( 'git', [ 'ls-files', '-z' ], { encoding: 'utf8' } )
	.split( '\0' )
	.filter(
		( file ) =>
			file &&
			! SKIP.some( ( pattern ) => pattern.test( file ) ) &&
			existsSync( file ) &&
			lstatSync( file ).isFile()
	);

let total = 0;
const changed: string[] = [];
for ( const file of files ) {
	const before = readFileSync( file, 'utf8' );
	const { text, count } = renameText( before, names );
	if ( count ) {
		writeFileSync( file, text );
		total += count;
		changed.push( file );
		console.log( `${ String( count ).padStart( 4 ) }  ${ file }` );
	}
}
// Files named after the plugin: the main file and the translations in languages/.
for ( const file of files.filter( ( f ) => f.includes( TEMPLATE_SLUG ) ) ) {
	const target = file.replaceAll( TEMPLATE_SLUG, names.slug );
	renameSync( file, target );
	console.log( `      ${ file } → ${ target }` );
}

// A longer name can push a line past the width Prettier allows; let the linter wrap it again.
const code = changed.filter( ( file ) => /\.(?:m?[jt]sx?)$/.test( file ) );
try {
	if ( code.length ) {
		execFileSync( 'pnpm', [ 'exec', 'eslint', '--fix', '--', ...code ], {
			stdio: 'inherit',
		} );
	}
} catch {
	console.error(
		'\neslint --fix did not finish cleanly; run pnpm lint and fix what it reports.'
	);
}
console.log( `
${ total } replacements: ${ names.slug }, ${ names.snake }, Fair\\${ names.pascal }, "${ names.display }".

Next:
1. Write the one-sentence description in ${ names.slug }.php and readme.txt.
2. pnpm build, then docker compose up -d (the stack is now called ${ names.slug }).
3. Fill in docs/ARCHITECTURE.md.` );
