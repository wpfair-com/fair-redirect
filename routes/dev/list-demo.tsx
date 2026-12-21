import { useDispatch } from '@wordpress/data';
import { useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { copy, pencil, trash, unseen } from '@wordpress/icons';
import { store as noticesStore } from '@wordpress/notices';
import {
	Badge,
	Button,
	InputControl,
	RadioGroupControl,
	Stack,
} from '@wordpress/ui';
import {
	EditDrawer,
	formatShortDate,
	ListView,
	Panel,
	RowTitle,
	useConfirmAction,
} from '../../src/patterns';
import type { Action, Field, View } from '../../src/patterns';

type Status = 'active' | 'inactive' | 'draft';
type Item = {
	id: number;
	title: string;
	status: Status;
	type: string;
	views: number;
	updated: string;
	/** A page has a URL on the site; the row gets the icon that opens it (#156). */
	url?: string;
};

const STATUS = [
	{ value: 'active', label: __( 'Active', 'wpfair-redirect' ) },
	{ value: 'inactive', label: __( 'Inactive', 'wpfair-redirect' ) },
	{ value: 'draft', label: __( 'Draft', 'wpfair-redirect' ) },
];
const BADGE = { active: 'stable', inactive: 'none', draft: 'draft' } as const;
const TYPES = [
	{ value: 'page', label: __( 'Page', 'wpfair-redirect' ) },
	{ value: 'post', label: __( 'Post', 'wpfair-redirect' ) },
	{ value: 'product', label: __( 'Product', 'wpfair-redirect' ) },
];

// 12 deterministic sample rows, 5 per page: short, and paging still shows.
const SAMPLE: Item[] = Array.from( { length: 12 }, ( _, i ) => ( {
	id: i + 1,
	// One long title shows that titles wrap instead of pushing columns out of view.
	title:
		i === 3
			? __(
					'Spring sale landing page for returning customers with free shipping on every order over fifty euros',
					'wpfair-redirect'
				)
			: sprintf(
					/* translators: %d: item number */
					__( 'Item %d', 'wpfair-redirect' ),
					i + 1
				),
	status: ( [ 'active', 'active', 'inactive', 'draft' ] as Status[] )[
		i % 4
	],
	type: TYPES[ i % 3 ].value,
	// The sample page of a fresh WordPress install, so the icon opens a page that exists; by ID, as its
	// slug works only with pretty permalinks (WordPress forwards the ID to the slug where they are on).
	url: i % 3 === 0 ? window.location.origin + '/?page_id=2' : undefined,
	views: ( i * 37 ) % 500,
	updated: new Date(
		Date.UTC( 2026, 9, 31 - ( i % 28 ), 9 + ( i % 8 ) )
	).toISOString(),
} ) );

const FIELDS: Field< Item >[] = [
	{
		id: 'status',
		label: __( 'Status', 'wpfair-redirect' ),
		type: 'text',
		elements: STATUS,
		filterBy: { operators: [ 'isAny' ] },
		render: ( { item } ) => (
			<Badge intent={ BADGE[ item.status ] }>
				{ STATUS.find( ( s ) => s.value === item.status )?.label ??
					item.status }
			</Badge>
		),
	},
	{
		id: 'type',
		label: __( 'Type', 'wpfair-redirect' ),
		type: 'text',
		elements: TYPES,
		filterBy: { operators: [ 'isAny' ] },
	},
	{ id: 'views', label: __( 'Views', 'wpfair-redirect' ), type: 'integer' },
	{
		id: 'updated',
		label: __( 'Updated', 'wpfair-redirect' ),
		type: 'date',
		// Lists show dates short and numeric (design.md), not in the site's long format.
		render: ( { item } ) => <>{ formatShortDate( item.updated ) }</>,
	},
];

const VIEW: View = {
	type: 'table',
	titleField: 'title',
	fields: [ 'status', 'type', 'views', 'updated' ],
	sort: { field: 'updated', direction: 'desc' },
	page: 1,
	perPage: 5,
	// Products are hidden at first; ListView shows this filter as a chip the user can reset (#194).
	filters: [
		{ field: 'type', operator: 'isAny', value: [ 'page', 'post' ] },
	],
	layout: { density: 'balanced' },
};

export function ListDemo() {
	const { createSuccessNotice, removeNotice } = useDispatch( noticesStore );
	const notice = useRef( 0 );
	const [ items, setItems ] = useState( SAMPLE );
	const [ data, setData ] = useState( 'sample' );
	const [ editing, setEditing ] = useState< Item | null >( null );
	const [ draft, setDraft ] = useState< Item | null >( null );
	// Controlled, so choices survive paging: choose on page 1, page on, choose more.
	const [ selection, setSelection ] = useState< string[] >( [] );
	// New rows (here: duplicates) stay on top, whatever the sort, until the user sorts again.
	const [ fresh, setFresh ] = useState< string[] >( [] );
	// Never reuse a deleted item's id: a stale pin would pin the new row twice.
	const nextId = useRef( SAMPLE.length + 1 );
	// A new action removes the previous snackbar, so only the latest Undo can run. Each gets its own id:
	// reusing one would keep the old snackbar mounted with the rest of its timer (#159).
	const done = ( message: string, undo?: () => void ) => {
		removeNotice( `fair-list-demo-${ notice.current }` );
		notice.current += 1;
		return createSuccessNotice( message, {
			id: `fair-list-demo-${ notice.current }`,
			type: 'snackbar',
			actions: undo
				? [ { label: __( 'Undo', 'wpfair-redirect' ), onClick: undo } ]
				: [],
		} );
	};
	const deactivate = ( ids: number[] ) => {
		setItems( ( list ) =>
			list.map( ( it ) =>
				ids.includes( it.id ) ? { ...it, status: 'inactive' } : it
			)
		);
		done(
			sprintf(
				/* translators: %d: number of items */
				_n(
					'%d item deactivated.',
					'%d items deactivated.',
					ids.length,
					'wpfair-redirect'
				),
				ids.length
			),
			// Only active items can be deactivated, so Undo sets them active again.
			() =>
				setItems( ( list ) =>
					list.map( ( it ) =>
						ids.includes( it.id ) ? { ...it, status: 'active' } : it
					)
				)
		);
	};

	const edit = ( item: Item ) => {
		setEditing( item );
		setDraft( item );
	};
	const del = useConfirmAction< Item >(
		{
			id: 'delete',
			label: __( 'Delete', 'wpfair-redirect' ),
			icon: trash,
			isDestructive: true,
			supportsBulk: true,
		},
		( selected ) => ( {
			title: sprintf(
				/* translators: %d: number of items */
				_n(
					'Delete %d item?',
					'Delete %d items?',
					selected.length,
					'wpfair-redirect'
				),
				selected.length
			),
			description: __(
				'You can undo this in the notice that follows.',
				'wpfair-redirect'
			),
			confirmLabel: __( 'Delete', 'wpfair-redirect' ),
			onConfirm: () => {
				const ids = selected.map( ( s ) => s.id );
				setItems( ( list ) =>
					list.filter( ( it ) => ! ids.includes( it.id ) )
				);
				setFresh( ( pins ) =>
					pins.filter( ( pin ) => ! ids.includes( Number( pin ) ) )
				);
				done(
					sprintf(
						/* translators: %d: number of items */
						_n(
							'%d item deleted.',
							'%d items deleted.',
							ids.length,
							'wpfair-redirect'
						),
						ids.length
					),
					// Rows come back once, even if the list was refilled meanwhile; the view sorts them.
					() =>
						setItems( ( list ) => [
							...list,
							...selected.filter(
								( s ) => ! list.some( ( it ) => it.id === s.id )
							),
						] )
				);
			},
		} )
	);
	const actions: Action< Item >[] = [
		{
			id: 'edit',
			label: __( 'Edit', 'wpfair-redirect' ),
			icon: pencil,
			isPrimary: true,
			callback: ( [ item ] ) => edit( item ),
		},
		{
			id: 'duplicate',
			label: __( 'Duplicate', 'wpfair-redirect' ),
			icon: copy,
			callback: ( [ item ] ) => {
				const id = nextId.current++;
				setItems( ( list ) => [
					{
						...item,
						id,
						title: sprintf(
							/* translators: %s: item title */
							__( '%s (copy)', 'wpfair-redirect' ),
							item.title
						),
						status: 'draft',
						updated: new Date().toISOString(),
					},
					...list,
				] );
				setFresh( ( pins ) => [ String( id ), ...pins ] );
				done( __( 'Item duplicated.', 'wpfair-redirect' ) );
			},
		},
		{
			id: 'deactivate',
			label: __( 'Deactivate', 'wpfair-redirect' ),
			icon: unseen,
			supportsBulk: true,
			isEligible: ( item ) => item.status === 'active',
			callback: ( selected ) =>
				deactivate( selected.map( ( s ) => s.id ) ),
		},
		del.action as Action< Item >,
	];
	// The title runs the main action (edit); a page gets the icon that opens it in a new tab (#156).
	const fields: Field< Item >[] = [
		{
			id: 'title',
			label: __( 'Title', 'wpfair-redirect' ),
			type: 'text',
			enableHiding: false,
			enableGlobalSearch: true,
			render: ( { item } ) => (
				<RowTitle onOpen={ () => edit( item ) } href={ item.url }>
					{ item.title }
				</RowTitle>
			),
		},
		...FIELDS,
	];

	return (
		<Panel
			title="ListView"
			description={ __(
				'DataViews with search, filters, sort, view options (columns, items per page, density), row and bulk actions. Click a title to edit it; the icon after the title of a page opens the page in a new tab; checked rows stay checked across pages; a duplicate stays on top until you sort again. Products are hidden at first; the Type filter shows it and resets with one click.',
				'wpfair-redirect'
			) }
		>
			<Stack direction="column" gap="lg">
				<RadioGroupControl
					label={ __( 'Data', 'wpfair-redirect' ) }
					value={ data }
					onValueChange={ ( value ) => {
						setData( String( value ) );
						setFresh( [] );
						// The demo really empties and refills the list, so the empty state's action has work to do.
						if ( value === 'none' ) {
							setItems( [] );
						} else if ( value === 'sample' ) {
							setItems( SAMPLE );
						}
					} }
					items={ [
						{
							value: 'sample',
							label: __( '12 sample items', 'wpfair-redirect' ),
						},
						{
							value: 'none',
							label: __( 'No items', 'wpfair-redirect' ),
						},
						{
							value: 'loading',
							label: __( 'Loading', 'wpfair-redirect' ),
						},
					] }
				/>
				<ListView< Item >
					items={ items }
					isLoading={ data === 'loading' }
					fields={ fields }
					actions={ actions }
					defaultView={ VIEW }
					getItemId={ ( item ) => String( item.id ) }
					selection={ selection }
					onChangeSelection={ setSelection }
					pinned={ fresh }
					onUnpin={ () => setFresh( [] ) }
					emptyActionLabel={ __(
						'Add sample items',
						'wpfair-redirect'
					) }
					onEmptyAction={ () => {
						setItems( SAMPLE );
						setData( 'sample' );
						setFresh( [] );
					} }
				/>
				{ selection.length > 0 && (
					<Stack direction="row" gap="md" align="center">
						<p className="fair-muted">
							{ sprintf(
								/* translators: %d: number of checked items */
								_n(
									'%d item checked, on all pages.',
									'%d items checked, on all pages.',
									selection.length,
									'wpfair-redirect'
								),
								selection.length
							) }
						</p>
						{ /* The action for the selection of every page sits outside the list; DataViews' bulk actions see the visible page only. */ }
						<Button
							variant="outline"
							onClick={ () => {
								deactivate(
									items
										.filter(
											( it ) =>
												it.status === 'active' &&
												selection.includes(
													String( it.id )
												)
										)
										.map( ( it ) => it.id )
								);
								setSelection( [] );
							} }
						>
							{ __(
								'Deactivate checked items',
								'wpfair-redirect'
							) }
						</Button>
					</Stack>
				) }
			</Stack>
			{ del.element }
			<EditDrawer
				open={ !! editing }
				title={ __( 'Edit item', 'wpfair-redirect' ) }
				saveLabel={ __( 'Save changes', 'wpfair-redirect' ) }
				dirty={
					!! draft &&
					!! editing &&
					( draft.title !== editing.title ||
						draft.status !== editing.status )
				}
				values={ draft }
				onClose={ () => setEditing( null ) }
				onSave={ async () => {
					if ( draft ) {
						setItems( ( list ) =>
							list.map( ( it ) =>
								it.id === draft.id
									? {
											...draft,
											updated: new Date().toISOString(),
										}
									: it
							)
						);
						done( __( 'Changes saved.', 'wpfair-redirect' ) );
					}
				} }
			>
				{ draft && (
					<>
						<InputControl
							label={ __( 'Title', 'wpfair-redirect' ) }
							value={ draft.title }
							onValueChange={ ( title ) =>
								setDraft( { ...draft, title } )
							}
						/>
						<RadioGroupControl
							label={ __( 'Status', 'wpfair-redirect' ) }
							value={ draft.status }
							onValueChange={ ( status ) =>
								setDraft( {
									...draft,
									status: status as Status,
								} )
							}
							items={ STATUS }
						/>
					</>
				) }
			</EditDrawer>
		</Panel>
	);
}
