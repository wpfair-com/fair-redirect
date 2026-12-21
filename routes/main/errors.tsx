/**
 * The 404 errors tab (#12, #13): one row per URL with hits; redirect one entry with a suggested target,
 * redirect many to one target, ignore, delete.
 */
import { useDispatch } from '@wordpress/data';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { arrowRight, trash, unseen } from '@wordpress/icons';
import { store as noticesStore } from '@wordpress/notices';
import { Badge, Button, Notice, Stack } from '@wordpress/ui';
import {
	errorMessage,
	ErrorNotice,
	formatNumber,
	formatShortDate,
	ListView,
	Panel,
	useCached,
	useConfirmAction,
	useGoToTab,
	RowTitle,
} from '../../src/patterns';
import type { Action, Field, View } from '../../src/patterns';
import { api } from './api';
import type { ErrorEntry } from './api';
import { RedirectDrawer } from './redirect-drawer';

/** Fixed entries have their redirect; paths such as /wp-content are never redirected (#105). */
const canRedirect = ( item: ErrorEntry ) =>
	item.status !== 'fixed' && item.redirectable;

const STATUS = [
	{ value: 'open', label: __( 'Open', 'wpfair-redirect' ) },
	{ value: 'ignored', label: __( 'Ignored', 'wpfair-redirect' ) },
	{ value: 'fixed', label: __( 'Fixed', 'wpfair-redirect' ) },
];

const VIEW: View = {
	type: 'table',
	titleField: 'url',
	fields: [ 'hits', 'last_seen', 'referrer', 'status' ],
	sort: { field: 'hits', direction: 'desc' },
	page: 1,
	perPage: 20,
	filters: [ { field: 'status', operator: 'isAny', value: [ 'open' ] } ],
	layout: { density: 'balanced' },
};

export function ErrorList( {
	logging,
	onChanged,
	refresh = 0,
}: {
	logging: boolean;
	onChanged?: () => void;
	/** Bumped when something else changed the log, such as a redirect from the broken links. */
	refresh?: number;
} ) {
	const goTo = useGoToTab();
	const { createSuccessNotice, createErrorNotice } =
		useDispatch( noticesStore );
	const cached = useCached( 'errors', () => api.errors() );
	const seen = useRef( refresh );
	useEffect( () => {
		if ( seen.current !== refresh ) {
			seen.current = refresh;
			cached.reload();
		}
		// Only a new refresh value reloads; the cache keeps its own identity.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ refresh ] );
	const items = cached.data ?? [];
	const setItems = ( update: ( rows: ErrorEntry[] ) => ErrorEntry[] ) =>
		cached.setData( ( rows ) => update( rows ?? [] ) );
	const [ fixing, setFixing ] = useState< ErrorEntry[] >( [] );
	const open = ( entries: ErrorEntry[] ) => setFixing( entries );

	const setStatus = ( ids: number[], status: ErrorEntry[ 'status' ] ) =>
		setItems( ( list ) =>
			list.map( ( e ) => ( ids.includes( e.id ) ? { ...e, status } : e ) )
		);

	const redirect = async ( url: string, postId: number, anyway: boolean ) => {
		const result = await api.errorBatch(
			'redirect',
			fixing.map( ( e ) => e.id ),
			{
				target: url,
				target_id: postId,
				anyway,
			}
		);
		// Only the entries the server fixed; the others keep their status and show why.
		const fixed = result.fixed ?? [];
		const created = result.created ?? [];
		setStatus( fixed, 'fixed' );
		setFixing( [] );
		onChanged?.();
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
				actions: created.length
					? [
							{
								label: __( 'Undo', 'wpfair-redirect' ),
								onClick: async () => {
									try {
										await api.batch( 'delete', created );
										await api.errorBatch( 'open', fixed );
										setStatus( fixed, 'open' );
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

	// Ignore and Mark as open take the row out of the filtered list, so a snackbar says what happened and
	// offers Undo; a failure keeps the rows and says why (#181). Undo of Mark as open restores only the
	// ignored entries: a fixed one has its redirect and becomes fixed again only through it.
	const changeStatus = async (
		selected: ErrorEntry[],
		action: 'ignore' | 'open'
	) => {
		const ids = selected.map( ( e ) => e.id );
		const back = selected
			.filter( ( e ) => e.status === 'ignored' )
			.map( ( e ) => e.id );
		const undo = action === 'ignore' ? ids : back;
		try {
			await api.errorBatch( action, ids );
		} catch ( e ) {
			createErrorNotice( errorMessage( e ), { type: 'snackbar' } );
			return;
		}
		setStatus( ids, action === 'ignore' ? 'ignored' : 'open' );
		onChanged?.();
		createSuccessNotice(
			action === 'ignore'
				? sprintf(
						/* translators: %d: number of 404 log entries */
						_n(
							'%d entry ignored.',
							'%d entries ignored.',
							ids.length,
							'wpfair-redirect'
						),
						ids.length
					)
				: sprintf(
						/* translators: %d: number of 404 log entries */
						_n(
							'%d entry marked as open.',
							'%d entries marked as open.',
							ids.length,
							'wpfair-redirect'
						),
						ids.length
					),
			{
				type: 'snackbar',
				actions: undo.length
					? [
							{
								label: __( 'Undo', 'wpfair-redirect' ),
								onClick: async () => {
									const previous =
										action === 'ignore' ? 'open' : 'ignore';
									try {
										await api.errorBatch( previous, undo );
										setStatus(
											undo,
											action === 'ignore'
												? 'open'
												: 'ignored'
										);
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
	};

	const del = useConfirmAction< ErrorEntry >(
		{
			id: 'delete',
			label: __( 'Delete', 'wpfair-redirect' ),
			icon: trash,
			isDestructive: true,
			supportsBulk: true,
		},
		( selected ) => ( {
			title: sprintf(
				/* translators: %d: number of entries */
				_n(
					'Delete %d entry?',
					'Delete %d entries?',
					selected.length,
					'wpfair-redirect'
				),
				selected.length
			),
			description: _n(
				'The entry leaves the log. If the URL fails again, it comes back.',
				'The entries leave the log. If the URLs fail again, they come back.',
				selected.length,
				'wpfair-redirect'
			),
			confirmLabel: _n(
				'Delete entry',
				'Delete entries',
				selected.length,
				'wpfair-redirect'
			),
			irreversible: true,
			onConfirm: async () => {
				const ids = selected.map( ( e ) => e.id );
				await api.errorBatch( 'delete', ids );
				setItems( ( list ) =>
					list.filter( ( e ) => ! ids.includes( e.id ) )
				);
				onChanged?.();
				// No Undo, like deleting a redirect: the entry is gone and comes back only when the URL fails again.
				createSuccessNotice(
					sprintf(
						/* translators: %d: number of 404 log entries */
						_n(
							'%d entry deleted.',
							'%d entries deleted.',
							ids.length,
							'wpfair-redirect'
						),
						ids.length
					),
					{ type: 'snackbar' }
				);
			},
		} )
	);

	const fields: Field< ErrorEntry >[] = [
		{
			id: 'url',
			label: __( 'URL', 'wpfair-redirect' ),
			type: 'text',
			enableHiding: false,
			enableGlobalSearch: true,
			render: ( { item } ) => (
				<RowTitle
					onOpen={
						canRedirect( item ) ? () => open( [ item ] ) : undefined
					}
				>
					<span className="fair-code" title={ item.url }>
						{ item.url }
					</span>
				</RowTitle>
			),
		},
		{
			id: 'hits',
			label: __( 'Hits', 'wpfair-redirect' ),
			type: 'integer',
			render: ( { item } ) => <>{ formatNumber( item.hits ) }</>,
		},
		{
			id: 'last_seen',
			label: __( 'Last seen', 'wpfair-redirect' ),
			type: 'datetime',
			getValue: ( { item } ) => new Date( item.last_seen ),
			render: ( { item } ) => <>{ formatShortDate( item.last_seen ) }</>,
		},
		{
			id: 'first_seen',
			label: __( 'First seen', 'wpfair-redirect' ),
			type: 'datetime',
			getValue: ( { item } ) => new Date( item.first_seen ),
			render: ( { item } ) => <>{ formatShortDate( item.first_seen ) }</>,
		},
		{
			id: 'referrer',
			label: __( 'Last referring page', 'wpfair-redirect' ),
			type: 'text',
			enableGlobalSearch: true,
			render: ( { item } ) =>
				item.referrer ? (
					<span className="fair-code" title={ item.referrer }>
						{ item.referrer }
					</span>
				) : (
					<span className="fair-muted">–</span>
				),
		},
		{
			id: 'status',
			label: __( 'Status', 'wpfair-redirect' ),
			type: 'text',
			elements: STATUS,
			filterBy: { operators: [ 'isAny' ] },
			render: ( { item } ) => {
				const intents = {
					open: 'high',
					ignored: 'draft',
					fixed: 'stable',
				} as const;
				return (
					<Badge intent={ intents[ item.status ] }>
						{ STATUS.find( ( s ) => s.value === item.status )
							?.label ?? item.status }
					</Badge>
				);
			},
		},
	];

	const actions: Action< ErrorEntry >[] = [
		{
			id: 'redirect',
			label: __( 'Redirect', 'wpfair-redirect' ),
			icon: arrowRight,
			supportsBulk: true,
			isEligible: canRedirect,
			callback: open,
		},
		{
			id: 'ignore',
			label: __( 'Ignore', 'wpfair-redirect' ),
			icon: unseen,
			supportsBulk: true,
			isEligible: ( item ) => item.status === 'open',
			callback: ( selected ) => changeStatus( selected, 'ignore' ),
		},
		{
			id: 'reopen',
			label: __( 'Mark as open', 'wpfair-redirect' ),
			supportsBulk: true,
			isEligible: ( item ) => item.status !== 'open',
			callback: ( selected ) => changeStatus( selected, 'open' ),
		},
		del.action as Action< ErrorEntry >,
	];

	return (
		<Panel
			title={ __( '404 errors', 'wpfair-redirect' ) }
			description={ __(
				'URLs of this site that visitors asked for and did not find. One row per URL; bots and scans are left out.',
				'wpfair-redirect'
			) }
		>
			<Stack direction="column" gap="lg">
				{ ! logging && (
					<Notice.Root intent="warning">
						<Notice.Title>
							{ __( 'The 404 log is off.', 'wpfair-redirect' ) }
						</Notice.Title>
						<Notice.Description>
							{ __(
								'New 404 errors are not recorded. Turn the log on in the settings.',
								'wpfair-redirect'
							) }
						</Notice.Description>
						<Notice.Actions>
							<Button
								variant="outline"
								onClick={ () => goTo( 'settings' ) }
							>
								{ __( 'Open settings', 'wpfair-redirect' ) }
							</Button>
						</Notice.Actions>
					</Notice.Root>
				) }
				{ cached.error && ! cached.data ? (
					<ErrorNotice
						message={ cached.error }
						onRetry={ cached.reload }
					/>
				) : (
					<ListView< ErrorEntry >
						items={ items }
						isLoading={ cached.loading }
						fields={ fields }
						actions={ actions }
						defaultView={ VIEW }
						// URL, hits and status always stay.
						hideWhenNarrow={ [ 'referrer', 'last_seen' ] }
						getItemId={ ( item ) => String( item.id ) }
						emptyTitle={ __( 'No 404 errors', 'wpfair-redirect' ) }
						emptyDescription={ __(
							'Every URL visitors asked for was found, or the log has just started. Check again in a few days.',
							'wpfair-redirect'
						) }
						emptyActionLabel={ __( 'Reload', 'wpfair-redirect' ) }
						onEmptyAction={ cached.reload }
					/>
				) }
			</Stack>
			{ del.element }

			<RedirectDrawer
				urls={ fixing.map( ( e ) => e.url ) }
				loadSuggestions={ () => api.suggestions( fixing[ 0 ].id ) }
				onClose={ () => setFixing( [] ) }
				onRedirect={ redirect }
			/>
		</Panel>
	);
}
