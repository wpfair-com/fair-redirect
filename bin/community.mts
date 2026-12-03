/**
 * Part of `pnpm rules`: writes the community files GitHub shows in the repository (CONTRIBUTING.md,
 * SECURITY.md, issue and pull request templates) from conventions `community/` (`.wpfair/community/`) with
 * this plugin's values. Writes only what differs. Without `.wpfair/community/` (no access to conventions) it
 * changes nothing. tests/community.test.ts fails when a committed copy differs.
 */
import {
	existsSync,
	lstatSync,
	mkdirSync,
	readFileSync,
	rmSync,
	writeFileSync,
} from 'node:fs';
import { dirname, join } from 'node:path';
import {
	COMMUNITY_OWNED,
	COMMUNITY_SOURCE,
	communityValues,
	listFiles,
	renderCommunity,
} from './community-files.mts';

if ( ! existsSync( COMMUNITY_SOURCE ) ) {
	process.exit( 0 );
}
const { name: slug } = JSON.parse( readFileSync( 'package.json', 'utf8' ) ) as {
	name: string;
};
const values = communityValues(
	slug,
	existsSync( `${ slug }.php` ) ? readFileSync( `${ slug }.php`, 'utf8' ) : ''
);
if ( typeof values === 'string' ) {
	console.error( `pnpm rules, community files: ${ values }` );
	process.exit( 1 );
}

const sources = listFiles( COMMUNITY_SOURCE );

// Render everything first, so a broken source writes nothing.
let rendered: [ string, string ][];
try {
	rendered = sources.map( ( file ) => [
		file,
		renderCommunity(
			readFileSync( join( COMMUNITY_SOURCE, file ), 'utf8' ),
			values,
			file
		),
	] );
} catch ( error ) {
	console.error(
		`pnpm rules, community files: ${ ( error as Error ).message }`
	);
	process.exit( 1 );
}
// A symlink on the way would write or delete outside the repository: refuse before changing anything.
const linked = [ ...sources, ...COMMUNITY_OWNED ]
	.flatMap( ( file ) =>
		file
			.split( '/' )
			.map( ( _, i, parts ) => parts.slice( 0, i + 1 ).join( '/' ) )
	)
	.find( ( path ) =>
		lstatSync( path, { throwIfNoEntry: false } )?.isSymbolicLink()
	);
if ( linked ) {
	console.error(
		`pnpm rules, community files: ${ linked } is a symlink; replace it with a plain file or folder. Nothing changed.`
	);
	process.exit( 1 );
}

for ( const [ file, text ] of rendered ) {
	if ( existsSync( file ) && readFileSync( file, 'utf8' ) === text ) {
		continue;
	}
	mkdirSync( dirname( file ), { recursive: true } );
	writeFileSync( file, text );
	console.log( `Community file written: ${ file }` );
}
for ( const dir of COMMUNITY_OWNED.filter( ( d ) => existsSync( d ) ) ) {
	for ( const file of listFiles( dir ).map( ( f ) => `${ dir }/${ f }` ) ) {
		if ( ! sources.includes( file ) ) {
			rmSync( file );
			console.log( `Community file removed: ${ file }` );
		}
	}
}
