/**
 * The Overview tab (#11, #14): numbers, the most used redirects, the health check and the URL tester.
 */
import { useDispatch } from '@wordpress/data';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';
import {
	Badge,
	Button,
	InputControl,
	Notice,
	Stack,
	Text,
} from '@wordpress/ui';
import {
	ErrorNotice,
	Panel,
	SkeletonBlock,
	Stat,
	StatGrid,
	useGoToTab,
} from '../../src/patterns';
import { api, message } from './api';
import { useCached } from './cache';
import type { Problem, Trace } from './api';
import { formatNumber } from './labels';

const RESULTS: Record< Trace[ 'result' ], string > = {
	none: __( 'No redirect applies to this URL.', 'fair-redirect' ),
	ok: __( 'The visitor arrives at the final URL.', 'fair-redirect' ),
	gone: __( 'The URL answers that the page is gone.', 'fair-redirect' ),
	loop: __(
		'The redirects lead back to a URL they already passed. Browsers stop with an error.',
		'fair-redirect'
	),
	external: __( 'The visitor leaves this site.', 'fair-redirect' ),
	too_long: __(
		'More than 10 redirects in a row. Browsers give up before the end.',
		'fair-redirect'
	),
};

function Tester() {
	const [ url, setUrl ] = useState( '' );
	const [ trace, setTrace ] = useState< Trace | null >( null );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const run = async () => {
		setBusy( true );
		setError( '' );
		try {
			setTrace( await api.test( url ) );
		} catch ( e ) {
			setError( message( e ) );
		} finally {
			setBusy( false );
		}
	};
	const bad = trace && [ 'loop', 'too_long' ].includes( trace.result );
	return (
		<Panel
			title={ __( 'Test a URL', 'fair-redirect' ) }
			description={ __(
				'Shows which redirect applies and where a visitor ends up. Runs on this site, no external service.',
				'fair-redirect'
			) }
		>
			<Stack direction="column" gap="md">
				<form
					onSubmit={ ( event ) => {
						event.preventDefault();
						run();
					} }
				>
					<Stack direction="row" gap="sm" align="end">
						<InputControl
							label={ __( 'URL or path', 'fair-redirect' ) }
							placeholder="/old-page"
							value={ url }
							onValueChange={ setUrl }
						/>
						<Button
							type="submit"
							variant="outline"
							loading={ busy }
							disabled={ busy || ! url.trim() }
						>
							{ __( 'Test URL', 'fair-redirect' ) }
						</Button>
					</Stack>
				</form>
				{ error && <Text className="fair-muted">{ error }</Text> }
				{ trace && (
					<Stack direction="column" gap="sm">
						{ trace.steps.length > 0 && (
							<ol className="fair-trace">
								{ trace.steps.map( ( step, index ) => (
									<li key={ index }>
										<span className="fair-code">
											{ step.url }
										</span>
										<Badge intent="informational">
											{ String( step.code ) }
										</Badge>
										<span aria-hidden="true">→</span>
										<span className="fair-code">
											{ step.target || '–' }
										</span>
									</li>
								) ) }
							</ol>
						) }
						<Notice.Root intent={ bad ? 'error' : 'info' }>
							<Notice.Description>
								{ RESULTS[ trace.result ] }
								{ trace.steps.length > 0 &&
									! trace.exists &&
									trace.result === 'ok' &&
									' ' +
										__(
											'The final URL does not show a page of this site; check it.',
											'fair-redirect'
										) }
							</Notice.Description>
						</Notice.Root>
					</Stack>
				) }
			</Stack>
		</Panel>
	);
}

function Health( { onChanged }: { onChanged: () => void } ) {
	const { createSuccessNotice, createErrorNotice } =
		useDispatch( noticesStore );
	const health = useCached( 'health', () => api.health() );
	const problems = health.data?.problems ?? null;
	const error = health.data ? '' : health.error;
	const [ checking, setChecking ] = useState( false );
	// "Check again" runs the check on the server; opening the tab shows the stored result.
	const load = async () => {
		setChecking( true );
		try {
			health.setData( await api.health( true ) );
		} catch ( e ) {
			createErrorNotice( message( e ), { type: 'snackbar' } );
		} finally {
			setChecking( false );
		}
	};
	const shorten = async ( problem: Problem ) => {
		try {
			await api.shorten( problem.id );
			createSuccessNotice(
				__(
					'The redirect now points to the final URL.',
					'fair-redirect'
				),
				{ type: 'snackbar' }
			);
			onChanged();
			load();
		} catch ( e ) {
			createErrorNotice( message( e ), { type: 'snackbar' } );
		}
	};
	let body;
	if ( error ) {
		body = <ErrorNotice message={ error } onRetry={ health.reload } />;
	} else if ( ! problems ) {
		body = <SkeletonBlock rows={ 3 } />;
	} else if ( ! problems.length ) {
		body = (
			<Notice.Root intent="success">
				<Notice.Description>
					{ __(
						'No loops, chains or broken targets found.',
						'fair-redirect'
					) }
				</Notice.Description>
			</Notice.Root>
		);
	} else {
		body = (
			<ul className="fair-problems">
				{ problems.map( ( problem ) => (
					<li key={ `${ problem.type }-${ problem.id }` }>
						<Stack direction="column" gap="xs">
							<span className="fair-code">
								{ problem.source }
							</span>
							<Text variant="body-sm" className="fair-muted">
								{ problem.message }
							</Text>
						</Stack>
						{ problem.fixable && (
							<Button
								variant="outline"
								onClick={ () => shorten( problem ) }
							>
								{ __( 'Point to final URL', 'fair-redirect' ) }
							</Button>
						) }
					</li>
				) ) }
			</ul>
		);
	}
	return (
		<Panel
			title={ __( 'Check', 'fair-redirect' ) }
			description={
				problems?.length
					? sprintf(
							/* translators: %d: number of problems */
							_n(
								'%d redirect needs attention.',
								'%d redirects need attention.',
								problems.length,
								'fair-redirect'
							),
							problems.length
						)
					: __(
							'Loops, chains, missing targets, ended schedules and redirects that hide a page.',
							'fair-redirect'
						)
			}
			actions={
				<Button
					variant="minimal"
					onClick={ load }
					loading={ checking }
					disabled={ checking }
				>
					{ __( 'Check again', 'fair-redirect' ) }
				</Button>
			}
		>
			{ body }
		</Panel>
	);
}

export function Overview( {
	refresh,
	onChanged,
}: {
	refresh: number;
	onChanged: () => void;
} ) {
	const goTo = useGoToTab();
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
						<Button onClick={ () => goTo( 'import' ) }>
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
			<Health onChanged={ onChanged } />
			<Tester />
		</Stack>
	);
}
