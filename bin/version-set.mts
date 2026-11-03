/**
 * `pnpm version:set <x.y.z>`: writes the version to the plugin header, readme.txt and package.json.
 * Only release pull requests run it (.wpfair/.claude/rules/releases.md).
 */
import { readFileSync, writeFileSync } from 'node:fs';
import { setVersion } from './version.mts';

const pkg = JSON.parse( readFileSync( 'package.json', 'utf8' ) ) as {
	name: string;
};
const paths = {
	header: `${ pkg.name }.php`,
	readme: 'readme.txt',
	pkg: 'package.json',
};
const version = process.argv[ 2 ] ?? '';
const result = setVersion(
	{
		header: readFileSync( paths.header, 'utf8' ),
		readme: readFileSync( paths.readme, 'utf8' ),
		pkg: readFileSync( paths.pkg, 'utf8' ),
	},
	version
);
if ( typeof result === 'string' ) {
	console.error( `${ result }\nUsage: pnpm version:set 1.2.0` );
	process.exit( 1 );
}
for ( const key of [ 'header', 'readme', 'pkg' ] as const ) {
	writeFileSync( paths[ key ], result[ key ] );
}
console.log(
	`Version ${ version } in ${ Object.values( paths ).join( ', ' ) }.`
);
