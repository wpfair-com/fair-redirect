/**
 * The Overview tab (#11): one card per main function in the order of the tabs, each linked to its tab;
 * hits per day and the most used redirects and short links; a notice when the check found problems and the
 * banner of a running trace.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, Link, Notice, Stack } from '@wordpress/ui';
import type { MouseEvent, ReactNode } from 'react';
import {
	ErrorNotice,
	formatNumber,
	Panel,
	SkeletonBlock,
	Stat,
	StatGrid,
	Tour,
	useCached,
	useGoToTab,
} from '../../src/patterns';
import type { TourStep } from '../../src/patterns';
import { api } from './api';
import type { Overview as OverviewData, TraceState } from './api';
import { minutesLeft } from './trace';
import { DayChart, fillDays, openStats, statsUrl } from './stats';
import { StillActiveNotice } from './still-active';

/** What the Broken links card says below its number. */
const linksHint = ( data: OverviewData ) => {
	if ( ! data.links.scanned ) {
		return __( 'No scan yet', 'fair-redirect' );
	}
	return data.settings.check_links
		? __( 'Scanned every week', 'fair-redirect' )
		: __( 'The weekly scan is off', 'fair-redirect' );
};

/**
 * A stat card that opens its tab (design.md: Overview cards linked to their tab). The whole card is the
 * link, so its name is everything the card says; a click with a modifier key opens a new browser tab.
 */
function TabStat( {
	tab,
	...stat
}: {
	tab: string;
	label: string;
	value: string;
	hint?: ReactNode;
} ) {
	const goTo = useGoToTab();
	const url = new URL( window.location.href );
	url.searchParams.set( 'tab', tab );
	return (
		<Link
			variant="unstyled"
			className="fair-stat-link"
			href={ url.toString() }
			onClick={ ( event: MouseEvent ) => {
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
				goTo( tab );
			} }
		>
			<Stat { ...stat } />
		</Link>
	);
}

/** The first-visit tour (#139, design.md: 3 to 5 steps, once per user): the Overview, then the main tabs. */
export const tourSteps = (): TourStep[] => [
	{
		target: '.fair-stats',
		title: __( 'Overview', 'fair-redirect' ),
		description: __(
			'What Fair Redirect watches on this site: redirects, 404 errors, broken links and short links. Each number opens its tab.',
			'fair-redirect'
		),
	},
	{
		target: '.fair-plugin__tab--redirects',
		title: __( 'Redirects', 'fair-redirect' ),
		description: __(
			'Send an old URL to a new one. When the URL of a post or page changes, Fair Redirect adds the redirect itself.',
			'fair-redirect'
		),
	},
	{
		target: '.fair-plugin__tab--errors',
		title: __( '404 errors', 'fair-redirect' ),
		description: __(
			'URLs visitors did not find. Turn one into a redirect with one click.',
			'fair-redirect'
		),
	},
	{
		target: '.fair-plugin__tab--links',
		title: __( 'Short links', 'fair-redirect' ),
		description: __(
			'Short links that count every click. The statistics show which pages the clicks come from.',
			'fair-redirect'
		),
	},
	{
		target: '.fair-plugin__tab--tools',
		title: __( 'Tools', 'fair-redirect' ),
		description: __(
			'Import redirects from another plugin, export them for the web server, or find out why a URL redirects.',
			'fair-redirect'
		),
	},
];

export function Overview( {
	refresh,
	trace,
	onStopTrace,
	tour = false,
}: {
	/** Shows the tour once per user (#139), not on a visit that came for the import. */
	tour?: boolean;
	refresh: number;
	onChanged: () => void;
	trace?: TraceState;
	onStopTrace: () => void;
} ) {
	const goTo = useGoToTab();
	const health = useCached( 'health', () => api.health() );
	const problems = health.data?.problems.length ?? 0;
	const overview = useCached( 'overview', () => api.overview(), [ refresh ] );
	const data = overview.data;

	if ( overview.error && ! data ) {
		return (
			<ErrorNotice
				message={ overview.error }
				onRetry={ overview.reload }
			/>
		);
	}
	if ( ! data ) {
		return <SkeletonBlock rows={ 4 } variant="tiles" />;
	}
	const { stats } = data;
	const share = ( n: number ) =>
		stats.hits ? Math.round( ( n / stats.hits ) * 100 ) : 0;

	return (
		<Stack direction="column" gap="xl">
			{ ( data.still_active ?? [] ).map( ( source ) => (
				<StillActiveNotice
					key={ source.id }
					source={ source }
					onDismiss={ () =>
						api
							.dismissStillActive( source.id )
							.then( overview.reload, () => {} )
					}
				/>
			) ) }
			{ trace?.active && (
				<Notice.Root intent="warning">
					<Notice.Title>
						{ sprintf(
							/* translators: %d: minutes left */
							_n(
								'Redirects are being traced, %d minute left.',
								'Redirects are being traced, %d minutes left.',
								minutesLeft( trace ),
								'fair-redirect'
							),
							minutesLeft( trace )
						) }
					</Notice.Title>
					<Notice.Description>
						{ __(
							'Every redirect of the site is recorded with the code that sent it. The trace ends by itself.',
							'fair-redirect'
						) }
					</Notice.Description>
					<Notice.Actions>
						<Notice.ActionButton onClick={ onStopTrace }>
							{ __( 'Stop trace', 'fair-redirect' ) }
						</Notice.ActionButton>
					</Notice.Actions>
				</Notice.Root>
			) }
			{ problems > 0 && (
				<Notice.Root intent="warning">
					<Notice.Description>
						{ sprintf(
							/* translators: %d: number of redirects */
							_n(
								'%d redirect needs attention: a loop, a chain, a missing target, an ended schedule or a hidden page.',
								'%d redirects need attention: loops, chains, missing targets, ended schedules or hidden pages.',
								problems,
								'fair-redirect'
							),
							problems
						) }
					</Notice.Description>
					<Notice.Actions>
						<Notice.ActionButton
							onClick={ () => goTo( 'tools', 'health-check' ) }
						>
							{ __( 'Open health check', 'fair-redirect' ) }
						</Notice.ActionButton>
					</Notice.Actions>
				</Notice.Root>
			) }
			{ ! data.redirects && ! data.short && (
				<Notice.Root intent="info">
					<Notice.Title>
						{ __( 'No redirects yet.', 'fair-redirect' ) }
					</Notice.Title>
					<Notice.Description>
						{ __(
							'Create the first redirect, or import the redirects of the plugin you used before.',
							'fair-redirect'
						) }
					</Notice.Description>
					<Notice.Actions>
						<Button
							onClick={ () =>
								goTo( 'tools', 'import-from-plugins' )
							}
						>
							{ __( 'Import redirects', 'fair-redirect' ) }
						</Button>
					</Notice.Actions>
				</Notice.Root>
			) }
			<StatGrid>
				<TabStat
					tab="redirects"
					label={ __( 'Redirects', 'fair-redirect' ) }
					value={ formatNumber( data.redirects ) }
					hint={
						data.disabled
							? sprintf(
									/* translators: %s: number of redirects that are off */
									__( '%s turned off', 'fair-redirect' ),
									formatNumber( data.disabled )
								)
							: __( 'All active', 'fair-redirect' )
					}
				/>
				<TabStat
					tab="errors"
					label={ __( 'Open 404 errors', 'fair-redirect' ) }
					value={
						data.settings.log_404
							? formatNumber( data.errors.open )
							: '–'
					}
					hint={
						data.settings.log_404
							? sprintf(
									/* translators: %s: number of fixed 404 errors */
									__( '%s fixed', 'fair-redirect' ),
									formatNumber( data.errors.fixed )
								)
							: __( 'The log is off', 'fair-redirect' )
					}
				/>
				<TabStat
					tab="broken-links"
					label={ __( 'Broken links', 'fair-redirect' ) }
					value={
						data.links.scanned
							? formatNumber( data.links.open )
							: '–'
					}
					hint={ linksHint( data ) }
				/>
				<TabStat
					tab="links"
					label={ __( 'Short links', 'fair-redirect' ) }
					value={ formatNumber( data.short ) }
					hint={
						data.settings.stats
							? sprintf(
									/* translators: %s: number of clicks */
									_n(
										'%s click in 30 days',
										'%s clicks in 30 days',
										stats.short,
										'fair-redirect'
									),
									formatNumber( stats.short )
								)
							: __( 'Counting is off', 'fair-redirect' )
					}
				/>
			</StatGrid>
			<div className="fair-overview-pair">
				{ data.settings.stats && stats.hits > 0 && (
					<Panel
						title={ __( 'Hits per day', 'fair-redirect' ) }
						actions={
							<Link
								href={ statsUrl( 'short' ) }
								onClick={ openStats( goTo, 'short' ) }
							>
								{ __( 'Open statistics', 'fair-redirect' ) }
							</Link>
						}
						description={ sprintf(
							/* translators: 1: number of hits, 2: percent mobile, 3: percent bots */
							_n(
								'%1$s hit in 30 days, %2$s %% mobile, %3$s %% bots. Redirects and short links together, counted without IP addresses or cookies.',
								'%1$s hits in 30 days, %2$s %% mobile, %3$s %% bots. Redirects and short links together, counted without IP addresses or cookies.',
								stats.hits,
								'fair-redirect'
							),
							formatNumber( stats.hits ),
							String( share( stats.mobile ) ),
							String( share( stats.bots ) )
						) }
					>
						<DayChart days={ fillDays( stats.days ) } noun="hits" />
					</Panel>
				) }
				{ stats.top.length > 0 && (
					<Panel
						title={ __( 'Most used in 30 days', 'fair-redirect' ) }
						description={ __(
							'The redirects and short links with the most hits.',
							'fair-redirect'
						) }
					>
						<ul className="fair-referrers">
							{ stats.top.map( ( row ) => (
								<li key={ row.id }>
									<span className="fair-code">
										{ row.source }
									</span>
									<span
										className="fair-referrers__bar"
										style={ {
											width: `${ Math.round(
												( row.hits /
													stats.top[ 0 ].hits ) *
													100
											) }%`,
										} }
										aria-hidden="true"
									/>
									<span className="fair-referrers__count">
										{ formatNumber( row.hits ) }
									</span>
								</li>
							) ) }
						</ul>
					</Panel>
				) }
			</div>
			{ /* After the cards it points at; only once they are there, so the first step does not jump. */ }
			{ tour && <Tour id="main" steps={ tourSteps() } /> }
		</Stack>
	);
}
