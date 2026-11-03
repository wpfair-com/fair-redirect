/**
 * Names for `pnpm rename`: checks slug and display name and replaces every form of the boilerplate's
 * name in a text. No file access here, so it stays testable; bin/rename.mts does the files.
 */

export const TEMPLATE_SLUG = 'fair-boilerplate';

export type Names = {
	/** `fair-redirect`: folder, main file, text domain, page IDs, CSS. */
	slug: string;
	/** `fair_redirect`: PHP functions, options, hooks. */
	snake: string;
	/** `FAIR_REDIRECT`: PHP constants. */
	upper: string;
	/** `Fair\Redirect`: PHP namespace, without the backslash. */
	pascal: string;
	/** `Fair Redirect`: plugin name, menu, readme. */
	display: string;
};

/** Returns the names for a new plugin, or the reason they are not valid. */
export function namesFor( slug: string, display: string ): Names | string {
	// The name starts with a letter: it becomes the PHP namespace `Fair\<Name>`, and `Fair\2fa` is not valid PHP.
	if ( ! /^fair-[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/.test( slug ) ) {
		return `The slug "${ slug }" is not valid. Use fair-<name> in lowercase letters, digits and hyphens, starting with a letter, for example fair-redirect.`;
	}
	if ( slug === TEMPLATE_SLUG ) {
		return 'The slug is still fair-boilerplate. Choose the slug of the new plugin.';
	}
	if ( ! /^Fair [A-Z0-9][A-Za-z0-9]*(?: [A-Za-z0-9]+)*$/.test( display ) ) {
		return `The display name "${ display }" is not valid. Use "Fair <Name>", for example "Fair Redirect".`;
	}
	if ( /\b(?:WordPress|WP)\b/i.test( display ) ) {
		return 'The display name must not contain WordPress or WP (.wpfair/.claude/rules/voice.md).';
	}
	const words = slug.split( '-' );
	return {
		slug,
		snake: words.join( '_' ),
		upper: words.join( '_' ).toUpperCase(),
		pascal: words
			.slice( 1 )
			.map( ( w ) => w[ 0 ].toUpperCase() + w.slice( 1 ) )
			.join( '' ),
		display,
	};
}

/** Replaces every form of the boilerplate's name; returns the new text and the number of replacements. */
export function renameText(
	text: string,
	names: Names
): { text: string; count: number } {
	let count = 0;
	const replacements: [ RegExp, string ][] = [
		[ /fair-boilerplate/g, names.slug ],
		[ /fair_boilerplate/g, names.snake ],
		[ /FAIR_BOILERPLATE/g, names.upper ],
		// One or more backslashes: `Fair\Boilerplate` in PHP, `Fair\\Boilerplate` inside strings and JSON.
		[ /Fair(\\+)Boilerplate/g, `Fair$1${ names.pascal }` ],
		[ /Fair Boilerplate/g, names.display ],
	];
	for ( const [ pattern, replacement ] of replacements ) {
		text = text.replace( pattern, ( ...match ) => {
			count++;
			return replacement.replace( '$1', match[ 1 ] );
		} );
	}
	return { text, count };
}
