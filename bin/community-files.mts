/**
 * The community files GitHub shows in a plugin repository (CONTRIBUTING.md, SECURITY.md, issue and pull
 * request templates) come from conventions `community/`, with the plugin's slug, name and support link filled
 * in. Only reading here, so it stays testable; bin/community.mts writes the files.
 */
import { readdirSync } from 'node:fs';
import { join, relative } from 'node:path';

/** Where conventions `community/` is in a plugin; its layout is the layout of the copies. */
export const COMMUNITY_SOURCE = '.wpfair/community';

/** Folders that belong to the copy completely: a file there that the source no longer has is deleted. */
export const COMMUNITY_OWNED = [ '.github/ISSUE_TEMPLATE' ];

/** Every entry below `dir` that is not a folder (files and symlinks, not followed), as sorted paths relative to it. */
export const listFiles = ( dir: string ) =>
	readdirSync( dir, { recursive: true, withFileTypes: true } )
		.filter( ( entry ) => ! entry.isDirectory() )
		.map( ( entry ) =>
			relative( dir, join( entry.parentPath, entry.name ) )
		)
		.sort();

export type CommunityValues = {
	slug: string;
	name: string;
	support_url: string;
};

/** A header field of the main file, read the way WordPress reads it (get_file_data). */
const field = ( header: string, name: string ) =>
	header
		.match( new RegExp( `^[ \\t/*#@]*${ name }:(.*)$`, 'mi' ) )?.[ 1 ]
		.trim() || undefined;

/**
 * The placeholder values from the slug (`name` in package.json) and the main file's header, or the reason
 * they cannot be read. A plugin with an `Update URI` is updated from wpfair.com and has no WordPress.org
 * forum (WordPress.org does not allow that header): its support link is its `Plugin URI`.
 */
export function communityValues(
	slug: string,
	header: string
): CommunityValues | string {
	// The product name: the header holds the directory title "Fair X – <functions>" (Plugin Check wants it
	// equal to the readme's), the files name the plugin by the part before " – ".
	const name = field( header, 'Plugin Name' )?.split( ' – ' )[ 0 ].trim();
	if ( ! slug || ! name ) {
		return `Plugin Name: not found in ${ slug }.php (the main file named after "name" in package.json).`;
	}
	if ( ! field( header, 'Update URI' ) ) {
		return {
			slug,
			name,
			support_url: `https://wordpress.org/support/plugin/${ slug }/`,
		};
	}
	const uri = field( header, 'Plugin URI' );
	return uri
		? { slug, name, support_url: uri }
		: `Plugin URI: not found in ${ slug }.php; a plugin with an Update URI needs it as its support link.`;
}

/** Fills `{{slug}}`, `{{name}}` and `{{support_url}}`; throws, naming the file, when another `{{…}}` is left. */
export function renderCommunity(
	text: string,
	values: CommunityValues,
	file: string
): string {
	const out = text.replace(
		/\{\{(slug|name|support_url)\}\}/g,
		( _, key: keyof CommunityValues ) => values[ key ]
	);
	const left = out.match( /\{\{.*?\}\}/ );
	if ( left ) {
		throw new Error(
			`${ file }: unknown placeholder ${ left[ 0 ] } (known: {{slug}}, {{name}}, {{support_url}}).`
		);
	}
	return out;
}
