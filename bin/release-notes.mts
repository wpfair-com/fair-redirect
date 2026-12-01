/**
 * `node bin/release-notes.mts <version>`: run by the release workflow for tag v<version>. Stops unless the
 * plugin header, readme.txt Stable tag and package.json all hold <version> and its readme.txt changelog entry
 * has no template placeholder left (`<YYYY-MM-DD>`); prints that entry as release notes. A pre-release
 * without an entry gets a one-line note.
 */
import { readFileSync } from 'node:fs';
import {
	changelogEntry,
	changelogPlaceholders,
	readVersions,
} from './version.mts';

const version = process.argv[ 2 ] ?? '';
const pkg = JSON.parse( readFileSync( 'package.json', 'utf8' ) ) as {
	name: string;
};
const files = {
	header: readFileSync( `${ pkg.name }.php`, 'utf8' ),
	readme: readFileSync( 'readme.txt', 'utf8' ),
	pkg: readFileSync( 'package.json', 'utf8' ),
};
const places = {
	header: `${ pkg.name }.php`,
	readme: 'readme.txt',
	pkg: 'package.json',
};
const wrong = Object.entries( readVersions( files ) ).filter(
	( [ , found ] ) => found !== version
);
if ( wrong.length ) {
	console.error(
		`The tag is ${ version }, but ${ wrong
			.map(
				( [ place, found ] ) =>
					`${ places[ place as keyof typeof places ] } has ${ found }`
			)
			.join(
				', '
			) }. Run pnpm version:set ${ version } in the release pull request.`
	);
	process.exit( 1 );
}
const placeholders = changelogPlaceholders( files.readme, version );
if ( placeholders.length ) {
	console.error(
		`The readme.txt changelog entry of ${ version } still holds ${ placeholders.join(
			', '
		) }. Fill it in the release pull request.`
	);
	process.exit( 1 );
}
const notes = changelogEntry( files.readme, version );
if ( notes ) {
	console.log( notes );
} else if ( version.includes( '-' ) ) {
	console.log(
		`Pre-release of ${ version } for testing. Not on WordPress.org.`
	);
} else {
	console.error( `readme.txt has no changelog entry = ${ version } =.` );
	process.exit( 1 );
}
