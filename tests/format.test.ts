// @vitest-environment jsdom
import { setSettings } from '@wordpress/date';
import { afterEach, expect, test } from 'vitest';
import { message } from '../routes/main/api';
import { formatDate, formatNumber } from '../routes/main/labels';

afterEach( () => {
	document.documentElement.lang = '';
} );

test( 'message prefers a field message and keeps the summary for a list of missing fields', () => {
	expect(
		message( {
			message: 'Invalid parameter(s): source',
			data: { params: { source: 'The source is empty.' } },
		} )
	).toBe( 'The source is empty.' );
	expect(
		message( {
			message: 'Missing parameter(s): source',
			data: { params: [ 'source' ] },
		} )
	).toBe( 'Missing parameter(s): source' );
	expect( message( undefined ) ).toBe( 'The server did not answer.' );
} );

test( 'formatNumber survives tags Intl refuses and values that are no number', () => {
	document.documentElement.lang = 'pt-PT-ao90';
	expect( formatNumber( 1234 ) ).toBe(
		new Intl.NumberFormat( 'pt-PT' ).format( 1234 )
	);
	document.documentElement.lang = 'de-DE';
	expect( formatNumber( 1234 ) ).toBe( '1.234' );
	expect( formatNumber( Number.NaN ) ).toBe( '–' );
} );

test( 'formatDate takes ISO and MySQL times as UTC and gives a dash for garbage', () => {
	setSettings( {
		l10n: {
			locale: 'de',
			months: [
				'Januar',
				'Februar',
				'März',
				'April',
				'Mai',
				'Juni',
				'Juli',
				'August',
				'September',
				'Oktober',
				'November',
				'Dezember',
			],
			monthsShort: [
				'Jan',
				'Feb',
				'Mär',
				'Apr',
				'Mai',
				'Jun',
				'Jul',
				'Aug',
				'Sep',
				'Okt',
				'Nov',
				'Dez',
			],
			weekdays: [
				'Sonntag',
				'Montag',
				'Dienstag',
				'Mittwoch',
				'Donnerstag',
				'Freitag',
				'Samstag',
			],
			weekdaysShort: [ 'So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa' ],
			meridiem: { am: 'am', pm: 'pm', AM: 'AM', PM: 'PM' },
			relative: {
				future: '%s',
				past: '%s',
				s: 's',
				ss: '%d s',
				m: 'm',
				mm: '%d m',
				h: 'h',
				hh: '%d h',
				d: 'd',
				dd: '%d d',
				M: 'M',
				MM: '%d M',
				y: 'y',
				yy: '%d y',
			},
			startOfWeek: 1,
		},
		formats: {
			time: 'H:i',
			date: 'd.m.Y',
			datetime: 'd.m.Y H:i',
			datetimeAbbreviated: 'd.m.Y H:i',
		},
		timezone: {
			offset: 1,
			offsetFormatted: '+01:00',
			string: 'Europe/Berlin',
			abbr: 'CET',
		},
	} as Parameters< typeof setSettings >[ 0 ] );
	expect( formatDate( '2026-11-04T09:30:00Z' ) ).toBe( '04.11.2026 10:30' );
	expect( formatDate( '2026-11-04 09:30:00' ) ).toBe( '04.11.2026 10:30' );
	expect( formatDate( 'garbage' ) ).toBe( '–' );
	expect( formatDate( null ) ).toBe( '–' );
} );
