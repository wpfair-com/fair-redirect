/**
 * Broken links (#89): links and images in posts, pages and menus that end in an error or, inside the site,
 * in a redirect. Its own tab, with the same redirect drawer as the 404 log. The list opens on the broken
 * ones; links that pass a redirect, such as one just created here, sit under their own filter (#110).
 */
import { useDispatch } from '@wordpress/data';
import { useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { arrowRight, pencil, unseen, update } from '@wordpress/icons';
import { store as noticesStore } from '@wordpress/notices';
import {
	Badge,
	Button,
	CheckboxControl,
	Link,
	Notice,
	Stack,
	Text,
	VisuallyHidden,
} from '@wordpress/ui';
import type { ReactNode, SyntheticEvent } from 'react';
import {
	errorMessage,
	ErrorNotice,
	formatNumber,
	ListView,
	Panel,
	useCached,
	useGoToTab,
} from '../../src/patterns';
import type { Action, Field, View } from '../../src/patterns';
import { api } from './api';
import type { BrokenLink, LinkScanState } from './api';
import { RedirectDrawer } from './redirect-drawer';

/** A redirect helps only a link of this site that ends in an error. */
const canRedirect = ( item: BrokenLink ) =>
	item.internal && item.problem === 'broken';

const STATE = [
	{ value: 'open', label: __( 'Open', 'fair-redirect' ) },
	{ value: 'ignored', label: __( 'Ignored', 'fair-redirect' ) },
];

const PLACE = [
	{ value: 'internal', label: __( 'Internal', 'fair-redirect' ) },
	{ value: 'external', label: __( 'External', 'fair-redirect' ) },
];

const PROBLEM = [
	{ value: 'broken', label: __( 'Broken', 'fair-redirect' ) },
	{ value: 'redirect', label: __( 'Passes a redirect', 'fair-redirect' ) },
];

// A click on a row also selects it in DataViews; the links keep their click.
const stop = ( event: SyntheticEvent ) => event.stopPropagation();

/**
 * Opens the editor of the post or menu the link was found in, in a new tab: broken links are fixed one
 * post after another. Plain text when there is nothing to edit.
 */
export function EditLink( {
	item,
	children,
}: {
	item: BrokenLink;
	children: ReactNode;
} ) {
	if ( ! item.found_in.edit_url ) {
		return <span>{ children }</span>;
	}
	return (
		<Link href={ item.found_in.edit_url } openInNewTab onClick={ stop }>
			{ children }
		</Link>
	);
}

/** What the answer of a link means, in words. */
export const answerLabel = ( link: BrokenLink ): string => {
	if ( link.problem === 'redirect' ) {
		return sprintf(
			/* translators: %d: HTTP status code, such as 301 */
			__( 'Redirects (%d)', 'fair-redirect' ),
			link.status
		);
	}
	switch ( link.status ) {
		case 1:
			return __( 'No answer', 'fair-redirect' );
		case 404:
			return __( 'Not found (404)', 'fair-redirect' );
		case 410:
			return __( 'Gone (410)', 'fair-redirect' );
		case 451:
			return __( 'Unavailable (451)', 'fair-redirect' );
		default:
			return sprintf(
				/* translators: %d: HTTP status code, such as 500 */
				__( 'Server error (%d)', 'fair-redirect' ),
				link.status
			);
	}
};

const VIEW: View = {
	type: 'table',
	titleField: 'url',
	fields: [ 'answer', 'found_in', 'place' ],
	sort: { field: 'answer', direction: 'asc' },
	page: 1,
	perPage: 20,
	filters: [
		{ field: 'state', operator: 'isAny', value: [ 'open' ] },
		{ field: 'problem', operator: 'isAny', value: [ 'broken' ] },
	],
	layout: { density: 'balanced' },
};

/** Progress of a running scan in one sentence. */
const progress = ( state: LinkScanState ): string => {
	if ( state.phase === 'check' ) {
		return sprintf(
			/* translators: 1: links checked, 2: links left */
			__( 'Checking links: %1$d done, %2$d left.', 'fair-redirect' ),
			state.checked,
			state.remaining ?? 0
		);
	}
	return sprintf(
		/* translators: %d: number of posts, pages and menu items */
		_n(
			'Reading the content: %d item read.',
			'Reading the content: %d items read.',
			state.scanned,
			'fair-redirect'
		),
		state.scanned
	);
};

export function BrokenLinks( {
	checking,
	onChanged,
}: {
	/** Whether the weekly scan is on (setting check_links). */
	checking: boolean;
	onChanged?: () => void;
} ) {
	const goTo = useGoToTab();
	const { createSuccessNotice, createErrorNotice } =
		useDispatch( noticesStore );
	const cached = useCached( 'links', () => api.links() );
	const data = cached.data;
	const [ scanning, setScanning ] = useState< LinkScanState | null >( null );
	const [ fixing, setFixing ] = useState< BrokenLink[] >( [] );
	// Links to other sites cost one request each, so they are checked only when the user asks.
	const [ external, setExternal ] = useState( false );
	// One scan at a time: every button and the empty state go through here, before the first answer too.
	const busy = useRef( false );

	const scan = async () => {
		if ( busy.current ) {
			return;
		}
		busy.current = true;
		setScanning( {
			phase: 'posts',
			running: true,
			started: null,
			finished: null,
			external,
			local: false,
			scanned: 0,
			checked: 0,
		} );
		try {
			let state = await api.scanLinks( true, external );
			setScanning( state );
			while ( state.running ) {
				state = await api.scanLinks( false, external );
				setScanning( state );
			}
			await cached.reload();
			createSuccessNotice(
				sprintf(
					/* translators: %d: number of links checked */
					_n(
						'Scan done, %d link checked.',
						'Scan done, %d links checked.',
						state.checked,
						'fair-redirect'
					),
					state.checked
				),
				{ type: 'snackbar' }
			);
		} catch ( e ) {
			createErrorNotice( errorMessage( e ), { type: 'snackbar' } );
		} finally {
			busy.current = false;
			setScanning( null );
		}
	};

	const batch = async (
		action: 'ignore' | 'open' | 'recheck',
		selected: BrokenLink[]
	) => {
		try {
			let ids = selected.map( ( link ) => link.id );
			// A recheck stops after 15 seconds and returns the links it did not reach; they go again.
			while ( ids.length ) {
				const result = await api.linkBatch( action, ids );
				ids = result.remaining ?? [];
			}
			await cached.reload();
		} catch ( e ) {
			createErrorNotice( errorMessage( e ), { type: 'snackbar' } );
		}
	};

	const redirect = async ( target: string, postId: number ) => {
		const result = await api.linkBatch(
			'redirect',
			fixing.map( ( link ) => link.id ),
			{ target, target_id: postId }
		);
		setFixing( [] );
		await cached.reload();
		// The redirect also closed the 404 log entries of these URLs.
		onChanged?.();
		createSuccessNotice(
			sprintf(
				/* translators: %d: number of redirects */
				_n(
					'%d redirect created.',
					'%d redirects created.',
					result.changed,
					'fair-redirect'
				),
				result.changed
			),
			{ type: 'snackbar' }
		);
		if ( result.errors?.length ) {
			createErrorNotice( result.errors[ 0 ].message, {
				type: 'snackbar',
			} );
		}
	};

	const fields: Field< BrokenLink >[] = [
		{
			id: 'url',
			label: __( 'Link', 'fair-redirect' ),
			type: 'text',
			enableHiding: false,
			enableGlobalSearch: true,
			render: ( { item } ) => (
				<Stack direction="column" gap="xs">
					<EditLink item={ item }>
						<span className="fair-code">{ item.url }</span>
						{ /* Only a real link says which post it edits. */ }
						{ item.found_in.edit_url && (
							<VisuallyHidden>
								{ ' ' +
									sprintf(
										/* translators: %s: title of the post or menu the link is in */
										__( 'Edit %s', 'fair-redirect' ),
										item.found_in.title ||
											__( '(no title)', 'fair-redirect' )
									) }
							</VisuallyHidden>
						) }
					</EditLink>
					{ item.location && (
						<Text variant="body-sm" className="fair-muted">
							{ sprintf(
								/* translators: %s: URL the link redirects to */
								__( 'Leads to %s', 'fair-redirect' ),
								item.location
							) }
						</Text>
					) }
				</Stack>
			),
		},
		{
			id: 'answer',
			label: __( 'Answer', 'fair-redirect' ),
			type: 'text',
			getValue: ( { item } ) =>
				`${ item.problem === 'broken' ? 0 : 1 }-${ item.status }`,
			enableGlobalSearch: false,
			render: ( { item } ) => (
				<Badge
					className="fair-nowrap"
					intent={ item.problem === 'broken' ? 'high' : 'medium' }
				>
					{ answerLabel( item ) }
				</Badge>
			),
		},
		{
			id: 'found_in',
			label: __( 'Found in', 'fair-redirect' ),
			type: 'text',
			enableGlobalSearch: true,
			getValue: ( { item } ) => item.found_in.title,
			render: ( { item } ) => (
				<Stack direction="column" gap="xs">
					<EditLink item={ item }>
						{ item.found_in.title ||
							__( '(no title)', 'fair-redirect' ) }
					</EditLink>
					{ ( item.field || item.kind === 'image' ) && (
						<Text variant="body-sm" className="fair-muted">
							{ [
								item.field,
								item.kind === 'image'
									? __( 'Image', 'fair-redirect' )
									: '',
							]
								.filter( Boolean )
								.join( ', ' ) }
						</Text>
					) }
				</Stack>
			),
		},
		{
			id: 'place',
			label: __( 'Leads to', 'fair-redirect' ),
			type: 'text',
			elements: PLACE,
			filterBy: { operators: [ 'isAny' ] },
			getValue: ( { item } ) =>
				item.internal ? 'internal' : 'external',
		},
		{
			id: 'problem',
			label: __( 'Problem', 'fair-redirect' ),
			type: 'text',
			elements: PROBLEM,
			filterBy: { operators: [ 'isAny' ] },
			getValue: ( { item } ) => item.problem,
		},
		{
			id: 'state',
			label: __( 'Status', 'fair-redirect' ),
			type: 'text',
			elements: STATE,
			filterBy: { operators: [ 'isAny' ] },
			getValue: ( { item } ) => ( item.ignored ? 'ignored' : 'open' ),
		},
	];

	const actions: Action< BrokenLink >[] = [
		{
			id: 'redirect',
			label: __( 'Redirect', 'fair-redirect' ),
			icon: arrowRight,
			supportsBulk: true,
			isEligible: canRedirect,
			callback: ( selected ) => setFixing( selected ),
		},
		{
			id: 'edit',
			label: ( items ) =>
				items[ 0 ]?.found_in.type === 'menu'
					? __( 'Edit menu', 'fair-redirect' )
					: __( 'Edit post', 'fair-redirect' ),
			icon: pencil,
			isEligible: ( item ) => !! item.found_in.edit_url,
			callback: ( [ item ] ) => {
				window.open( item.found_in.edit_url, '_blank', 'noopener' );
			},
		},
		{
			id: 'recheck',
			label: __( 'Check again', 'fair-redirect' ),
			icon: update,
			supportsBulk: true,
			callback: ( selected ) => batch( 'recheck', selected ),
		},
		{
			id: 'ignore',
			label: __( 'Ignore', 'fair-redirect' ),
			icon: unseen,
			supportsBulk: true,
			isEligible: ( item ) => ! item.ignored,
			callback: ( selected ) => batch( 'ignore', selected ),
		},
		{
			id: 'reopen',
			label: __( 'Mark as open', 'fair-redirect' ),
			supportsBulk: true,
			isEligible: ( item ) => item.ignored,
			callback: ( selected ) => batch( 'open', selected ),
		},
	];

	const state = scanning ?? data?.state;
	const never = state?.phase === 'idle';
	const externalWaiting = data?.summary.external_unchecked ?? 0;

	return (
		<Panel
			title={ __( 'Broken links', 'fair-redirect' ) }
			description={ __(
				'Links and images in posts, pages and menus that end in an error, and links within this site that pass a redirect. Found by a scan, before a visitor clicks them.',
				'fair-redirect'
			) }
			actions={
				<Button
					variant="solid"
					onClick={ scan }
					loading={ !! scanning }
					disabled={ !! scanning }
				>
					{ __( 'Scan links', 'fair-redirect' ) }
				</Button>
			}
		>
			<Stack direction="column" gap="lg">
				{ ! checking && (
					<Notice.Root intent="info">
						<Notice.Title>
							{ __( 'The weekly scan is off.', 'fair-redirect' ) }
						</Notice.Title>
						<Notice.Description>
							{ __(
								'Links to other sites are checked only when you scan by hand. Turn the weekly scan on in the settings.',
								'fair-redirect'
							) }
						</Notice.Description>
						<Notice.Actions>
							<Button
								variant="outline"
								onClick={ () =>
									goTo( 'settings', 'weekly-checks' )
								}
							>
								{ __( 'Open settings', 'fair-redirect' ) }
							</Button>
						</Notice.Actions>
					</Notice.Root>
				) }
				{ scanning && (
					<Text variant="body-sm" className="fair-muted">
						{ progress( scanning ) }
					</Text>
				) }
				{ ! scanning && data?.state.running && (
					<Text variant="body-sm" className="fair-muted">
						{ __(
							'The weekly scan is under way. The list fills in as it goes.',
							'fair-redirect'
						) }
					</Text>
				) }
				{ state?.local && (
					<Notice.Root intent="info">
						<Notice.Title>
							{ __(
								'Your site could not open its own pages.',
								'fair-redirect'
							) }
						</Notice.Title>
						<Notice.Description>
							{ __(
								'This is common on local test sites and usually works on a live site. Fair Redirect checked the links within this site from its own data instead. Redirects of other plugins are not seen, and some links may show as not found.',
								'fair-redirect'
							) }
						</Notice.Description>
					</Notice.Root>
				) }
				<Stack direction="column" gap="sm" align="start">
					{ /* While the scan is off, the notice above says how links to other sites are checked. */ }
					{ ! checking && externalWaiting > 0 && (
						<Text variant="body-sm" className="fair-muted">
							{ sprintf(
								/* translators: %s: number of links to other sites */
								_n(
									'%s link to another site is not checked.',
									'%s links to other sites are not checked.',
									externalWaiting,
									'fair-redirect'
								),
								formatNumber( externalWaiting )
							) }
						</Text>
					) }
					{ checking && (
						<Text variant="body-sm" className="fair-muted">
							{ externalWaiting > 0
								? sprintf(
										/* translators: %s: number of links to other sites */
										_n(
											'%s link to another site is not checked. Links to other sites are checked only when you ask, or every week if you turn it on in the settings.',
											'%s links to other sites are not checked. Links to other sites are checked only when you ask, or every week if you turn it on in the settings.',
											externalWaiting,
											'fair-redirect'
										),
										formatNumber( externalWaiting )
									)
								: __(
										'Links to other sites are checked only when you ask, or every week if you turn it on in the settings.',
										'fair-redirect'
									) }
						</Text>
					) }
					<CheckboxControl
						label={ __(
							'Also check links to other sites',
							'fair-redirect'
						) }
						description={ __(
							'Slower: one request to each linked site, when you click Scan links.',
							'fair-redirect'
						) }
						checked={ external }
						disabled={ !! scanning }
						onCheckedChange={ ( checked: boolean ) =>
							setExternal( checked )
						}
					/>
				</Stack>
				{ cached.error && ! data ? (
					<ErrorNotice
						message={ cached.error }
						onRetry={ cached.reload }
					/>
				) : (
					<ListView< BrokenLink >
						items={ data?.items ?? [] }
						isLoading={ cached.loading }
						fields={ fields }
						actions={ actions }
						defaultView={ VIEW }
						getItemId={ ( item ) => String( item.id ) }
						emptyTitle={
							never
								? __( 'No scan yet', 'fair-redirect' )
								: __( 'No broken links', 'fair-redirect' )
						}
						emptyDescription={
							never
								? __(
										'Fair Redirect has not read your content yet. A scan finds links that end in an error before a visitor clicks them.',
										'fair-redirect'
									)
								: __(
										'Every link that was checked works. Links added later are checked by the next scan.',
										'fair-redirect'
									)
						}
						emptyActionLabel={ __( 'Scan links', 'fair-redirect' ) }
						onEmptyAction={ scan }
					/>
				) }
			</Stack>
			<RedirectDrawer
				urls={ [ ...new Set( fixing.map( ( link ) => link.url ) ) ] }
				loadSuggestions={ () => api.linkSuggestions( fixing[ 0 ].id ) }
				onClose={ () => setFixing( [] ) }
				onRedirect={ redirect }
			/>
		</Panel>
	);
}
