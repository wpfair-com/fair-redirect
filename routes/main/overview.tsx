/**
 * The Overview tab (#11): numbers, the most used redirects, a notice when the check found problems and
 * the banner of a running trace.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, Notice, Stack } from '@wordpress/ui';
import {
	ErrorNotice,
	Panel,
	SkeletonBlock,
	Stat,
	StatGrid,
	useGoToTab,
} from '../../src/patterns';
import { api } from './api';
import { useCached } from './cache';
import type { TraceState } from './api';
import { minutesLeft } from './trace';
import { DayChart, fillDays } from './stats';
import { formatNumber } from './labels';
import { StillActiveNotice } from './still-active';

export function Overview( {
	refresh,
	trace,
	onStopTrace,
}: {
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
						<Notice.ActionButton onClick={ () => goTo( 'tools' ) }>
							{ __( 'Open the check', 'fair-redirect' ) }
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
						<Button onClick={ () => goTo( 'tools' ) }>
							{ __( 'Import redirects', 'fair-redirect' ) }
						</Button>
					</Notice.Actions>
				</Notice.Root>
			) }
			<StatGrid>
				<Stat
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
				<Stat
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
							: undefined
					}
				/>
				<Stat
					label={ __( 'Hits in 30 days', 'fair-redirect' ) }
					value={
						data.settings.stats ? formatNumber( stats.hits ) : '–'
					}
					hint={
						data.settings.stats
							? sprintf(
									/* translators: 1: percent mobile, 2: percent bots */
									__(
										'%1$s %% mobile, %2$s %% bots',
										'fair-redirect'
									),
									String( share( stats.mobile ) ),
									String( share( stats.bots ) )
								)
							: __( 'Counting is off', 'fair-redirect' )
					}
				/>
				<Stat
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
			</StatGrid>
			{ data.settings.stats && stats.hits > 0 && (
				<Panel
					title={ __( 'Hits per day', 'fair-redirect' ) }
					description={ __(
						'Every redirect and short link together. Counted without IP addresses or cookies.',
						'fair-redirect'
					) }
				>
					<DayChart days={ fillDays( stats.days ) } noun="hits" />
				</Panel>
			) }
			{ stats.top.length > 0 && (
				<Panel title={ __( 'Most used in 30 days', 'fair-redirect' ) }>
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
											( row.hits / stats.top[ 0 ].hits ) *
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
		</Stack>
	);
}
