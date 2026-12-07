/**
 * Runs after `wp-build` (`pnpm build`): patches every PHP file in build/ so Plugin Check passes (#24).
 * Safe to run twice; a patched file does not change again.
 */
import { readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { join, relative } from 'node:path';
import { isFullPage, patchPhp } from './build-patch.mts';

const pkg = JSON.parse( readFileSync( 'package.json', 'utf8' ) ) as {
	name: string;
	wpPlugin: { name: string };
};

let changed = 0;
for ( const entry of readdirSync( 'build', {
	recursive: true,
	withFileTypes: true,
} ) ) {
	if ( ! entry.isFile() || ! entry.name.endsWith( '.php' ) ) {
		continue;
	}
	const file = join( entry.parentPath, entry.name );
	if ( isFullPage( relative( 'build', file ) ) ) {
		rmSync( file );
		changed++;
		continue;
	}
	const before = readFileSync( file, 'utf8' );
	const after = patchPhp(
		before,
		relative( 'build', file ),
		pkg.name,
		pkg.wpPlugin.name
	);
	if ( after !== before ) {
		writeFileSync( file, after );
		changed++;
	}
}
console.log( `Patched ${ changed } PHP files in build/ for Plugin Check.` );
