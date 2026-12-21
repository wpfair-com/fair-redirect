/**
 * Formatting every admin page needs: the message of a failed request, numbers and dates as WordPress and
 * DataViews show them, and the short date of list columns.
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
		__( 'The server did not answer.', 'wpfair-redirect' )
	);
};

/**
 * An Intl format in the admin page's language. WordPress writes some locales as tags that Intl refuses
 * (`pt-PT-ao90` for pt_PT_ao90); then the language and region alone, then the browser default.
 *
 * @param make Builds the format for a language tag, or for the browser default without one.
 */
const localized = < T >( make: ( tag?: string ) => T ): T => {
	const lang = document.documentElement.lang;
	for ( const tag of [ lang, lang.split( '-' ).slice( 0, 2 ).join( '-' ) ] ) {
		if ( ! tag ) {
			continue;
		}
		try {
			return make( tag );
		} catch {}
	}
	return make();
};

/** A number in the language of the admin page: 1,234 in English, 1.234 in German; a dash for no number. */
export const formatNumber = ( value: number ): string =>
	Number.isFinite( value )
		? localized( ( tag ) => new Intl.NumberFormat( tag ) ).format( value )
		: '–';

/**
 * ISO 8601 of a date from the REST routes: a MySQL time without a zone (`2026-11-04 09:30:00`) is UTC, as
 * WordPress stores it. '' for no date.
 *
 * @param value Date and time.
 */
const toIso = ( value: string | null | undefined ): string => {
	if ( ! value ) {
		return '';
	}
	return /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/.test( value )
		? value.replace( ' ', 'T' ) + 'Z'
		: value;
};

/**
 * Date and time in the site's time zone and format (Settings › General), as the lists show them, or a
 * dash. Takes ISO 8601 with the zone, as the REST routes send it (`2026-11-04T09:30:00Z`); a MySQL time
 * without a zone (`2026-11-04 09:30:00`) is read as UTC, like WordPress stores it. Anything else gives
 * a dash.
 *
 * @param value Date and time.
 */
export const formatDate = ( value: string | null | undefined ): string => {
	const iso = toIso( value );
	if ( ! iso || Number.isNaN( Date.parse( iso ) ) ) {
		return '–';
	}
	return dateI18n( getSettings().formats.datetime, getDate( iso ) );
};

/**
 * Short numeric date for list columns, in the language of the admin page and the site's time zone:
 * 11/10/26 in English, 10.11.26 in German; with `time` also the hour and minute. Same input as
 * `formatDate`; a dash for no date.
 *
 * @param value Date and time.
 * @param time  Adds the time of day, for lists of single events.
 */
export const formatShortDate = (
	value: string | null | undefined,
	time = false
): string => {
	const iso = toIso( value );
	const ms = iso ? Date.parse( iso ) : NaN;
	if ( Number.isNaN( ms ) ) {
		return '–';
	}
	const { timezone } = getSettings();
	const options: Intl.DateTimeFormatOptions = {
		dateStyle: 'short',
		...( time ? { timeStyle: 'short' } : {} ),
	};
	// A named zone (Europe/Berlin) knows summer time; a site set to a plain offset (UTC+1) is shifted by it.
	if ( timezone.string ) {
		try {
			return localized(
				( tag ) =>
					new Intl.DateTimeFormat( tag, {
						...options,
						timeZone: timezone.string,
					} )
			).format( ms );
		} catch {}
	}
	return localized(
		( tag ) =>
			new Intl.DateTimeFormat( tag, { ...options, timeZone: 'UTC' } )
	).format( ms + Number( timezone.offset || 0 ) * 3600000 );
};
