/**
 * Texts for codes and options, shared by the tabs: one sentence per status code, match type and query mode.
 */
import { __, sprintf } from '@wordpress/i18n';
import { formatShortDate } from '../../src/patterns';

export const CODES = [
	{
		value: '301',
		label: __( '301 Moved permanently', 'fair-redirect' ),
		description: __(
			'The page has a new URL for good. Search engines move the ranking.',
			'fair-redirect'
		),
	},
	{
		value: '302',
		label: __( '302 Found', 'fair-redirect' ),
		description: __(
			'Temporary. Search engines keep the old URL.',
			'fair-redirect'
		),
	},
	{
		value: '303',
		label: __( '303 See other', 'fair-redirect' ),
		description: __(
			'Temporary, the browser always loads the target with GET.',
			'fair-redirect'
		),
	},
	{
		value: '307',
		label: __( '307 Temporary redirect', 'fair-redirect' ),
		description: __(
			'Temporary and keeps the request method. Good for short links.',
			'fair-redirect'
		),
	},
	{
		value: '308',
		label: __( '308 Permanent redirect', 'fair-redirect' ),
		description: __(
			'Permanent and keeps the request method.',
			'fair-redirect'
		),
	},
	{
		value: '410',
		label: __( '410 Gone', 'fair-redirect' ),
		description: __(
			'The page was removed on purpose. Search engines drop it faster than a 404.',
			'fair-redirect'
		),
	},
	{
		value: '451',
		label: __( '451 Unavailable for legal reasons', 'fair-redirect' ),
		description: __(
			'The page was removed for legal reasons.',
			'fair-redirect'
		),
	},
];

/** Value of the "Default" option; the select shows an empty value as nothing chosen. Never sent. */
export const DEFAULT_CODE = 'default';

/**
 * The codes with "Default" first, so the default stays selectable after another code was picked. Without
 * a code the server takes the one from the settings. `code` names it once it is known.
 */
export const withDefault = ( codes: typeof CODES, code: number ) => [
	{
		value: DEFAULT_CODE,
		label: code
			? sprintf(
					/* translators: %d: status code from the settings, such as 301 */
					__( 'Default (%d)', 'fair-redirect' ),
					code
				)
			: __( 'Default', 'fair-redirect' ),
	},
	...codes,
];

export const REDIRECT_CODES = CODES.filter(
	( code ) => ! [ '410', '451' ].includes( code.value )
);

export const MATCH_TYPES = [
	{
		value: 'exact',
		label: __( 'Exact', 'fair-redirect' ),
		description: __(
			'Only this URL, for example /old-page.',
			'fair-redirect'
		),
	},
	{
		value: 'wildcard',
		label: __( 'Wildcard', 'fair-redirect' ),
		description: __(
			'A * stands for any text: /blog/* to /news/* keeps the rest of the URL.',
			'fair-redirect'
		),
	},
	{
		value: 'regex',
		label: __( 'Regular expression', 'fair-redirect' ),
		description: __(
			'A pattern like ^/product/(\\d+)$ with $1 in the target.',
			'fair-redirect'
		),
	},
];

export const QUERY_MODES = [
	{
		value: 'pass',
		label: __( 'Pass on', 'fair-redirect' ),
		description: __(
			'Ignore the query string for matching and add it to the target.',
			'fair-redirect'
		),
	},
	{
		value: 'ignore',
		label: __( 'Ignore', 'fair-redirect' ),
		description: __(
			'Ignore the query string and drop it.',
			'fair-redirect'
		),
	},
	{
		value: 'exact',
		label: __( 'Match exactly', 'fair-redirect' ),
		description: __(
			'Redirect only when the query string is exactly the one in the source.',
			'fair-redirect'
		),
	},
];

export const ORIGINS: Record< string, string > = {
	manual: __( 'Manual', 'fair-redirect' ),
	auto: __( 'Automatic', 'fair-redirect' ),
	'import-file': __( 'File import', 'fair-redirect' ),
};

/** Label of an origin: manual, auto, import-file, import-file:<run> or import:<source>. */
export const originLabel = ( origin: string ): string => {
	// One file import (#112): its run starts with the UTC time, 20261111102000-ab12.
	const run = /^import-file:(\d{4})(\d\d)(\d\d)(\d\d)(\d\d)(\d\d)-/.exec(
		origin
	);
	if ( run ) {
		return sprintf(
			/* translators: %s: date and time of the import */
			__( 'File import, %s', 'fair-redirect' ),
			formatShortDate(
				`${ run[ 1 ] }-${ run[ 2 ] }-${ run[ 3 ] } ${ run[ 4 ] }:${ run[ 5 ] }:${ run[ 6 ] }`,
				true
			)
		);
	}
	return (
		ORIGINS[ origin ] ??
		( origin.startsWith( 'import:' )
			? sprintf(
					/* translators: %s: plugin the redirect was imported from */
					__( 'Import: %s', 'fair-redirect' ),
					origin.slice( 7 )
				)
			: origin )
	);
};

/** Hint under the source of a regular expression that can match anywhere in a path (#117). */
export const UNANCHORED_HINT = __(
	'This pattern does not start with ^/, so it can match anywhere in a path, such as every path that ends the same way. Start it with ^/ to match from the beginning.',
	'fair-redirect'
);
