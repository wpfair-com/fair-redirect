/**
 * Help while typing a redirect: a pasted full URL becomes a path, and the match type follows what the
 * source looks like until the user picks one.
 */

const HOST = /^(?:https?:)?\/\/([^/?#]+)(.*)$/i;

/**
 * Source as users paste it: a full URL becomes its path (the request always comes to this site).
 * A regular expression stays as typed.
 *
 * @param value     Typed or pasted source.
 * @param matchType Current match type.
 */
export function cleanSource( value: string, matchType = 'exact' ): string {
	if ( matchType === 'regex' ) {
		return value;
	}
	const match = value.trim().match( HOST );
	if ( ! match ) {
		return value;
	}
	return match[ 2 ] || '/';
}

/**
 * Target as users paste it: a URL of this site becomes its path, so the redirect survives a domain move.
 *
 * @param value Typed or pasted target.
 * @param host  Host of this site.
 */
export function cleanTarget(
	value: string,
	host = window.location.host
): string {
	const match = value.trim().match( HOST );
	if ( ! match || match[ 1 ].toLowerCase() !== host.toLowerCase() ) {
		return value;
	}
	return match[ 2 ] || '/';
}

/**
 * The match type a source looks like: ^ or $ means a regular expression, * a wildcard.
 *
 * @param source Source.
 */
export function detectMatchType(
	source: string
): 'exact' | 'wildcard' | 'regex' {
	const value = source.trim();
	if (
		value.startsWith( '^' ) ||
		( value.endsWith( '$' ) && value.length > 1 )
	) {
		return 'regex';
	}
	return value.includes( '*' ) ? 'wildcard' : 'exact';
}
