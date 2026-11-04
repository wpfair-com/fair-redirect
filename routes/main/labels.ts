/**
 * Texts for codes and options, shared by the tabs: one sentence per status code, match type and query mode.
 */
import { dateI18n, getDate, getSettings } from '@wordpress/date';
import { __, sprintf } from '@wordpress/i18n';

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

/** Label of an origin: manual, auto, import-file or import:<source>. */
export const originLabel = ( origin: string ): string =>
	ORIGINS[ origin ] ??
	( origin.startsWith( 'import:' )
		? sprintf(
				/* translators: %s: plugin the redirect was imported from */
				__( 'Import: %s', 'fair-redirect' ),
				origin.slice( 7 )
			)
		: origin );

/**
 * The number format of the admin page's language. WordPress writes some locales as tags that Intl
 * refuses (`pt-PT-ao90` for pt_PT_ao90); then the language and region alone, then the browser default.
 *
 * @param lang Language tag of the page.
 */
const numberFormat = ( lang: string ): Intl.NumberFormat => {
	for ( const tag of [ lang, lang.split( '-' ).slice( 0, 2 ).join( '-' ) ] ) {
		if ( ! tag ) {
			continue;
		}
		try {
			return new Intl.NumberFormat( tag );
		} catch {}
	}
	return new Intl.NumberFormat();
};

/** Number in the site's language; a dash for no number (wpfair-com/boilerplate#102). */
export const formatNumber = ( value: number ): string =>
	Number.isFinite( value )
		? numberFormat( document.documentElement.lang ).format( value )
		: '–';

/**
 * Date and time in the site's time zone and format, as the lists (DataViews) show them, or a dash. Takes
 * ISO 8601 with the zone, as the REST routes send it; a MySQL time without zone is read as UTC, like
 * WordPress stores it; anything else gives a dash.
 *
 * @param value Date and time.
 */
export const formatDate = ( value: string | null ): string => {
	if ( ! value ) {
		return '–';
	}
	const iso = /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/.test( value )
		? value.replace( ' ', 'T' ) + 'Z'
		: value;
	if ( Number.isNaN( Date.parse( iso ) ) ) {
		return '–';
	}
	return dateI18n( getSettings().formats.datetime, getDate( iso ) );
};
