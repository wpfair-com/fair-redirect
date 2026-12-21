/**
 * Redirect trace: records every redirect of the site for a limited time, with where it came from.
 * State lives in the stage (header badge, banner); this file has the panel, the log and the details.
 */
import { useDispatch } from '@wordpress/data';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';
import { Badge, Button, Drawer, Notice, Stack, Text } from '@wordpress/ui';
import {
	ConfirmDialog,
	errorMessage,
	FactList,
	formatDate,
	formatShortDate,
	ListView,
	RowTitle,
	SettingsGroup,
	Select,
	SkeletonBlock,
} from '../../src/patterns';
import type { Field } from '../../src/patterns';
import { api } from './api';
import type { TraceEntry, TraceState } from './api';
import { codeLabel } from './labels';

/** What WordPress's own redirects do, by the function that sent them. */
const CORE: Record< string, string > = {
	redirect_canonical: __(
		'WordPress canonical redirect: it corrects the URL, for example a missing slash, www or an old ?p= link.',
		'wpfair-redirect'
	),
	wp_old_slug_redirect: __(
		'WordPress redirect from the old URL of a renamed post.',
		'wpfair-redirect'
	),
	auth_redirect: __(
		'WordPress sends visitors who are not logged in to the login page.',
		'wpfair-redirect'
	),
	wp_redirect_admin_locations: __(
		'WordPress shortcut, for example /admin or /login.',
		'wpfair-redirect'
	),
};

const TYPES: Record< string, string > = {
	plugin: __( 'Plugin', 'wpfair-redirect' ),
	'mu-plugin': __( 'Must-use plugin', 'wpfair-redirect' ),
	theme: __( 'Theme', 'wpfair-redirect' ),
	core: __( 'WordPress', 'wpfair-redirect' ),
	'wpfair-redirect': __( 'wpfair Redirect', 'wpfair-redirect' ),
	header: __( 'Unknown', 'wpfair-redirect' ),
	unknown: __( 'Unknown', 'wpfair-redirect' ),
};

const CONTEXTS: Record< string, string > = {
	front: __( 'Front end', 'wpfair-redirect' ),
	admin: __( 'Admin', 'wpfair-redirect' ),
	login: __( 'Login', 'wpfair-redirect' ),
	rest: __( 'REST API', 'wpfair-redirect' ),
	ajax: __( 'AJAX', 'wpfair-redirect' ),
	cron: __( 'Cron', 'wpfair-redirect' ),
};

/** A URL of this site as its path; other URLs stay whole, also http:// of this host (HTTPS redirects). */
export const shortUrl = ( url: string ): string => {
	try {
		const parsed = new URL( url, window.location.origin );
		return parsed.origin === window.location.origin
			? parsed.pathname + parsed.search
			: url;
	} catch {
		return url;
	}
};

/** Who sent the redirect, in words. */
export const originName = ( entry: TraceEntry ): string => {
	const { origin } = entry;
	if ( origin.type === 'header' ) {
		return __( 'Sent without wp_redirect()', 'wpfair-redirect' );
	}
	if ( origin.type === 'core' ) {
		return 'WordPress';
	}
	return origin.name || origin.slug || TYPES[ origin.type ] || origin.type;
};

/** Minutes left of a running trace, from the server's clock. */
export const minutesLeft = ( state: TraceState ): number =>
	state.until && state.now
		? Math.max(
				0,
				Math.ceil(
					( Date.parse( state.until ) - Date.parse( state.now ) ) /
						60000
				)
			)
		: 0;

/** Plain text of an entry, to paste into a support ticket. */
const asText = ( entry: TraceEntry ): string =>
	[
		`${ entry.time }  ${ entry.method } ${ entry.url }`,
		`→ ${ entry.code } ${ entry.target }`,
		`X-Redirect-By: ${ entry.by || '-' }`,
		`Origin: ${ TYPES[ entry.origin.type ] ?? entry.origin.type } ${ originName(
			entry
		) } ${ entry.origin.file ?? '' }:${ entry.origin.line ?? '' } ${
			entry.origin.function ?? ''
		}`,
		'',
		...entry.frames,
	].join( '\n' );

function Details( {
	entry,
	onClose,
}: {
	entry: TraceEntry | null;
	onClose: () => void;
} ) {
	const { createSuccessNotice } = useDispatch( noticesStore );
	return (
		<Drawer.Root
			swipeDirection="right"
			open={ !! entry }
			onOpenChange={ ( next ) => ! next && onClose() }
		>
			<Drawer.Popup size="medium">
				<Drawer.Header>
					<Drawer.Title>
						{ __( 'Redirect', 'wpfair-redirect' ) }
					</Drawer.Title>
					<Drawer.CloseIconButton />
				</Drawer.Header>
				{ entry && (
					<Drawer.Content>
						<Stack direction="column" gap="lg">
							<Stack direction="column" gap="xs">
								<span className="fair-code">
									{ shortUrl( entry.url ) }
								</span>
								<Text variant="body-sm" className="fair-muted">
									{ `→ ${ entry.code } ${ shortUrl( entry.target ) }` }
								</Text>
							</Stack>
							{ entry.origin.type === 'core' &&
								CORE[ entry.origin.function ?? '' ] && (
									<Notice.Root intent="info">
										<Notice.Description>
											{
												CORE[
													entry.origin.function ?? ''
												]
											}
										</Notice.Description>
									</Notice.Root>
								) }
							{ entry.origin.type === 'header' && (
								<Notice.Root intent="warning">
									<Notice.Description>
										{ __(
											'This redirect was sent with header() instead of wp_redirect(), so its code cannot be traced. Deactivate plugins one by one to find it.',
											'wpfair-redirect'
										) }
									</Notice.Description>
								</Notice.Root>
							) }
							<FactList
								columns={ 2 }
								items={ [
									[
										__( 'Time', 'wpfair-redirect' ),
										formatDate( entry.time ),
									],
									[
										__( 'Sent by', 'wpfair-redirect' ),
										originName( entry ) ===
										( TYPES[ entry.origin.type ] ?? '' )
											? originName( entry )
											: `${ TYPES[ entry.origin.type ] ?? '' }: ${ originName(
													entry
												) }`,
									],
									[
										__( 'Request', 'wpfair-redirect' ),
										`${ entry.method }, ${
											CONTEXTS[ entry.context ] ??
											entry.context
										}${
											entry.logged_in
												? `, ${ __( 'logged in', 'wpfair-redirect' ) }`
												: ''
										}`,
									],
									[
										__(
											'X-Redirect-By',
											'wpfair-redirect'
										),
										entry.by || '–',
									],
									[
										__( 'File', 'wpfair-redirect' ),
										entry.origin.file ? (
											<span className="fair-code">
												{ `${ entry.origin.file }:${ entry.origin.line }` }
											</span>
										) : (
											'–'
										),
									],
									[
										__( 'Function', 'wpfair-redirect' ),
										entry.origin.function || '–',
									],
									...( entry.redirect_id
										? ( [
												[
													__(
														'wpfair Redirect rule',
														'wpfair-redirect'
													),
													`#${ entry.redirect_id }`,
												],
											] as [ string, string ][] )
										: [] ),
								] }
							/>
							{ entry.frames.length > 0 && (
								<Stack direction="column" gap="xs">
									<Text variant="heading-sm">
										{ __(
											'Call stack',
											'wpfair-redirect'
										) }
									</Text>
									<ol className="fair-frames">
										{ entry.frames.map( ( frame, i ) => (
											<li key={ i } className="fair-code">
												{ frame }
											</li>
										) ) }
									</ol>
								</Stack>
							) }
							<Button
								variant="outline"
								onClick={ () =>
									navigator.clipboard
										.writeText( asText( entry ) )
										.then(
											() =>
												createSuccessNotice(
													__(
														'Details copied.',
														'wpfair-redirect'
													),
													{
														type: 'snackbar',
													}
												),
											() => {}
										)
								}
							>
								{ __( 'Copy details', 'wpfair-redirect' ) }
							</Button>
						</Stack>
					</Drawer.Content>
				) }
			</Drawer.Popup>
		</Drawer.Root>
	);
}

export function TracePanel( {
	trace,
	onChange,
}: {
	trace: {
		data?: TraceState;
		error?: string;
		loading: boolean;
		reload: () => void;
	};
	onChange: ( state: TraceState ) => void;
} ) {
	const { createErrorNotice } = useDispatch( noticesStore );
	const [ minutes, setMinutes ] = useState( '30' );
	const [ busy, setBusy ] = useState( false );
	const [ open, setOpen ] = useState< TraceEntry | null >( null );
	const [ clearing, setClearing ] = useState( false );
	const state = trace.data;

	const run = async ( action: () => Promise< TraceState > ) => {
		setBusy( true );
		try {
			onChange( await action() );
		} catch ( e ) {
			createErrorNotice( errorMessage( e ), { type: 'snackbar' } );
		} finally {
			setBusy( false );
		}
	};

	const fields: Field< TraceEntry >[] = [
		{
			id: 'url',
			label: __( 'Request', 'wpfair-redirect' ),
			type: 'text',
			enableHiding: false,
			enableGlobalSearch: true,
			render: ( { item } ) => (
				<Stack direction="column" gap="xs">
					{ /* Its own control, not onClickItem: ListView's list layout on phones has no clickable row. */ }
					<RowTitle onOpen={ () => setOpen( item ) }>
						<span className="fair-code" title={ item.url }>
							{ shortUrl( item.url ) }
						</span>
					</RowTitle>
					<Text
						variant="body-sm"
						className="fair-muted fair-code"
						title={ item.target }
					>
						{ `→ ${ shortUrl( item.target ) }` }
					</Text>
				</Stack>
			),
		},
		{
			id: 'code',
			label: __( 'Status code', 'wpfair-redirect' ),
			type: 'integer',
			render: ( { item } ) => (
				<Badge intent="informational" className="fair-nowrap">
					{ codeLabel( item.code ) }
				</Badge>
			),
		},
		{
			id: 'origin',
			label: __( 'Sent by', 'wpfair-redirect' ),
			type: 'text',
			enableGlobalSearch: true,
			getValue: ( { item } ) => originName( item ),
			render: ( { item } ) => (
				<Stack direction="column" gap="xs">
					<Text variant="body-md">{ originName( item ) }</Text>
					<Text variant="body-sm" className="fair-muted">
						{ [
							TYPES[ item.origin.type ] !== originName( item )
								? TYPES[ item.origin.type ]
								: '',
							item.origin.function,
						]
							.filter( Boolean )
							.join( ' · ' ) }
					</Text>
				</Stack>
			),
		},
		{
			id: 'context',
			label: __( 'Where', 'wpfair-redirect' ),
			type: 'text',
			elements: Object.entries( CONTEXTS ).map(
				( [ value, label ] ) => ( {
					value,
					label,
				} )
			),
			filterBy: { operators: [ 'isAny' ] },
		},
		{
			id: 'time',
			label: __( 'Time', 'wpfair-redirect' ),
			type: 'datetime',
			getValue: ( { item } ) => new Date( item.time ),
			render: ( { item } ) => <>{ formatShortDate( item.time, true ) }</>,
		},
	];

	if ( ! state && trace.error ) {
		// The trace sees every user's redirects, so only administrators may use it.
		return (
			<SettingsGroup
				id="trace-redirects"
				title={ __( 'Trace redirects', 'wpfair-redirect' ) }
			>
				<Text variant="body-md" className="fair-muted">
					{ __(
						'Only administrators can trace redirects, because the trace sees the requests of every user.',
						'wpfair-redirect'
					) }
				</Text>
			</SettingsGroup>
		);
	}
	if ( ! state ) {
		return (
			<SettingsGroup
				id="trace-redirects"
				title={ __( 'Trace redirects', 'wpfair-redirect' ) }
			>
				<SkeletonBlock rows={ 3 } />
			</SettingsGroup>
		);
	}

	const left = minutesLeft( state );

	return (
		<SettingsGroup
			id="trace-redirects"
			title={ __( 'Trace redirects', 'wpfair-redirect' ) }
			description={ __(
				'Records every redirect of this site for a while, from any plugin, theme or WordPress itself, with the code that sent it. Stored only in the database and visible only here; no IP addresses, and secrets in URLs are masked.',
				'wpfair-redirect'
			) }
		>
			<Stack direction="column" gap="lg">
				{ state.active ? (
					<Notice.Root intent="info">
						<Notice.Title>
							{ sprintf(
								/* translators: %d: minutes */
								_n(
									'Tracing redirects, %d minute left.',
									'Tracing redirects, %d minutes left.',
									left,
									'wpfair-redirect'
								),
								left
							) }
						</Notice.Title>
						<Notice.Description>
							{ __(
								'Open the page that redirects in another tab or browser; new entries show up here. The trace ends by itself.',
								'wpfair-redirect'
							) }
						</Notice.Description>
						<Notice.Actions>
							<Notice.ActionButton
								onClick={ () => run( api.stopTrace ) }
							>
								{ __( 'Stop trace', 'wpfair-redirect' ) }
							</Notice.ActionButton>
						</Notice.Actions>
					</Notice.Root>
				) : (
					<Stack direction="row" gap="sm" align="end" wrap="wrap">
						<Select
							label={ __( 'Run for', 'wpfair-redirect' ) }
							items={ [ 15, 30, 60 ].map( ( m ) => ( {
								value: String( m ),
								label: sprintf(
									/* translators: %d: minutes */
									__( '%d minutes', 'wpfair-redirect' ),
									m
								),
							} ) ) }
							value={ minutes }
							onChange={ setMinutes }
						/>
						<Button
							loading={ busy }
							disabled={ busy }
							onClick={ () =>
								run( () => api.startTrace( Number( minutes ) ) )
							}
						>
							{ __( 'Start trace', 'wpfair-redirect' ) }
						</Button>
					</Stack>
				) }

				{ ! state.active && state.entries.length > 0 && (
					<Text variant="body-sm" className="fair-muted">
						{ __(
							'No trace is running. These are the redirects of the last trace; they are removed after 7 days.',
							'wpfair-redirect'
						) }
					</Text>
				) }
				{ ( state.active || state.entries.length > 0 ) && (
					<ListView< TraceEntry >
						items={ state.entries }
						fields={ fields }
						defaultView={ {
							type: 'table',
							titleField: 'url',
							fields: [ 'code', 'origin', 'context', 'time' ],
							sort: { field: 'time', direction: 'desc' },
							page: 1,
							perPage: 20,
							filters: [],
							layout: { density: 'balanced' },
						} }
						// Request, status code and who sent it always stay.
						hideWhenNarrow={ [ 'context', 'time' ] }
						getItemId={ ( item ) => item.id }
						actions={ [
							{
								id: 'details',
								label: __( 'Details', 'wpfair-redirect' ),
								callback: ( [ item ] ) => setOpen( item ),
							},
						] }
						emptyTitle={ __(
							'No redirect yet',
							'wpfair-redirect'
						) }
						emptyDescription={ __(
							'Open the page that redirects. Each redirect appears here within a few seconds.',
							'wpfair-redirect'
						) }
						emptyActionLabel={ __( 'Refresh', 'wpfair-redirect' ) }
						onEmptyAction={ trace.reload }
					/>
				) }
				{ state.entries.length > 0 && (
					<Stack direction="row" gap="sm">
						<Button
							variant="minimal"
							tone="neutral"
							onClick={ () => setClearing( true ) }
						>
							{ __( 'Clear log', 'wpfair-redirect' ) }
						</Button>
					</Stack>
				) }
			</Stack>
			<Details entry={ open } onClose={ () => setOpen( null ) } />
			<ConfirmDialog
				open={ clearing }
				onOpenChange={ setClearing }
				title={ __( 'Clear the trace log?', 'wpfair-redirect' ) }
				description={ sprintf(
					/* translators: %d: number of entries */
					__( 'Deletes %d recorded redirects.', 'wpfair-redirect' ),
					state.entries.length
				) }
				confirmLabel={ __( 'Clear log', 'wpfair-redirect' ) }
				irreversible
				onConfirm={ async () => onChange( await api.clearTrace() ) }
			/>
		</SettingsGroup>
	);
}

/** Polls the trace while it runs, so new entries and the end of the trace show up by themselves. */
export function useTracePolling(
	active: boolean,
	reload: () => void,
	seconds = 5
) {
	useEffect( () => {
		if ( ! active ) {
			return;
		}
		const timer = setInterval( reload, seconds * 1000 );
		return () => clearInterval( timer );
	}, [ active, reload, seconds ] );
}
