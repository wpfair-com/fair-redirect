/**
 * Help while typing a redirect: a pasted full URL becomes a path, and the match type follows what the
 * source looks like until the user picks one.
 */

const HOST = /^(?:https?:)?\/\/([^/?#]+)(.*)$/i;

/**
 * Source as users paste it: a full URL of another domain (the old site) becomes its path. A URL of
 * this site stays as it is, because only the server knows whether the site lives in a subfolder and
 * which part of the path to keep. A regular expression stays as typed.
 *
 * @param value     Typed or pasted source.
 * @param matchType Current match type.
 * @param host      Host of this site.
 */
export function cleanSource(
	value: string,
	matchType = 'exact',
	host = typeof window === 'undefined' ? '' : window.location.host
): string {
	if ( matchType === 'regex' ) {
		return value;
	}
	const match = value.trim().match( HOST );
	if ( ! match || match[ 1 ].toLowerCase() === host.toLowerCase() ) {
		return value;
	}
	return match[ 2 ] || '/';
}

/**
 * The host cleanSource() takes away, or an empty string.
 *
 * @param value     Typed or pasted source.
 * @param matchType Current match type.
 * @param host      Host of this site.
 */
export function foreignHost(
	value: string,
	matchType = 'exact',
	host = typeof window === 'undefined' ? '' : window.location.host
): string {
	if ( cleanSource( value, matchType, host ) === value ) {
		return '';
	}
	return value.trim().match( HOST )?.[ 1 ] ?? '';
}

/**
 * Whether a change added more than one character at once, as pasting does. While typing, a URL is
 * cleaned only when the field is left: cleaning "https://o" would cut the domain being typed.
 *
 * @param before Value before the change.
 * @param after  Value after the change.
 */
export const isPaste = ( before: string, after: string ): boolean =>
	after.length - before.length > 1;

/**
 * Target as users paste it, trimmed. A URL of this site becomes a path on the server, which knows the
 * home URL; doing it here would double a subfolder (/blog/blog/new).
 *
 * @param value Typed or pasted target.
 */
export function cleanTarget( value: string ): string {
	return value.trim();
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

/**
 * Whether a regular expression can match anywhere in a path: it does not start with `^/` (#117). `(a+)+$`
 * matches every path that ends in "a"; the server checks the same start (Matcher::literal()).
 *
 * @param source    Source as typed.
 * @param matchType Match type.
 */
export const unanchored = ( source: string, matchType: string ): boolean =>
	matchType === 'regex' &&
	source.trim() !== '' &&
	! source.trim().startsWith( '^/' );
