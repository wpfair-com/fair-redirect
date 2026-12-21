/**
 * The Overview tab (#11): one card per main function in the order of the tabs, each linked to its tab;
 * hits per day and the most used redirects and short links; a notice when the check found problems and the
 * banner of a running trace.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, Link, Notice, Stack } from '@wordpress/ui';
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
		return __( 'No scan yet', 'wpfair-redirect' );
	}
	return data.settings.check_links
		? __( 'Scanned every week', 'wpfair-redirect' )
		: __( 'The weekly scan is off', 'wpfair-redirect' );
};

/**
 * The first-visit tour (#139, #160; design.md: 3 to 5 steps, once per user): the four main functions and Statistics.
 * The four functions point at their card, so the step sits below the cards instead of over them, as it did from the
 * tabs (#183); each card links to its tab. Statistics has no card and points at its tab, after the cards are known.
 */
export const tourSteps = (): TourStep[] => [
	{
		target: '.fair-stat-link[href*="tab=redirects"]',
		title: __( 'Redirects', 'wpfair-redirect' ),
		description: __(
			'Send an old URL to a new one. When a post or page gets a new URL, wpfair Redirect adds the redirect itself.',
			'wpfair-redirect'
		),
	},
	{
		target: '.fair-stat-link[href*="tab=errors"]',
		title: __( '404 errors', 'wpfair-redirect' ),
		description: __(
			'Addresses visitors asked for but did not find, counted per URL. Send each one to the right page in its row.',
			'wpfair-redirect'
		),
	},
	{
		target: '.fair-stat-link[href*="tab=broken-links"]',
		title: __( 'Broken links', 'wpfair-redirect' ),
		description: __(
			'Links in your posts and pages that lead nowhere. Scan now or weekly. Each entry opens the post with the link.',
			'wpfair-redirect'
		),
	},
	{
		target: '.fair-stat-link[href*="tab=links"]',
		title: __( 'Short links', 'wpfair-redirect' ),
		description: __(
			'Short links like example.com/go/offer that are easy to share. wpfair Redirect counts every click on them.',
			'wpfair-redirect'
		),
	},
	{
		target: '.fair-plugin__tab--statistics',
		title: __( 'Statistics', 'wpfair-redirect' ),
		description: __(
			'Hits and clicks per day for redirects and short links, with devices, referring sites and, if set, countries.',
			'wpfair-redirect'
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
								'wpfair-redirect'
							),
							minutesLeft( trace )
						) }
					</Notice.Title>
					<Notice.Description>
						{ __(
							'Every redirect of the site is recorded with the code that sent it. The trace ends by itself.',
							'wpfair-redirect'
						) }
					</Notice.Description>
					<Notice.Actions>
						<Notice.ActionButton onClick={ onStopTrace }>
							{ __( 'Stop trace', 'wpfair-redirect' ) }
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
								'wpfair-redirect'
							),
							problems
						) }
					</Notice.Description>
					<Notice.Actions>
						<Notice.ActionButton
							onClick={ () => goTo( 'tools', 'health-check' ) }
						>
							{ __( 'Open health check', 'wpfair-redirect' ) }
						</Notice.ActionButton>
					</Notice.Actions>
				</Notice.Root>
			) }
			{ ! data.redirects && ! data.short && (
				<Notice.Root intent="info">
					<Notice.Title>
						{ __( 'No redirects yet.', 'wpfair-redirect' ) }
					</Notice.Title>
					<Notice.Description>
						{ __(
							'Create the first redirect.',
							'wpfair-redirect'
						) }
					</Notice.Description>
					<Notice.Actions>
						{ /* One action (design.md, empty state); import stays in Tools (#206). */ }
						<Button
							onClick={ () => goTo( 'redirects', 'quick-add' ) }
						>
							{ __( 'Create redirect', 'wpfair-redirect' ) }
						</Button>
					</Notice.Actions>
				</Notice.Root>
			) }
			<StatGrid>
				<Stat
					tab="redirects"
					label={ __( 'Redirects', 'wpfair-redirect' ) }
					value={ formatNumber( data.redirects ) }
					// A hint line only where it says something (#206): none for 0 redirects, 0 fixed or 0 short links.
					hint={
						data.disabled
							? sprintf(
									/* translators: %s: number of redirects that are off */
									__( '%s turned off', 'wpfair-redirect' ),
									formatNumber( data.disabled )
								)
							: data.redirects > 0 &&
								__( 'All active', 'wpfair-redirect' )
					}
				/>
				<Stat
					tab="errors"
					label={ __( 'Open 404 errors', 'wpfair-redirect' ) }
					value={
						data.settings.log_404
							? formatNumber( data.errors.open )
							: '–'
					}
					hint={
						data.settings.log_404
							? data.errors.fixed > 0 &&
								sprintf(
									/* translators: %s: number of fixed 404 errors */
									__( '%s fixed', 'wpfair-redirect' ),
									formatNumber( data.errors.fixed )
								)
							: __( 'The log is off', 'wpfair-redirect' )
					}
				/>
				<Stat
					tab="broken-links"
					label={ __( 'Broken links', 'wpfair-redirect' ) }
					value={
						data.links.scanned
							? formatNumber( data.links.open )
							: '–'
					}
					hint={ linksHint( data ) }
				/>
				<Stat
					tab="links"
					label={ __( 'Short links', 'wpfair-redirect' ) }
					value={ formatNumber( data.short ) }
					hint={
						data.settings.stats
							? data.short > 0 &&
								sprintf(
									/* translators: %s: number of clicks */
									_n(
										'%s click in 30 days',
										'%s clicks in 30 days',
										stats.short,
										'wpfair-redirect'
									),
									formatNumber( stats.short )
								)
							: __( 'Counting is off', 'wpfair-redirect' )
					}
				/>
			</StatGrid>
			<div className="fair-overview-pair">
				{ data.settings.stats && stats.hits > 0 && (
					<Panel
						title={ __(
							'Hits and clicks per day',
							'wpfair-redirect'
						) }
						actions={
							<Link
								href={ statsUrl( 'short' ) }
								onClick={ openStats( goTo, 'short' ) }
							>
								{ __( 'Open statistics', 'wpfair-redirect' ) }
							</Link>
						}
						description={ sprintf(
							/* translators: 1: number of hits and clicks, 2: percent mobile, 3: percent bots */
							_n(
								'%1$s hit or click in 30 days, %2$s%% mobile, %3$s%% bots, counted without IP addresses or cookies.',
								'%1$s hits and clicks in 30 days, %2$s%% mobile, %3$s%% bots, counted without IP addresses or cookies.',
								stats.hits,
								'wpfair-redirect'
							),
							formatNumber( stats.hits ),
							String( share( stats.mobile ) ),
							String( share( stats.bots ) )
						) }
					>
						<DayChart days={ fillDays( stats.days ) } noun="both" />
					</Panel>
				) }
				{ stats.top.length > 0 && (
					<Panel
						title={ __(
							'Most used in 30 days',
							'wpfair-redirect'
						) }
						description={ __(
							'The redirects and short links with the most hits and clicks.',
							'wpfair-redirect'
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
