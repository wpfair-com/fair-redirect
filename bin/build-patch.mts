/**
 * Makes the PHP that `@wordpress/build` generates pass Plugin Check (#24); bin/patch-build.mts applies it
 * to build/ after every `pnpm build`. No file access here, so it stays testable.
 *
 * - Every file stops when loaded directly: `defined( 'ABSPATH' ) || exit;`.
 * - `__()` without a text domain gets the plugin's; `wp_die( __() )` is escaped.
 * - Top-level variables of the loader files get the plugin prefix, so they do not collide with globals
 *   of other plugins.
 * - The critical CSS that `page-wp-admin.php` prints as a `<style>` tag goes through `wp_add_inline_style()`
 *   on the page's prerequisites style instead, so it prints in the head (WordPress.org review: "Use
 *   wp_enqueue commands", #237).
 * - The two hook names with a hyphen in `page-wp-admin.php` and the global the routes loader names from
 *   a variable get a `phpcs:ignore` with the reason: the generator chose them, they start with the plugin
 *   slug, and the plugin hooks into `<page>-wp-admin_init` (#244).
 * - `pages.php` no longer loads `page.php`, the full-page mode for `admin.php?page=<page>`, which prints its
 *   own HTML document with `<style>` and `<script>` tags; the plugin uses the wp-admin mode only, and
 *   bin/patch-build.mts deletes those files (#237).
 *
 * shortcut: string patches against the output of `@wordpress/build` 0.26. When that output changes, Plugin
 * Check shows what is left. Report upstream so the generator does this itself.
 */

const GUARD = "defined( 'ABSPATH' ) || exit;";

const HOOK_IGNORE =
	'// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- named by @wordpress/build after the page slug, which starts with the plugin slug.';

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
	if ( file.endsWith( '/page-wp-admin.php' ) ) {
		text = inlineStyle( text );
		// Only hooks of a page whose slug starts with the plugin slug: another page name is a real finding.
		const page = `${ escapeRegExp( slug ) }(?:-[a-z0-9-]+)?`;
		text = ignoreLine(
			text,
			new RegExp(
				`^(\\t*do_action\\( '${ page }-wp-admin_init' \\);)$`,
				'm'
			),
			HOOK_IGNORE
		);
		text = ignoreLine(
			text,
			new RegExp(
				`^(\\t*'${ page }-wp-admin_boot_dependencies',)$`,
				'm'
			),
			HOOK_IGNORE
		);
	}
	if ( 'routes.php' === file ) {
		text = ignoreLine(
			text,
			/^(\t*\$GLOBALS\[ \$\w*global_name \] = [^;\n]+;)$/m,
			'// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- the name starts with the plugin prefix (@wordpress/build).'
		);
	}
	if ( 'pages.php' === file ) {
		text = text.replace(
			/^\s*__DIR__ \. '\/pages\/[^']+\/page\.php',\n/gm,
			''
		);
	}
	if ( LOADERS.has( file ) ) {
		text = text.replace( /\$([a-zA-Z_]\w*)/g, ( match, name: string ) =>
			KEEP.has( name ) || name.startsWith( `${ prefix }_` )
				? match
				: `$${ prefix }_${ name }`
		);
	}
	return text;
}

/** Whether a file in build/ is the full-page mode that bin/patch-build.mts deletes. */
export function isFullPage( file: string ): boolean {
	return /^pages\/[^/]+\/page\.php$/.test( file.replaceAll( '\\', '/' ) );
}

/**
 * Moves the `<style>` block of the render function into `wp_add_inline_style()` on the prerequisites style
 * the enqueue function registers. Unchanged when either is missing, so Plugin Check and the test show it.
 */
function inlineStyle( text: string ): string {
	const style = /\n\t<style>\n([\s\S]*?)\n\t<\/style>/.exec( text );
	const enqueue =
		/\n(\t+)wp_enqueue_style\( '([^']+-wp-admin-prerequisites)' \);/.exec(
			text
		);
	if ( ! style || ! enqueue ) {
		return text;
	}
	const [ , indent, handle ] = enqueue;
	const css = style[ 1 ].replace( /^\t\t/gm, '' ).trim();
	const add = `\n\n${ indent }// Critical styles to prevent layout shifts, printed in the head.\n${ indent }wp_add_inline_style(\n${ indent }\t'${ handle }',\n${ indent }\t<<<'CSS'\n${ css }\nCSS\n${ indent });`;
	return text
		.replace( style[ 0 ], '' )
		.replace( enqueue[ 0 ], enqueue[ 0 ] + add );
}

/** Appends a `phpcs:ignore` comment to the line `line` matches; unchanged when it has one or is missing. */
function ignoreLine( text: string, line: RegExp, comment: string ): string {
	return text.replace( line, ( match: string ) =>
		match.includes( 'phpcs:ignore' ) ? match : `${ match } ${ comment }`
	);
}

/** A string as a literal part of a regular expression. */
function escapeRegExp( text: string ): string {
	return text.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );
}
