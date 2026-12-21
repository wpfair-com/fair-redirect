/**
 * Texts for codes and options, shared by the tabs: one sentence per status code, match type and query mode.
 */
import { __, sprintf } from '@wordpress/i18n';
import { formatShortDate } from '../../src/patterns';

// One name per status code everywhere: dropdowns, list badges, filters, the URL tester and the trace
// (#223). The label is short, so the badge keeps the list's columns as they are; the number tells 302,
// 303 and 307 apart, and the description says what each one does.
export const CODES = [
	{
		value: '301',
		/* translators: short name of an HTTP status code; keep the number */
		label: __( '301 Permanent', 'wpfair-redirect' ),
		description: __(
			'The page has a new URL for good. Search engines move the ranking.',
			'wpfair-redirect'
		),
	},
	{
		value: '302',
		/* translators: short name of an HTTP status code; keep the number */
		label: __( '302 Temporary', 'wpfair-redirect' ),
		description: __(
			'Temporary. Search engines keep the old URL.',
			'wpfair-redirect'
		),
	},
	{
		value: '303',
		/* translators: short name of an HTTP status code; keep the number */
		label: __( '303 Temporary', 'wpfair-redirect' ),
		description: __(
			'Temporary. A form sent to the old URL is not sent again; the browser opens the target as a page.',
			'wpfair-redirect'
		),
	},
	{
		value: '307',
		/* translators: short name of an HTTP status code; keep the number */
		label: __( '307 Temporary', 'wpfair-redirect' ),
		description: __(
			'Temporary, like 302, and a form sent to the old URL goes on to the target. Good for short links.',
			'wpfair-redirect'
		),
	},
	{
		value: '308',
		/* translators: short name of an HTTP status code; keep the number */
		label: __( '308 Permanent', 'wpfair-redirect' ),
		description: __(
			'Permanent, like 301, and a form sent to the old URL goes on to the target.',
			'wpfair-redirect'
		),
	},
	{
		value: '410',
		/* translators: short name of an HTTP status code; keep the number */
		label: __( '410 Gone', 'wpfair-redirect' ),
		description: __(
			'The page was removed on purpose. Search engines drop it faster than a 404.',
			'wpfair-redirect'
		),
	},
	{
		value: '451',
		/* translators: short name of an HTTP status code; keep the number */
		label: __( '451 Legal reasons', 'wpfair-redirect' ),
		description: __(
			'The page was removed for legal reasons.',
			'wpfair-redirect'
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
					__( 'Default (%d)', 'wpfair-redirect' ),
					code
				)
			: __( 'Default', 'wpfair-redirect' ),
	},
	...codes,
];

export const REDIRECT_CODES = CODES.filter(
	( code ) => ! [ '410', '451' ].includes( code.value )
);

export const MATCH_TYPES = [
	{
		value: 'exact',
		// Not "Exact" alone, which said little in quick add and the list (#183).
		label: __( 'Exact URL', 'wpfair-redirect' ),
		description: __(
			'Only this URL, for example /old-page.',
			'wpfair-redirect'
		),
	},
	{
		value: 'wildcard',
		label: __( 'Wildcard (*)', 'wpfair-redirect' ),
		description: __(
			'A * stands for any text: /blog/* to /news/* keeps the rest of the URL.',
			'wpfair-redirect'
		),
	},
	{
		value: 'regex',
		label: __( 'Regular expression', 'wpfair-redirect' ),
		description: __(
			'A pattern like ^/product/(\\d+)$ with $1 in the target.',
			'wpfair-redirect'
		),
	},
];

export const QUERY_MODES = [
	{
		value: 'pass',
		label: __( 'Pass on', 'wpfair-redirect' ),
		description: __(
			'Ignore the query string for matching and add it to the target.',
			'wpfair-redirect'
		),
	},
	{
		value: 'ignore',
		label: __( 'Ignore', 'wpfair-redirect' ),
		description: __(
			'Ignore the query string and drop it.',
			'wpfair-redirect'
		),
	},
	{
		value: 'exact',
		label: __( 'Match exactly', 'wpfair-redirect' ),
		description: __(
			'Redirect only when the query string is exactly the one in the source.',
			'wpfair-redirect'
		),
	},
];

/**
 * Help of a query string choice: what a query string is, then what the choice does (#183).
 *
 * @param mode pass, ignore or exact.
 */
export const queryHelp = ( mode: string ): string =>
	[
		__(
			'The query string is the part of a URL after the ?, such as ?ref=news.',
			'wpfair-redirect'
		),
		QUERY_MODES.find( ( q ) => q.value === mode )?.description ?? '',
	]
		.filter( Boolean )
		.join( ' ' );

/**
 * Name of a status code as the dropdowns show it ("307 Temporary"), or the number alone
 * for a code wpfair Redirect does not send, such as another plugin's in the trace.
 *
 * @param code Status code.
 */
export const codeLabel = ( code: number ): string =>
	CODES.find( ( c ) => Number( c.value ) === code )?.label ?? String( code );

export const ORIGINS: Record< string, string > = {
	manual: __( 'Manual', 'wpfair-redirect' ),
	auto: __( 'Automatic', 'wpfair-redirect' ),
	'import-file': __( 'File import', 'wpfair-redirect' ),
};

/** Date and time of a file import from its run, which starts with the UTC time (20261111102000-ab12); '' for another value. */
export const runDate = ( run: string ): string => {
	const time = /^(\d{4})(\d\d)(\d\d)(\d\d)(\d\d)(\d\d)-/.exec( run );
	return time
		? formatShortDate(
				`${ time[ 1 ] }-${ time[ 2 ] }-${ time[ 3 ] } ${ time[ 4 ] }:${ time[ 5 ] }:${ time[ 6 ] }`,
				true
			)
		: '';
};

/** Label of an origin: manual, auto, import-file, import-file:<run> or import:<source>. */
export const originLabel = ( origin: string ): string => {
	// One file import (#112).
	const date = origin.startsWith( 'import-file:' )
		? runDate( origin.slice( 12 ) )
		: '';
	if ( date ) {
		return sprintf(
			/* translators: %s: date and time of the import */
			__( 'File import, %s', 'wpfair-redirect' ),
			date
		);
	}
	return (
		ORIGINS[ origin ] ??
		( origin.startsWith( 'import:' )
			? sprintf(
					/* translators: %s: plugin the redirect was imported from */
					__( 'Import: %s', 'wpfair-redirect' ),
					origin.slice( 7 )
				)
			: origin )
	);
};

/** Hint under the source of a regular expression that can match anywhere in a path (#117). */
export const UNANCHORED_HINT = __(
	'This pattern does not start with ^/, so it can match anywhere in a path, such as every path that ends the same way. Start it with ^/ to match from the beginning.',
	'wpfair-redirect'
);
