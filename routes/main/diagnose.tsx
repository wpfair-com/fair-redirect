/**
 * Finding problems (#14): Test URL and the Health check of all redirects. Shown on the Tools tab.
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
	errorMessage,
	ErrorNotice,
	SettingsGroup,
	SkeletonBlock,
	useCached,
} from '../../src/patterns';
import { api } from './api';
import type { Problem, Trace } from './api';

const RESULTS: Record< Trace[ 'result' ], string > = {
	none: __(
		'Fair Redirect has no redirect for this URL. WordPress, the theme or another plugin can still redirect it; the redirect trace shows those.',
		'fair-redirect'
	),
	protected: __(
		'WordPress uses this URL itself, so Fair Redirect never redirects it.',
		'fair-redirect'
	),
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
	return (
		<SettingsGroup
			id="test-url"
			title={ __( 'Test URL', 'fair-redirect' ) }
			description={ __(
				'Shows which redirects of Fair Redirect apply and where they lead. Runs on this site, no external service.',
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
							placeholder={
								/* translators: example path in an empty field; translate the words, keep the slash and the hyphens */
								__( '/old-page', 'fair-redirect' )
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
					'fair-redirect'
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
							'fair-redirect'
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
							'fair-redirect'
						),
						targets.checked
					) }
				{ ! targets &&
					__(
						'External targets are checked only when you ask, or every week if you turn it on in the settings.',
						'fair-redirect'
					) }
			</Text>
			<Button
				variant="outline"
				onClick={ checkTargets }
				loading={ !! targets?.running }
				disabled={ !! targets?.running }
			>
				{ __( 'Check external targets', 'fair-redirect' ) }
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
						'fair-redirect'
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
							'fair-redirect'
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
										'fair-redirect'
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
			title={ __( 'Health check', 'fair-redirect' ) }
			description={ __(
				'Checks every redirect for loops, chains, missing or failing targets, ended schedules and pages it hides.',
				'fair-redirect'
			) }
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
			<Stack direction="column" gap="md">
				{ body }
				{ targetLine }
			</Stack>
		</SettingsGroup>
	);
}
