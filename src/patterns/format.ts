/**
 * Formatting every admin page needs: the message of a failed request, numbers and dates as WordPress and
 * DataViews show them.
 */
import { dateI18n, getDate, getSettings } from '@wordpress/date';
import { __ } from '@wordpress/i18n';

/**
 * The message of a failed request; apiFetch rejects with the REST error object. For invalid input
 * WordPress says only "Invalid parameter(s): title" and puts the real message per field in data.params.
 * For missing input `params` is a list of names, not messages; then the summary is the better text.
 */
export const errorMessage = ( error: unknown ): string => {
	const { message, data } = ( error ?? {} ) as {
		message?: string;
		data?: { params?: unknown };
	};
	const params = data?.params;
	const field =
		params && typeof params === 'object' && ! Array.isArray( params )
			? Object.values( params as Record< string, unknown > ).find(
					( value ) => typeof value === 'string' && value !== ''
				)
			: undefined;
	return (
		( field as string | undefined ) ||
		message ||
		__( 'The server did not answer.', 'fair-redirect' )
	);
};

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

/** A number in the language of the admin page: 1,234 in English, 1.234 in German; a dash for no number. */
export const formatNumber = ( value: number ): string =>
	Number.isFinite( value )
		? numberFormat( document.documentElement.lang ).format( value )
		: '–';

/**
 * Date and time in the site's time zone and format (Settings › General), as the lists show them, or a
 * dash. Takes ISO 8601 with the zone, as the REST routes send it (`2026-11-04T09:30:00Z`); a MySQL time
 * without a zone (`2026-11-04 09:30:00`) is read as UTC, like WordPress stores it. Anything else gives
 * a dash.
 *
 * @param value Date and time.
 */
export const formatDate = ( value: string | null | undefined ): string => {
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
