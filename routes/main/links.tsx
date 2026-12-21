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
	RowTitle,
	useCached,
	useGoToTab,
} from '../../src/patterns';
import type { Action, Field, View } from '../../src/patterns';
import { api } from './api';
import type { BrokenLink, LinkScanState } from './api';
import { RedirectDrawer } from './redirect-drawer';

/** A redirect helps only a link of this site that ends in an error, outside /wp-content and the like. */
const canRedirect = ( item: BrokenLink ) =>
	item.redirectable && item.problem === 'broken';

const STATE = [
	{ value: 'open', label: __( 'Open', 'wpfair-redirect' ) },
	{ value: 'ignored', label: __( 'Ignored', 'wpfair-redirect' ) },
];

// Plain words, as the setting "Also check links to other sites" says (#224).
const PLACE = [
	{ value: 'internal', label: __( 'This site', 'wpfair-redirect' ) },
	{ value: 'external', label: __( 'Other sites', 'wpfair-redirect' ) },
];

const PROBLEM = [
	{ value: 'broken', label: __( 'Broken', 'wpfair-redirect' ) },
	{ value: 'redirect', label: __( 'Passes a redirect', 'wpfair-redirect' ) },
];

// A click on a row also selects it in DataViews; the links keep their click.
const stop = ( event: SyntheticEvent ) => event.stopPropagation();

/**
 * Opens the editor of the post or menu the link was found in, in a new tab: broken links are fixed one
 * post after another. Plain text when there is nothing to edit.
 */
/**
 * The editor of the page a link was found on. For a link in the content of a post the URL names the link,
 * so the block editor selects and marks it (#120, `assets/link-jump.js`); a link in a field or a menu
 * opens the editor as it is.
 *
 * @param item Found link.
 */
export const editUrl = ( item: BrokenLink ): string => {
	if ( ! item.found_in.edit_url ) {
		return '';
	}
	if ( item.found_in.type !== 'post' || item.field ) {
		return item.found_in.edit_url;
	}
	const url = new URL( item.found_in.edit_url, window.location.href );
	url.searchParams.set( 'wpfair-redirect-link', item.url );
	return url.toString();
};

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
		<Link href={ editUrl( item ) } openInNewTab onClick={ stop }>
			{ children }
		</Link>
	);
}

/** What the answer of a link means, in words. */
export const answerLabel = ( link: BrokenLink ): string => {
	if ( link.problem === 'redirect' ) {
		return sprintf(
			/* translators: %d: HTTP status code, such as 301 */
			__( 'Redirects (%d)', 'wpfair-redirect' ),
			link.status
		);
	}
	switch ( link.status ) {
		case 1:
			return __( 'No answer', 'wpfair-redirect' );
		case 404:
			return __( 'Not found (404)', 'wpfair-redirect' );
		case 410:
			return __( 'Gone (410)', 'wpfair-redirect' );
		case 451:
			return __( 'Unavailable (451)', 'wpfair-redirect' );
		default:
			return sprintf(
				/* translators: %d: HTTP status code, such as 500 */
				__( 'Server error (%d)', 'wpfair-redirect' ),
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
			__( 'Checking links: %1$d done, %2$d left.', 'wpfair-redirect' ),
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
			'wpfair-redirect'
		),
		state.scanned
	);
};

export function BrokenLinks( {
	checking,
	external,
	onChanged,
}: {
	/** Whether the weekly scan is on (setting check_links). */
	checking: boolean;
	/** Whether scans also check links to other sites (setting check_external). */
	external: boolean;
	onChanged?: () => void;
} ) {
	const goTo = useGoToTab();
	const { createSuccessNotice, createErrorNotice } =
		useDispatch( noticesStore );
	const cached = useCached( 'links', () => api.links() );
	const data = cached.data;
	const [ scanning, setScanning ] = useState< LinkScanState | null >( null );
	const [ fixing, setFixing ] = useState< BrokenLink[] >( [] );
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
			let state = await api.scanLinks( true );
			setScanning( state );
			while ( state.running ) {
				state = await api.scanLinks( false );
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
						'wpfair-redirect'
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

	/** Checks links again; a recheck stops after 15 seconds and returns the links it did not reach. */
	const recheck = async ( ids: number[] ) => {
		while ( ids.length ) {
			const result = await api.linkBatch( 'recheck', ids );
			ids = result.remaining ?? [];
		}
	};

	// Every action answers with a snackbar that names count and object, with Undo where it can be undone,
	// worded like the 404 log (#223).
	const batch = async (
		action: 'ignore' | 'open' | 'recheck',
		selected: BrokenLink[]
	) => {
		const ids = selected.map( ( link ) => link.id );
		// Undo of Mark as open restores only the links that were ignored.
		const undo =
			action === 'ignore'
				? ids
				: selected
						.filter( ( link ) => link.ignored )
						.map( ( link ) => link.id );
		// Ignore and Mark as open change every link to the same URL, in any post; the server counts them.
		let count = ids.length;
		try {
			if ( action === 'recheck' ) {
				await recheck( ids );
			} else {
				count = ( await api.linkBatch( action, ids ) ).changed;
			}
			await cached.reload();
		} catch ( e ) {
			createErrorNotice( errorMessage( e ), { type: 'snackbar' } );
			return;
		}
		const messages = {
			recheck: sprintf(
				/* translators: %d: number of links */
				_n(
					'%d link checked again.',
					'%d links checked again.',
					ids.length,
					'wpfair-redirect'
				),
				ids.length
			),
			ignore: sprintf(
				/* translators: %d: number of links */
				_n(
					'%d link ignored.',
					'%d links ignored.',
					count,
					'wpfair-redirect'
				),
				count
			),
			open: sprintf(
				/* translators: %d: number of links */
				_n(
					'%d link marked as open.',
					'%d links marked as open.',
					count,
					'wpfair-redirect'
				),
				count
			),
		};
		createSuccessNotice( messages[ action ], {
			type: 'snackbar',
			actions:
				action !== 'recheck' && undo.length
					? [
							{
								label: __( 'Undo', 'wpfair-redirect' ),
								onClick: async () => {
									try {
										await api.linkBatch(
											action === 'ignore'
												? 'open'
												: 'ignore',
											undo
										);
										await cached.reload();
									} catch ( e ) {
										createErrorNotice( errorMessage( e ), {
											type: 'snackbar',
										} );
									}
								},
							},
						]
					: [],
		} );
	};

	const redirect = async (
		target: string,
		postId: number,
		anyway: boolean
	) => {
		const ids = fixing.map( ( link ) => link.id );
		const result = await api.linkBatch( 'redirect', ids, {
			target,
			target_id: postId,
			anyway,
		} );
		setFixing( [] );
		await cached.reload();
		// The redirect also closed the 404 log entries of these URLs.
		onChanged?.();
		const created = result.created ?? [];
		const fixed = result.fixed ?? [];
		createSuccessNotice(
			sprintf(
				/* translators: %d: number of redirects */
				_n(
					'%d redirect created.',
					'%d redirects created.',
					result.changed,
					'wpfair-redirect'
				),
				result.changed
			),
			{
				type: 'snackbar',
				// Undo as in the 404 log: the redirects go, the log entries they closed open again, and the
				// links are checked again, so they show as broken as before.
				actions: created.length
					? [
							{
								label: __( 'Undo', 'wpfair-redirect' ),
								onClick: async () => {
									try {
										await api.batch( 'delete', created );
										if ( fixed.length ) {
											await api.errorBatch(
												'open',
												fixed
											);
										}
										await recheck( ids );
										await cached.reload();
										onChanged?.();
									} catch ( e ) {
										createErrorNotice( errorMessage( e ), {
											type: 'snackbar',
										} );
									}
								},
							},
						]
					: [],
			}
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
			label: __( 'Link', 'wpfair-redirect' ),
			type: 'text',
			enableHiding: false,
			enableGlobalSearch: true,
			render: ( { item } ) => (
				<Stack direction="column" gap="xs">
					{ /* The title opens the post with the link, the icon the link itself (#183). */ }
					<RowTitle
						onOpen={
							item.found_in.edit_url
								? () =>
										window.open(
											editUrl( item ),
											'_blank',
											'noopener'
										)
								: undefined
						}
						href={ item.url }
					>
						<span className="fair-code" title={ item.url }>
							{ item.url }
						</span>
						{ /* Only a real link says which post it edits. */ }
						{ item.found_in.edit_url && (
							<VisuallyHidden>
								{ ' ' +
									sprintf(
										/* translators: %s: title of the post or menu the link is in */
										__( 'Edit %s', 'wpfair-redirect' ),
										item.found_in.title ||
											__(
												'(no title)',
												'wpfair-redirect'
											)
									) }
							</VisuallyHidden>
						) }
					</RowTitle>
					{ item.text && (
						<Text variant="body-sm" className="fair-muted">
							{ item.kind === 'image'
								? sprintf(
										/* translators: %s: alternative text of an image */
										__( 'Alt text: %s', 'wpfair-redirect' ),
										item.text
									)
								: sprintf(
										/* translators: %s: text of a link, as the visitor sees it */
										__(
											'Link text: %s',
											'wpfair-redirect'
										),
										item.text
									) }
						</Text>
					) }
					{ item.location && (
						<Text variant="body-sm" className="fair-muted">
							{ sprintf(
								/* translators: %s: URL the link redirects to */
								__( 'Leads to %s', 'wpfair-redirect' ),
								item.location
							) }
						</Text>
					) }
				</Stack>
			),
		},
		{
			id: 'answer',
			label: __( 'Check result', 'wpfair-redirect' ),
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
			label: __( 'Found in', 'wpfair-redirect' ),
			type: 'text',
			enableGlobalSearch: true,
			getValue: ( { item } ) => item.found_in.title,
			render: ( { item } ) => (
				<Stack direction="column" gap="xs">
					<EditLink item={ item }>
						{ item.found_in.title ||
							__( '(no title)', 'wpfair-redirect' ) }
					</EditLink>
					{ ( item.field || item.kind === 'image' ) && (
						<Text variant="body-sm" className="fair-muted">
							{ [
								item.field,
								item.kind === 'image'
									? __( 'Image', 'wpfair-redirect' )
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
			label: __( 'Links to', 'wpfair-redirect' ),
			type: 'text',
			elements: PLACE,
			filterBy: { operators: [ 'isAny' ] },
			getValue: ( { item } ) =>
				item.internal ? 'internal' : 'external',
		},
		{
			id: 'problem',
			label: __( 'Problem', 'wpfair-redirect' ),
			type: 'text',
			elements: PROBLEM,
			filterBy: { operators: [ 'isAny' ] },
			getValue: ( { item } ) => item.problem,
		},
		{
			id: 'state',
			label: __( 'Status', 'wpfair-redirect' ),
			type: 'text',
			elements: STATE,
			filterBy: { operators: [ 'isAny' ] },
			getValue: ( { item } ) => ( item.ignored ? 'ignored' : 'open' ),
		},
	];

	const actions: Action< BrokenLink >[] = [
		{
			id: 'redirect',
			label: __( 'Redirect', 'wpfair-redirect' ),
			icon: arrowRight,
			supportsBulk: true,
			isEligible: canRedirect,
			callback: ( selected ) => setFixing( selected ),
		},
		{
			id: 'edit',
			label: ( items ) =>
				items[ 0 ]?.found_in.type === 'menu'
					? __( 'Edit menu', 'wpfair-redirect' )
					: __( 'Edit post', 'wpfair-redirect' ),
			icon: pencil,
			isEligible: ( item ) => !! item.found_in.edit_url,
			callback: ( [ item ] ) => {
				window.open( editUrl( item ), '_blank', 'noopener' );
			},
		},
		{
			id: 'recheck',
			label: __( 'Check again', 'wpfair-redirect' ),
			icon: update,
			supportsBulk: true,
			callback: ( selected ) => batch( 'recheck', selected ),
		},
		{
			id: 'ignore',
			label: __( 'Ignore', 'wpfair-redirect' ),
			icon: unseen,
			supportsBulk: true,
			isEligible: ( item ) => ! item.ignored,
			callback: ( selected ) => batch( 'ignore', selected ),
		},
		{
			id: 'reopen',
			label: __( 'Mark as open', 'wpfair-redirect' ),
			supportsBulk: true,
			isEligible: ( item ) => item.ignored,
			callback: ( selected ) => batch( 'open', selected ),
		},
	];

	const state = scanning ?? data?.state;
	const never = state?.phase === 'idle';
	const externalWaiting = data?.summary.external_unchecked ?? 0;
	const externalPending = data?.summary.external_pending ?? 0;
	const settingsUrl = new URL( window.location.href );
	settingsUrl.searchParams.set( 'tab', 'settings' );
	settingsUrl.hash = 'weekly-checks';

	return (
		<Panel
			title={ __( 'Broken links', 'wpfair-redirect' ) }
			description={ __(
				'Links and images in posts, pages and menus that end in an error, and links within this site that pass a redirect. Found by a scan, before a visitor clicks them.',
				'wpfair-redirect'
			) }
			actions={
				<Button
					variant="solid"
					onClick={ scan }
					loading={ !! scanning }
					disabled={ !! scanning }
				>
					{ __( 'Scan links', 'wpfair-redirect' ) }
				</Button>
			}
		>
			<Stack direction="column" gap="lg">
				{ ! checking && (
					<Notice.Root intent="info">
						<Notice.Title>
							{ __(
								'The weekly scan is off.',
								'wpfair-redirect'
							) }
						</Notice.Title>
						<Notice.Description>
							{ __(
								'Links are checked only when you click Scan links. Turn the weekly scan on in the settings.',
								'wpfair-redirect'
							) }
						</Notice.Description>
						<Notice.Actions>
							<Button
								variant="outline"
								onClick={ () =>
									goTo( 'settings', 'weekly-checks' )
								}
							>
								{ __( 'Open settings', 'wpfair-redirect' ) }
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
							'wpfair-redirect'
						) }
					</Text>
				) }
				{ state?.local && (
					<Notice.Root intent="info">
						<Notice.Title>
							{ __(
								'Your site could not open its own pages.',
								'wpfair-redirect'
							) }
						</Notice.Title>
						<Notice.Description>
							{ __(
								'This is common on local test sites and usually works on a live site. wpfair Redirect checked the links within this site from its own data instead. Redirects of other plugins are not seen, and some links may show as not found.',
								'wpfair-redirect'
							) }
						</Notice.Description>
					</Notice.Root>
				) }
				{ ! external && externalWaiting > 0 && (
					<Text variant="body-sm" className="fair-muted">
						{ sprintf(
							/* translators: %s: number of links to other sites */
							_n(
								'%s link to another site is not checked.',
								'%s links to other sites are not checked.',
								externalWaiting,
								'wpfair-redirect'
							),
							formatNumber( externalWaiting )
						) }{ ' ' }
						<Link
							href={ settingsUrl.toString() }
							onClick={ ( event ) => {
								// A new tab or window opens the URL itself.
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
								goTo( 'settings', 'weekly-checks' );
							} }
						>
							{ __( 'Change in settings', 'wpfair-redirect' ) }
						</Link>
					</Text>
				) }
				{ externalPending > 0 && (
					<Text variant="body-sm" className="fair-muted">
						{ sprintf(
							/* translators: %s: number of links to other sites */
							_n(
								'%s link to another site did not work in a check. Sites sometimes refuse checks for a while, so it is listed only if it still fails on another day.',
								'%s links to other sites did not work in a check. Sites sometimes refuse checks for a while, so they are listed only if they still fail on another day.',
								externalPending,
								'wpfair-redirect'
							),
							formatNumber( externalPending )
						) }
					</Text>
				) }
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
						// Link, answer and where it was found always stay.
						hideWhenNarrow={ [ 'place' ] }
						getItemId={ ( item ) => String( item.id ) }
						emptyTitle={
							never
								? __( 'No scan yet', 'wpfair-redirect' )
								: __( 'No broken links', 'wpfair-redirect' )
						}
						emptyDescription={
							never
								? __(
										'wpfair Redirect has not read your content yet. A scan finds links that end in an error before a visitor clicks them.',
										'wpfair-redirect'
									)
								: __(
										'Every link that was checked works. Links added later are checked by the next scan.',
										'wpfair-redirect'
									)
						}
						emptyActionLabel={ __(
							'Scan links',
							'wpfair-redirect'
						) }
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
