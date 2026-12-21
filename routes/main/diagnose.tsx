/**
 * Finding problems (#14): Test URL and the Health check of all redirects. Shown on the Tools tab.
 */
import { useDispatch } from '@wordpress/data';
import { Fragment, useState } from '@wordpress/element';
import { __, _n, _x, sprintf } from '@wordpress/i18n';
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
	errorMessage,
	ErrorNotice,
	formatNumber,
	formatShortDate,
	SettingsGroup,
	SkeletonBlock,
	useCached,
} from '../../src/patterns';
import { api } from './api';
import { codeLabel } from './labels';
import type { Problem, Trace } from './api';

const RESULTS: Record< Trace[ 'result' ], string > = {
	none: __(
		'wpfair Redirect has no redirect for this URL. WordPress, the theme or another plugin can still redirect it; the redirect trace shows those.',
		'wpfair-redirect'
	),
	protected: __(
		'WordPress uses this URL itself, so wpfair Redirect never redirects it.',
		'wpfair-redirect'
	),
	ok: __( 'The visitor arrives at the final URL.', 'wpfair-redirect' ),
	gone: __( 'The URL answers that the page is gone.', 'wpfair-redirect' ),
	loop: __(
		'The redirects lead back to a URL they already passed. Browsers stop with an error.',
		'wpfair-redirect'
	),
	external: __( 'The visitor leaves this site.', 'wpfair-redirect' ),
	too_long: __(
		'More than 10 redirects in a row. Browsers give up before the end.',
		'wpfair-redirect'
	),
};

type Skipped = NonNullable< Trace[ 'skipped' ] >[ number ];

/**
 * Why a redirect whose source fits did not answer (#223), in two sentences: which one exists, then why.
 *
 * @param item Redirect from the trace.
 */
export const skippedText = ( item: Skipped ): string => {
	const short = item.kind === 'short';
	const lead = short
		? sprintf(
				/* translators: %s: short link path, such as /go/sale */
				__(
					'The short link %s exists but did not answer.',
					'wpfair-redirect'
				),
				item.source
			)
		: sprintf(
				/* translators: %s: source of the redirect, such as /old-page */
				__(
					'A redirect from %s exists but did not answer.',
					'wpfair-redirect'
				),
				item.source
			);
	// A short link gets its own context, so languages with grammatical gender can refer to it correctly.
	const reasons: Record< Skipped[ 'reason' ], () => string > = {
		off: () =>
			short
				? _x( 'It is turned off.', 'short link', 'wpfair-redirect' )
				: __( 'It is turned off.', 'wpfair-redirect' ),
		starts: () =>
			short
				? sprintf(
						/* translators: %s: date */
						_x(
							'It starts on %s.',
							'short link',
							'wpfair-redirect'
						),
						formatShortDate( item.date, true )
					)
				: sprintf(
						/* translators: %s: date */
						__( 'It starts on %s.', 'wpfair-redirect' ),
						formatShortDate( item.date, true )
					),
		condition: () =>
			short
				? _x(
						'Its conditions do not apply to this test, which acts as a visitor who is not logged in, on a computer, at the current time.',
						'short link',
						'wpfair-redirect'
					)
				: __(
						'Its conditions do not apply to this test, which acts as a visitor who is not logged in, on a computer, at the current time.',
						'wpfair-redirect'
					),
		page_exists: () =>
			short
				? _x(
						'It applies only when the page does not exist, and this page exists.',
						'short link',
						'wpfair-redirect'
					)
				: __(
						'It applies only when the page does not exist, and this page exists.',
						'wpfair-redirect'
					),
		ended: () =>
			short
				? sprintf(
						/* translators: %s: date */
						_x(
							'It ended on %s.',
							'short link',
							'wpfair-redirect'
						),
						formatShortDate( item.date, true )
					)
				: sprintf(
						/* translators: %s: date */
						__( 'It ended on %s.', 'wpfair-redirect' ),
						formatShortDate( item.date, true )
					),
		limit: () =>
			short
				? sprintf(
						/* translators: %s: number of clicks */
						_n(
							'It ended after %s click.',
							'It ended after %s clicks.',
							item.max_hits,
							'wpfair-redirect'
						),
						formatNumber( item.max_hits )
					)
				: sprintf(
						/* translators: %s: number of hits */
						_n(
							'It ended after %s hit.',
							'It ended after %s hits.',
							item.max_hits,
							'wpfair-redirect'
						),
						formatNumber( item.max_hits )
					),
		target: () =>
			short
				? _x(
						'The post or page it leads to does not exist any more.',
						'short link',
						'wpfair-redirect'
					)
				: __(
						'The post or page it leads to does not exist any more.',
						'wpfair-redirect'
					),
	};
	return `${ lead } ${ reasons[ item.reason ]?.() ?? '' }`.trim();
};

export function Tester() {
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
			setError( errorMessage( e ) );
		} finally {
			setBusy( false );
		}
	};
	const bad = trace && [ 'loop', 'too_long' ].includes( trace.result );
	// A redirect that exists but did not answer is named, not "no redirect" (#223).
	const skipped = ( trace?.result === 'none' && trace.skipped ) || [];
	return (
		<SettingsGroup
			id="test-url"
			title={ __( 'Test URL', 'wpfair-redirect' ) }
			description={ __(
				'Shows which redirects of wpfair Redirect apply and where they lead. Runs on this site, no external service.',
				'wpfair-redirect'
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
							label={ __( 'URL or path', 'wpfair-redirect' ) }
							placeholder={
								/* translators: example path in an empty field; translate the words, keep the slash and the hyphens */
								__( '/old-page', 'wpfair-redirect' )
							}
							value={ url }
							onValueChange={ setUrl }
						/>
						<Button
							type="submit"
							variant="outline"
							loading={ busy }
							disabled={ busy || ! url.trim() }
						>
							{ __( 'Test URL', 'wpfair-redirect' ) }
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
											{ codeLabel( step.code ) }
										</Badge>
										<span aria-hidden="true">→</span>
										<span className="fair-code">
											{ step.target || '–' }
										</span>
									</li>
								) ) }
							</ol>
						) }
						<Notice.Root
							intent={
								// eslint-disable-next-line no-nested-ternary
								bad
									? 'error'
									: skipped.length
										? 'warning'
										: 'info'
							}
						>
							<Notice.Description>
								{ skipped.length > 0
									? skipped.map( ( item, index ) => (
											<Fragment key={ item.id }>
												{ index > 0 && <br /> }
												{ skippedText( item ) }
											</Fragment>
										) )
									: RESULTS[ trace.result ] }
								{ trace.steps.length > 0 &&
									! trace.exists &&
									trace.result === 'ok' &&
									' ' +
										__(
											'The final URL does not show a page of this site; check it.',
											'wpfair-redirect'
										) }
							</Notice.Description>
						</Notice.Root>
					</Stack>
				) }
			</Stack>
		</SettingsGroup>
	);
}

export function Health( { onChanged }: { onChanged: () => void } ) {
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
			createErrorNotice( errorMessage( e ), { type: 'snackbar' } );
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
					'wpfair-redirect'
				),
				{ type: 'snackbar' }
			);
			onChanged();
			load();
		} catch ( e ) {
			createErrorNotice( errorMessage( e ), { type: 'snackbar' } );
		}
	};
	// Target check (#60): batches until every external target was asked once since the click.
	const [ targets, setTargets ] = useState< {
		running: boolean;
		checked: number;
		remaining: number;
	} | null >( null );
	const checkTargets = async () => {
		let since: string | undefined;
		let checked = 0;
		setTargets( { running: true, checked, remaining: 0 } );
		try {
			// Until every due target is done; a batch that checks nothing ends the run as well.
			for (;;) {
				const batch = await api.checkTargets( since );
				since = batch.since;
				checked += batch.checked;
				const more = batch.remaining > 0 && batch.checked > 0;
				setTargets( {
					running: more,
					checked,
					remaining: batch.remaining,
				} );
				if ( ! more ) {
					break;
				}
			}
			await load();
		} catch ( e ) {
			setTargets( null );
			createErrorNotice( errorMessage( e ), { type: 'snackbar' } );
		}
	};
	const targetLine = (
		<Stack direction="row" gap="md" align="center" wrap="wrap">
			<Text variant="body-sm" className="fair-muted">
				{ targets?.running &&
					sprintf(
						/* translators: 1: targets checked, 2: targets left */
						__(
							'Checking external targets: %1$d done, %2$d left.',
							'wpfair-redirect'
						),
						targets.checked,
						targets.remaining
					) }
				{ targets &&
					! targets.running &&
					sprintf(
						/* translators: %d: number of external targets */
						_n(
							'%d external target checked.',
							'%d external targets checked.',
							targets.checked,
							'wpfair-redirect'
						),
						targets.checked
					) }
				{ ! targets &&
					__(
						'External targets are checked only when you ask, or every week if you turn it on in the settings.',
						'wpfair-redirect'
					) }
			</Text>
			<Button
				variant="outline"
				onClick={ checkTargets }
				loading={ !! targets?.running }
				disabled={ !! targets?.running }
			>
				{ __( 'Check external targets', 'wpfair-redirect' ) }
			</Button>
		</Stack>
	);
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
						'wpfair-redirect'
					) }
				</Notice.Description>
			</Notice.Root>
		);
	} else {
		body = (
			<Stack direction="column" gap="sm">
				<Text variant="body-md">
					{ sprintf(
						/* translators: %d: number of problems */
						_n(
							'%d redirect needs attention.',
							'%d redirects need attention.',
							problems.length,
							'wpfair-redirect'
						),
						problems.length
					) }
				</Text>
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
									{ __(
										'Point to final URL',
										'wpfair-redirect'
									) }
								</Button>
							) }
						</li>
					) ) }
				</ul>
			</Stack>
		);
	}
	return (
		<SettingsGroup
			id="health-check"
			title={ __( 'Health check', 'wpfair-redirect' ) }
			description={ __(
				'Checks every redirect for loops, chains, missing or failing targets, ended schedules and pages it hides.',
				'wpfair-redirect'
			) }
			actions={
				<Button
					variant="minimal"
					onClick={ load }
					loading={ checking }
					disabled={ checking }
				>
					{ __( 'Check again', 'wpfair-redirect' ) }
				</Button>
			}
		>
			<Stack direction="column" gap="md">
				{ body }
				{ targetLine }
			</Stack>
		</SettingsGroup>
	);
}
