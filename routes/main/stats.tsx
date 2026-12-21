/**
 * Pieces of the statistics (#11, #141): the chart of hits per day, bars of counts, names of devices,
 * browsers and countries, the small chart of the lists and the link to the Statistics tab. Counted
 * without IP addresses or cookies (src/class-stats.php). The line chart answers one question (how often
 * was it used, and when), so it is not decorative (design.md); the numbers are also in a table for screen
 * readers.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { Text } from '@wordpress/ui';
import type React from 'react';
import type { MouseEvent } from 'react';
import { formatNumber, useGoToTab } from '../../src/patterns';
import type { DayStat, Redirect } from './api';

const DAYS = 30;

/** The last 30 UTC days with zeros where nothing was counted. */
export function fillDays( days: DayStat[], today = new Date() ): DayStat[] {
	const byDay = new Map( days.map( ( d ) => [ d.day, d ] ) );
	const filled: DayStat[] = [];
	for ( let i = DAYS - 1; i >= 0; i-- ) {
		const date = new Date( today );
		date.setUTCDate( date.getUTCDate() - i );
		const day = date.toISOString().slice( 0, 10 );
		filled.push( byDay.get( day ) ?? { day, hits: 0, mobile: 0, bots: 0 } );
	}
	return filled;
}

/** Every UTC day from `from` to `to` (Y-m-d), with zeros where nothing was counted. */
export function fillRange(
	days: DayStat[],
	from: string,
	to: string
): DayStat[] {
	const byDay = new Map( days.map( ( d ) => [ d.day, d ] ) );
	const filled: DayStat[] = [];
	const date = new Date( `${ from }T00:00:00Z` );
	const last = new Date( `${ to }T00:00:00Z` );
	while ( date <= last ) {
		const day = date.toISOString().slice( 0, 10 );
		filled.push( byDay.get( day ) ?? { day, hits: 0, mobile: 0, bots: 0 } );
		date.setUTCDate( date.getUTCDate() + 1 );
	}
	return filled;
}

/** Share in percent, rounded. */
export const share = ( part: number, total: number ) =>
	total ? Math.round( ( part / total ) * 100 ) : 0;

/** SVG path through the points; x and y in the 0–100 box of the chart. */
const linePath = ( points: [ number, number ][] ) =>
	points
		.map(
			( [ x, y ], i ) =>
				`${ i ? 'L' : 'M' }${ x.toFixed( 2 ) },${ y.toFixed( 2 ) }`
		)
		.join( ' ' );

/** Words of the chart: clicks of a short link, hits of every redirect, or both together (the Overview, #206). */
const NOUNS = {
	clicks: {
		caption: () => __( 'Clicks per day', 'wpfair-redirect' ),
		column: () => __( 'Clicks', 'wpfair-redirect' ),
		none: () => __( 'No clicks in the last 30 days.', 'wpfair-redirect' ),
		noneInRange: () => __( 'No clicks in this period.', 'wpfair-redirect' ),
		inRange: ( n: number ) =>
			/* translators: %s: number of clicks */
			_n(
				'%s click in this period',
				'%s clicks in this period',
				n,
				'wpfair-redirect'
			),
		day: ( n: number ) =>
			/* translators: %s: number of clicks */
			_n( '%s click', '%s clicks', n, 'wpfair-redirect' ),
		total: ( n: number ) =>
			/* translators: %s: number of clicks */
			_n(
				'%s click in the last 30 days',
				'%s clicks in the last 30 days',
				n,
				'wpfair-redirect'
			),
	},
	hits: {
		caption: () => __( 'Hits per day', 'wpfair-redirect' ),
		column: () => __( 'Hits', 'wpfair-redirect' ),
		none: () => __( 'No hits in the last 30 days.', 'wpfair-redirect' ),
		noneInRange: () => __( 'No hits in this period.', 'wpfair-redirect' ),
		inRange: ( n: number ) =>
			/* translators: %s: number of hits */
			_n(
				'%s hit in this period',
				'%s hits in this period',
				n,
				'wpfair-redirect'
			),
		day: ( n: number ) =>
			/* translators: %s: number of hits */
			_n( '%s hit', '%s hits', n, 'wpfair-redirect' ),
		total: ( n: number ) =>
			/* translators: %s: number of hits */
			_n(
				'%s hit in the last 30 days',
				'%s hits in the last 30 days',
				n,
				'wpfair-redirect'
			),
	},
	both: {
		caption: () => __( 'Hits and clicks per day', 'wpfair-redirect' ),
		column: () => __( 'Hits and clicks', 'wpfair-redirect' ),
		none: () =>
			__( 'No hits or clicks in the last 30 days.', 'wpfair-redirect' ),
		noneInRange: () =>
			__( 'No hits or clicks in this period.', 'wpfair-redirect' ),
		inRange: ( n: number ) =>
			/* translators: %s: number of hits and clicks */
			_n(
				'%s hit or click in this period',
				'%s hits and clicks in this period',
				n,
				'wpfair-redirect'
			),
		day: ( n: number ) =>
			/* translators: %s: number of hits and clicks */
			_n( '%s hit or click', '%s hits and clicks', n, 'wpfair-redirect' ),
		total: ( n: number ) =>
			/* translators: %s: number of hits and clicks */
			_n(
				'%s hit or click in the last 30 days',
				'%s hits and clicks in the last 30 days',
				n,
				'wpfair-redirect'
			),
	},
};

export function DayChart( {
	days,
	noun = 'clicks',
	range = false,
}: {
	days: DayStat[];
	noun?: keyof typeof NOUNS;
	/** Any range of days (the statistics page), not the last 30: the texts say "in this period". */
	range?: boolean;
} ) {
	const max = Math.max( 1, ...days.map( ( d ) => d.hits ) );
	const total = days.reduce( ( sum, d ) => sum + d.hits, 0 );
	const legend = range
		? NOUNS[ noun ].inRange( total )
		: NOUNS[ noun ].total( total );
	// An empty chart showed a flat line, the axis "1" and a tip "0 clicks" on every day (#117).
	if ( ! total ) {
		return (
			<Text variant="body-sm" className="fair-muted">
				{ range ? NOUNS[ noun ].noneInRange() : NOUNS[ noun ].none() }
			</Text>
		);
	}
	const x = ( i: number ) => ( i / Math.max( 1, days.length - 1 ) ) * 100;
	// 8 % headroom so the peak does not touch the top edge.
	const y = ( value: number ) => 100 - ( value / max ) * 92;
	const clicks = days.map( ( d, i ): [ number, number ] => [
		x( i ),
		y( d.hits ),
	] );
	const bots = days.map( ( d, i ): [ number, number ] => [
		x( i ),
		y( d.bots ),
	] );
	const area = `${ linePath( clicks ) } L100,100 L0,100 Z`;
	const dayLabel = ( day: string ) =>
		new Intl.DateTimeFormat( document.documentElement.lang || undefined, {
			day: 'numeric',
			month: 'short',
			timeZone: 'UTC',
		} ).format( new Date( `${ day }T00:00:00Z` ) );
	return (
		<figure className="fair-chart">
			<div className="fair-chart__frame">
				<span className="fair-chart__max" aria-hidden="true">
					{ formatNumber( max ) }
				</span>
				<svg
					className="fair-chart__svg"
					viewBox="0 0 100 100"
					preserveAspectRatio="none"
					aria-hidden="true"
				>
					{ [ 25, 50, 75 ].map( ( line ) => (
						<line
							key={ line }
							className="fair-chart__grid"
							x1="0"
							x2="100"
							y1={ line }
							y2={ line }
							vectorEffect="non-scaling-stroke"
						/>
					) ) }
					<path className="fair-chart__area" d={ area } />
					<path
						className="fair-chart__line fair-chart__line--clicks"
						d={ linePath( clicks ) }
						vectorEffect="non-scaling-stroke"
					/>
					<path
						className="fair-chart__line fair-chart__line--bots"
						d={ linePath( bots ) }
						vectorEffect="non-scaling-stroke"
					/>
				</svg>
				<div className="fair-chart__hover" aria-hidden="true">
					{ days.map( ( d ) => (
						<div
							key={ d.day }
							className="fair-chart__slot"
							style={
								{
									'--fair-chart-y': `${ y( d.hits ) }%`,
								} as React.CSSProperties
							}
						>
							<span className="fair-chart__dot" />
							<span className="fair-chart__tip">
								<strong>{ dayLabel( d.day ) }</strong>
								<span>
									{ sprintf(
										NOUNS[ noun ].day( d.hits ),
										formatNumber( d.hits )
									) }
								</span>
								{ d.bots > 0 && (
									<span>
										{ sprintf(
											/* translators: %s: number of bot clicks */
											__(
												'%s by bots',
												'wpfair-redirect'
											),
											formatNumber( d.bots )
										) }
									</span>
								) }
							</span>
						</div>
					) ) }
				</div>
			</div>
			<div className="fair-chart__axis" aria-hidden="true">
				<span>{ dayLabel( days[ 0 ].day ) }</span>
				<span>{ dayLabel( days[ days.length - 1 ].day ) }</span>
			</div>
			<figcaption className="fair-chart__legend">
				<span className="fair-chart__key">
					{ sprintf( legend, formatNumber( total ) ) }
				</span>
				<span className="fair-chart__key fair-chart__key--bots">
					{ __( 'of these by bots', 'wpfair-redirect' ) }
				</span>
			</figcaption>
			<table className="screen-reader-text">
				<caption>{ NOUNS[ noun ].caption() }</caption>
				<thead>
					<tr>
						<th>{ __( 'Day', 'wpfair-redirect' ) }</th>
						<th>{ NOUNS[ noun ].column() }</th>
						<th>{ __( 'Bots', 'wpfair-redirect' ) }</th>
					</tr>
				</thead>
				<tbody>
					{ days
						.filter( ( d ) => d.hits )
						.map( ( d ) => (
							<tr key={ d.day }>
								<td>{ dayLabel( d.day ) }</td>
								<td>{ d.hits }</td>
								<td>{ d.bots }</td>
							</tr>
						) ) }
				</tbody>
			</table>
		</figure>
	);
}

/** Names of device types and browser families of Stats::device() and Stats::browser(). */
export const DEVICES: Record< string, string > = {
	desktop: __( 'Desktop', 'wpfair-redirect' ),
	mobile: __( 'Mobile', 'wpfair-redirect' ),
	tablet: __( 'Tablet', 'wpfair-redirect' ),
	// Imported clicks beyond the user agents an import reads (#207).
	unknown: __( 'Unknown', 'wpfair-redirect' ),
	bot: __( 'Bots', 'wpfair-redirect' ),
};
export const BROWSERS: Record< string, string > = {
	chrome: 'Chrome',
	safari: 'Safari',
	firefox: 'Firefox',
	edge: 'Edge',
	opera: 'Opera',
	samsung: 'Samsung Internet',
	bot: __( 'Bots', 'wpfair-redirect' ),
	other: __( 'Other', 'wpfair-redirect' ),
};

/** A country code in the language of the admin page, "Unknown" without one. */
export const countryName = ( code: string ) => {
	if ( code === 'unknown' ) {
		return __( 'Unknown', 'wpfair-redirect' );
	}
	try {
		return (
			new Intl.DisplayNames( [ document.documentElement.lang || 'en' ], {
				type: 'region',
			} ).of( code ) ?? code
		);
	} catch {
		return code;
	}
};

/** Horizontal bars of counts, widest first, like the referring sites. */
export function Bars( { rows }: { rows: { label: string; hits: number }[] } ) {
	const widest = Math.max( 1, ...rows.map( ( row ) => row.hits ) );
	return (
		<ul className="fair-referrers">
			{ rows.map( ( row ) => (
				<li key={ row.label }>
					<span className="fair-truncate">{ row.label }</span>
					<span
						className="fair-referrers__bar"
						style={ { width: `${ share( row.hits, widest ) }%` } }
						aria-hidden="true"
					/>
					<span className="fair-referrers__count">
						{ formatNumber( row.hits ) }
					</span>
				</li>
			) ) }
		</ul>
	);
}

/**
 * The Statistics tab (#141), opened on one redirect or short link when `id` is given. Built from the
 * current URL, so it keeps the site's admin path; for a new browser tab.
 *
 * @param kind redirect or short: the part of the Statistics tab.
 * @param id   Only this link.
 */
export const statsUrl = ( kind?: Redirect[ 'kind' ], id?: number ): string => {
	const url = new URL( window.location.href );
	url.search = '';
	url.hash = '';
	url.searchParams.set( 'page', 'wpfair-redirect-wp-admin' );
	url.searchParams.set( 'tab', 'statistics' );
	if ( kind ) {
		url.searchParams.set(
			'kind',
			kind === 'short' ? 'links' : 'redirects'
		);
	}
	if ( id ) {
		url.searchParams.set( 'link', String( id ) );
	}
	return url.toString();
};

/**
 * Opens the Statistics tab on this page, without a reload: the filters go into the URL the tab reads
 * when it opens. Returns the click handler of a link to `statsUrl()`; a click with a modifier key keeps
 * the browser's own behaviour (new tab, new window).
 *
 * @param goTo The tab switch of the page (useGoToTab).
 * @param kind redirect or short.
 * @param id   Only this link.
 */
export const openStats =
	( goTo: ( id: string ) => void, kind: Redirect[ 'kind' ], id?: number ) =>
	( event: MouseEvent< HTMLAnchorElement > ) => {
		event.stopPropagation();
		if (
			event.button !== 0 ||
			event.metaKey ||
			event.ctrlKey ||
			event.shiftKey ||
			event.altKey
		) {
			return;
		}
		event.preventDefault();
		const url = new URL( window.location.href );
		url.searchParams.set(
			'kind',
			kind === 'short' ? 'links' : 'redirects'
		);
		if ( id ) {
			url.searchParams.set( 'link', String( id ) );
		} else {
			url.searchParams.delete( 'link' );
		}
		// A group chosen earlier would hide this link or narrow the view the link leads to.
		url.searchParams.delete( 'group' );
		window.history.replaceState( null, '', url );
		goTo( 'statistics' );
	};

/**
 * Total and a small chart of the last 30 days in a list row (#141), one link to the statistics of the row.
 * Without daily numbers (statistics off, nothing counted lately) only the total shows.
 */
export function Sparkline( {
	item,
	total,
}: {
	item: Redirect;
	/** The formatted total shown in front of the chart. */
	total: string;
} ) {
	const values = item.spark ?? [];
	const max = Math.max( 1, ...values );
	const points = values
		.map(
			( value, i ) =>
				`${ ( ( i / Math.max( 1, values.length - 1 ) ) * 60 ).toFixed(
					1
				) },${ ( 15 - ( value / max ) * 14 ).toFixed( 1 ) }`
		)
		.join( ' ' );
	const isShort = item.kind === 'short';
	const goTo = useGoToTab();
	return (
		<a
			className="fair-spark"
			href={ statsUrl( item.kind, item.id ) }
			aria-label={
				isShort
					? sprintf(
							/* translators: 1: number of clicks, 2: short link */
							__(
								'%1$s clicks of %2$s, open statistics',
								'wpfair-redirect'
							),
							total,
							item.source
						)
					: sprintf(
							/* translators: 1: number of hits, 2: redirect source */
							__(
								'%1$s hits of %2$s, open statistics',
								'wpfair-redirect'
							),
							total,
							item.source
						)
			}
			onClick={ openStats( goTo, item.kind, item.id ) }
		>
			{ values.length > 0 && (
				<svg
					className="fair-spark__chart"
					viewBox="0 0 60 16"
					width="60"
					height="16"
					aria-hidden="true"
					focusable="false"
				>
					<polyline points={ points } />
				</svg>
			) }
			<span className="fair-spark__total">{ total }</span>
		</a>
	);
}
