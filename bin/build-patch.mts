/**
 * Makes the PHP that `@wordpress/build` generates pass Plugin Check (#24); bin/patch-build.mts applies it
 * to build/ after every `pnpm build`. No file access here, so it stays testable.
 *
 * - Every file stops when loaded directly: `defined( 'ABSPATH' ) || exit;`.
 * - `__()` without a text domain gets the plugin's; `wp_die( __() )` is escaped.
 * - Top-level variables of the loader files get the plugin prefix, so they do not collide with globals
 *   of other plugins.
 *
 * shortcut: string patches against the output of `@wordpress/build` 0.26. When that output changes, Plugin
 * Check shows what is left. Report upstream so the generator does this itself.
 */

const GUARD = "defined( 'ABSPATH' ) || exit;";

// Loader files that run code at the top level of the plugin's main file.
const LOADERS = new Set( [ 'build.php', 'routes.php', 'pages.php' ] );

// Variables PHP or WordPress own; everything else in a loader file is ours to rename.
const KEEP = new Set( [
	'GLOBALS',
	'this',
	'_GET',
	'_POST',
	'_SERVER',
	'_REQUEST',
	'_COOKIE',
	'_FILES',
	'_ENV',
	'_SESSION',
] );

/** Returns the patched PHP for a file in build/ (`file` relative to build/). */
export function patchPhp(
	text: string,
	file: string,
	slug: string,
	prefix: string
): string {
	if ( ! text.includes( GUARD ) ) {
		// After the file docblock; one-line asset files get it right after the opening tag.
		const docblockEnd = text.indexOf( '*/\n' );
		text =
			docblockEnd >= 0 && text.startsWith( '<?php\n/**' )
				? `${ text.slice( 0, docblockEnd + 3 ) }\n${ GUARD }\n${ text.slice(
						docblockEnd + 3
					) }`
				: text.replace( /^<\?php\s*/, `<?php ${ GUARD } ` );
	}
	text = text
		.replace( /(wp_die\(\s*)__\(/g, '$1esc_html__(' )
		.replace(
			/\b((?:esc_html)?__)\(\s*('(?:[^'\\]|\\.)*')\s*\)/g,
			`$1( $2, '${ slug }' )`
		);
	if ( LOADERS.has( file ) ) {
		text = text.replace( /\$([a-zA-Z_]\w*)/g, ( match, name: string ) =>
			KEEP.has( name ) || name.startsWith( `${ prefix }_` )
				? match
				: `$${ prefix }_${ name }`
		);
	}
	return text;
}
