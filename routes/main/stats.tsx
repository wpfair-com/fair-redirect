/**
 * Statistics of one redirect or short link: clicks per day for 30 days, mobile and bot share, referring
 * domains. Counted without IP addresses or cookies (src/class-stats.php). The line chart answers one
 * question (how often was it used, and when), so it is not decorative (design.md); the numbers are also
 * in a table for screen readers.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Stack, Text } from '@wordpress/ui';
import type React from 'react';
import {
	errorMessage,
	FactList,
	formatDate,
	formatNumber,
	SkeletonBlock,
} from '../../src/patterns';
import { api } from './api';
import type { DayStat, Redirect, RedirectStats } from './api';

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

/** Share in percent, rounded. */
const share = ( part: number, total: number ) =>
	total ? Math.round( ( part / total ) * 100 ) : 0;

/** SVG path through the points; x and y in the 0–100 box of the chart. */
const linePath = ( points: [ number, number ][] ) =>
	points
		.map(
			( [ x, y ], i ) =>
				`${ i ? 'L' : 'M' }${ x.toFixed( 2 ) },${ y.toFixed( 2 ) }`
		)
		.join( ' ' );

/** Words of the chart: clicks of a short link, or hits of every redirect. */
const NOUNS = {
	clicks: {
		none: () => __( 'No clicks in the last 30 days.', 'fair-redirect' ),
		day: ( n: number ) =>
			/* translators: %s: number of clicks */
			_n( '%s click', '%s clicks', n, 'fair-redirect' ),
		total: ( n: number ) =>
			/* translators: %s: number of clicks */
			_n(
				'%s click in the last 30 days',
				'%s clicks in the last 30 days',
				n,
				'fair-redirect'
			),
	},
	hits: {
		none: () => __( 'No hits in the last 30 days.', 'fair-redirect' ),
		day: ( n: number ) =>
			/* translators: %s: number of hits */
			_n( '%s hit', '%s hits', n, 'fair-redirect' ),
		total: ( n: number ) =>
			/* translators: %s: number of hits */
			_n(
				'%s hit in the last 30 days',
				'%s hits in the last 30 days',
				n,
				'fair-redirect'
			),
	},
};

export function DayChart( {
	days,
	noun = 'clicks',
}: {
	days: DayStat[];
	noun?: keyof typeof NOUNS;
} ) {
	const max = Math.max( 1, ...days.map( ( d ) => d.hits ) );
	const total = days.reduce( ( sum, d ) => sum + d.hits, 0 );
	// An empty chart showed a flat line, the axis "1" and a tip "0 clicks" on every day (#117).
	if ( ! total ) {
		return (
			<Text variant="body-sm" className="fair-muted">
				{ NOUNS[ noun ].none() }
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
											__( '%s by bots', 'fair-redirect' ),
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
					{ sprintf(
						NOUNS[ noun ].total( total ),
						formatNumber( total )
					) }
				</span>
				<span className="fair-chart__key fair-chart__key--bots">
					{ __( 'of these by bots', 'fair-redirect' ) }
				</span>
			</figcaption>
			<table className="screen-reader-text">
				<caption>{ __( 'Clicks per day', 'fair-redirect' ) }</caption>
				<thead>
					<tr>
						<th>{ __( 'Day', 'fair-redirect' ) }</th>
						<th>{ __( 'Clicks', 'fair-redirect' ) }</th>
						<th>{ __( 'Bots', 'fair-redirect' ) }</th>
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
const DEVICES: Record< string, string > = {
	desktop: __( 'Desktop', 'fair-redirect' ),
	mobile: __( 'Mobile', 'fair-redirect' ),
	tablet: __( 'Tablet', 'fair-redirect' ),
	bot: __( 'Bots', 'fair-redirect' ),
};
const BROWSERS: Record< string, string > = {
	chrome: 'Chrome',
	safari: 'Safari',
	firefox: 'Firefox',
	edge: 'Edge',
	opera: 'Opera',
	samsung: 'Samsung Internet',
	bot: __( 'Bots', 'fair-redirect' ),
	other: __( 'Other', 'fair-redirect' ),
};

/** A country code in the language of the admin page, "Unknown" without one. */
const countryName = ( code: string ) => {
	if ( code === 'unknown' ) {
		return __( 'Unknown', 'fair-redirect' );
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
function Bars( { rows }: { rows: { label: string; hits: number }[] } ) {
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

export function StatsPanel( { redirect }: { redirect: Redirect } ) {
	const [ stats, setStats ] = useState< RedirectStats | null >( null );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		setStats( null );
		setError( '' );
		api.stats( redirect.id, DAYS ).then( setStats, ( e ) =>
			setError( errorMessage( e ) )
		);
	}, [ redirect.id ] );

	if ( error ) {
		return <Text className="fair-muted">{ error }</Text>;
	}
	if ( ! stats ) {
		return <SkeletonBlock rows={ 4 } />;
	}
	const days = fillDays( stats.days );
	const isShort = redirect.kind === 'short';
	const hits = days.reduce( ( sum, d ) => sum + d.hits, 0 );
	const mobile = days.reduce( ( sum, d ) => sum + d.mobile, 0 );
	const bots = days.reduce( ( sum, d ) => sum + d.bots, 0 );
	// Hits without a referring site: typed in, bookmarked, from an app or a mail program, or from a site
	// that sends no referrer. The host list is cut at the top 10, so the rest comes from the full sum.
	const direct = Math.max( 0, redirect.hits - stats.referred );
	const sources = [
		...stats.referrers,
		...( direct ? [ { host: '', hits: direct, last_seen: '' } ] : [] ),
	].sort( ( a, b ) => b.hits - a.hits );
	const widest = Math.max( 1, ...sources.map( ( s ) => s.hits ) );
	const hostLabel = ( host: string ) => {
		if ( host === 'other' ) {
			return __( 'Other sites', 'fair-redirect' );
		}
		return host || __( 'Direct or unknown', 'fair-redirect' );
	};

	return (
		<Stack direction="column" gap="md" className="fair-stats-panel">
			<Text variant="heading-sm">
				{ __( 'Statistics', 'fair-redirect' ) }
			</Text>
			<FactList
				columns={ 2 }
				items={ [
					[
						isShort
							? __( 'Clicks in total', 'fair-redirect' )
							: __( 'Hits in total', 'fair-redirect' ),
						formatNumber( redirect.hits ),
					],
					[
						isShort
							? __( 'Last click', 'fair-redirect' )
							: __( 'Last hit', 'fair-redirect' ),
						formatDate( redirect.last_hit ),
					],
					[
						__( 'Mobile', 'fair-redirect' ),
						`${ share( mobile, hits ) } %`,
					],
					[
						__( 'Bots', 'fair-redirect' ),
						`${ share( bots, hits ) } %`,
					],
				] }
			/>
			<DayChart days={ days } noun={ isShort ? 'clicks' : 'hits' } />
			{ ( stats.targets ?? [] ).length > 0 && (
				<>
					<Text variant="heading-sm">
						{ __( 'Clicks per target', 'fair-redirect' ) }
					</Text>
					<ul className="fair-referrers">
						{ stats.targets.map( ( target, index ) => (
							<li key={ index }>
								<span className="fair-truncate">
									{ target.url }
								</span>
								<span
									className="fair-referrers__bar"
									style={ {
										width: `${ share(
											target.hits,
											Math.max(
												1,
												...stats.targets.map(
													( t ) => t.hits
												)
											)
										) }%`,
									} }
									aria-hidden="true"
								/>
								<span className="fair-referrers__count">
									{ formatNumber( target.hits ) }
								</span>
							</li>
						) ) }
					</ul>
				</>
			) }
			{ !! stats.breakdown?.device.length && (
				<>
					<Text variant="heading-sm">
						{ __( 'Devices', 'fair-redirect' ) }
					</Text>
					<Bars
						rows={ stats.breakdown.device.map( ( row ) => ( {
							label: DEVICES[ row.value ] ?? row.value,
							hits: row.hits,
						} ) ) }
					/>
					<Text variant="heading-sm">
						{ __( 'Browsers', 'fair-redirect' ) }
					</Text>
					<Bars
						rows={ stats.breakdown.browser.map( ( row ) => ( {
							label: BROWSERS[ row.value ] ?? row.value,
							hits: row.hits,
						} ) ) }
					/>
					<Text variant="heading-sm">
						{ __( 'Countries', 'fair-redirect' ) }
					</Text>
					{ stats.breakdown.country.some(
						( row ) => row.value !== 'unknown'
					) ? (
						<Bars
							rows={ stats.breakdown.country.map( ( row ) => ( {
								label: countryName( row.value ),
								hits: row.hits,
							} ) ) }
						/>
					) : (
						<Text variant="body-sm" className="fair-muted">
							{ __(
								'Countries show once a country source is chosen under Settings, Conditions.',
								'fair-redirect'
							) }
						</Text>
					) }
				</>
			) }
			<Text variant="heading-sm">
				{ __( 'Where visitors came from', 'fair-redirect' ) }
			</Text>
			{ sources.length ? (
				<ul className="fair-referrers">
					{ sources.map( ( ref ) => (
						<li key={ ref.host }>
							<span>{ hostLabel( ref.host ) }</span>
							<span
								className="fair-referrers__bar"
								style={ {
									width: `${ share( ref.hits, widest ) }%`,
								} }
								aria-hidden="true"
							/>
							<span className="fair-referrers__count">
								{ formatNumber( ref.hits ) }
							</span>
						</li>
					) ) }
				</ul>
			) : (
				<Text variant="body-sm" className="fair-muted">
					{ __(
						'No other site has linked here yet, or visitors came directly.',
						'fair-redirect'
					) }
				</Text>
			) }
			<Text variant="body-sm" className="fair-muted">
				{ __(
					'Counted without IP addresses or cookies. Only the domain of the referring page is kept.',
					'fair-redirect'
				) }
			</Text>
		</Stack>
	);
}
