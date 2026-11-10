import { useDispatch } from '@wordpress/data';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { copy, pencil, trash, unseen } from '@wordpress/icons';
import { store as noticesStore } from '@wordpress/notices';
import {
	Badge,
	Button,
	Drawer,
	InputControl,
	RadioGroupControl,
	Stack,
} from '@wordpress/ui';
import { ListView, Panel, useConfirmAction } from '../../src/patterns';
import type { Action, Field, View } from '../../src/patterns';

type Status = 'active' | 'inactive' | 'draft';
type Item = {
	id: number;
	title: string;
	status: Status;
	type: string;
	views: number;
	updated: string;
};

const STATUS = [
	{ value: 'active', label: __( 'Active', 'fair-redirect' ) },
	{ value: 'inactive', label: __( 'Inactive', 'fair-redirect' ) },
	{ value: 'draft', label: __( 'Draft', 'fair-redirect' ) },
];
const BADGE = { active: 'stable', inactive: 'none', draft: 'draft' } as const;
const TYPES = [
	{ value: 'page', label: __( 'Page', 'fair-redirect' ) },
	{ value: 'post', label: __( 'Post', 'fair-redirect' ) },
	{ value: 'product', label: __( 'Product', 'fair-redirect' ) },
];

// 12 deterministic sample rows, 5 per page: short, and paging still shows.
const SAMPLE: Item[] = Array.from( { length: 12 }, ( _, i ) => ( {
	id: i + 1,
	title: sprintf(
		/* translators: %d: item number */
		__( 'Item %d', 'fair-redirect' ),
		i + 1
	),
	status: ( [ 'active', 'active', 'inactive', 'draft' ] as Status[] )[
		i % 4
	],
	type: TYPES[ i % 3 ].value,
	views: ( i * 37 ) % 500,
	updated: new Date(
		Date.UTC( 2026, 9, 31 - ( i % 28 ), 9 + ( i % 8 ) )
	).toISOString(),
} ) );

const FIELDS: Field< Item >[] = [
	{
		id: 'title',
		label: __( 'Title', 'fair-redirect' ),
		type: 'text',
		enableHiding: false,
		enableGlobalSearch: true,
	},
	{
		id: 'status',
		label: __( 'Status', 'fair-redirect' ),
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
		label: __( 'Type', 'fair-redirect' ),
		type: 'text',
		elements: TYPES,
		filterBy: { operators: [ 'isAny' ] },
	},
	{ id: 'views', label: __( 'Views', 'fair-redirect' ), type: 'integer' },
	{
		id: 'updated',
		label: __( 'Updated', 'fair-redirect' ),
		type: 'date',
	},
];

const VIEW: View = {
	type: 'table',
	titleField: 'title',
	fields: [ 'status', 'type', 'views', 'updated' ],
	sort: { field: 'updated', direction: 'desc' },
	page: 1,
	perPage: 5,
	filters: [],
	layout: { density: 'balanced' },
};

export function ListDemo() {
	const { createSuccessNotice } = useDispatch( noticesStore );
	const [ items, setItems ] = useState( SAMPLE );
	const [ data, setData ] = useState( 'sample' );
	const [ editing, setEditing ] = useState< Item | null >( null );
	const [ draft, setDraft ] = useState< Item | null >( null );
	// Controlled, so choices survive paging: choose on page 1, page on, choose more.
	const [ selection, setSelection ] = useState< string[] >( [] );
	const done = ( message: string ) =>
		createSuccessNotice( message, { type: 'snackbar' } );

	const edit = ( item: Item ) => {
		setEditing( item );
		setDraft( item );
	};
	const del = useConfirmAction< Item >(
		{
			id: 'delete',
			label: __( 'Delete', 'fair-redirect' ),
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
					'fair-redirect'
				),
				selected.length
			),
			description: __( 'This cannot be undone.', 'fair-redirect' ),
			confirmLabel: __( 'Delete', 'fair-redirect' ),
			irreversible: true,
			onConfirm: () => {
				const ids = selected.map( ( s ) => s.id );
				setItems( ( list ) =>
					list.filter( ( it ) => ! ids.includes( it.id ) )
				);
				done(
					sprintf(
						/* translators: %d: number of items */
						_n(
							'%d item deleted.',
							'%d items deleted.',
							ids.length,
							'fair-redirect'
						),
						ids.length
					)
				);
			},
		} )
	);
	const actions: Action< Item >[] = [
		{
			id: 'edit',
			label: __( 'Edit', 'fair-redirect' ),
			icon: pencil,
			isPrimary: true,
			callback: ( [ item ] ) => edit( item ),
		},
		{
			id: 'duplicate',
			label: __( 'Duplicate', 'fair-redirect' ),
			icon: copy,
			callback: ( [ item ] ) => {
				const id = Math.max( ...items.map( ( it ) => it.id ) ) + 1;
				setItems( ( list ) => [
					{
						...item,
						id,
						title: sprintf(
							/* translators: %s: item title */
							__( '%s (copy)', 'fair-redirect' ),
							item.title
						),
						status: 'draft',
						updated: new Date().toISOString(),
					},
					...list,
				] );
				done( __( 'Item duplicated.', 'fair-redirect' ) );
			},
		},
		{
			id: 'deactivate',
			label: __( 'Deactivate', 'fair-redirect' ),
			icon: unseen,
			supportsBulk: true,
			isEligible: ( item ) => item.status === 'active',
			callback: ( selected ) => {
				const ids = selected.map( ( s ) => s.id );
				setItems( ( list ) =>
					list.map( ( it ) =>
						ids.includes( it.id )
							? { ...it, status: 'inactive' }
							: it
					)
				);
				done( __( 'Deactivated.', 'fair-redirect' ) );
			},
		},
		del.action as Action< Item >,
	];

	return (
		<Panel
			title="ListView"
			description={ __(
				'DataViews with search, filters, sort, view options (columns, items per page, density), row and bulk actions. Click a row to edit it; checked rows stay checked across pages.',
				'fair-redirect'
			) }
		>
			<Stack direction="column" gap="lg">
				<RadioGroupControl
					label={ __( 'Data', 'fair-redirect' ) }
					value={ data }
					onValueChange={ ( value ) => {
						setData( String( value ) );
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
							label: __( '50 sample items', 'fair-redirect' ),
						},
						{
							value: 'none',
							label: __( 'No items', 'fair-redirect' ),
						},
						{
							value: 'loading',
							label: __( 'Loading', 'fair-redirect' ),
						},
					] }
				/>
				<ListView< Item >
					items={ items }
					isLoading={ data === 'loading' }
					fields={ FIELDS }
					actions={ actions }
					defaultView={ VIEW }
					getItemId={ ( item ) => String( item.id ) }
					onClickItem={ edit }
					selection={ selection }
					onChangeSelection={ setSelection }
					emptyActionLabel={ __(
						'Add sample items',
						'fair-redirect'
					) }
					onEmptyAction={ () => {
						setItems( SAMPLE );
						setData( 'sample' );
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
									'fair-redirect'
								),
								selection.length
							) }
						</p>
						{ /* The action for the selection of every page sits outside the list; DataViews' bulk actions see the visible page only. */ }
						<Button
							variant="outline"
							onClick={ () => {
								setItems( ( list ) =>
									list.map( ( it ) =>
										selection.includes( String( it.id ) )
											? { ...it, status: 'inactive' }
											: it
									)
								);
								setSelection( [] );
								done( __( 'Deactivated.', 'fair-redirect' ) );
							} }
						>
							{ __(
								'Deactivate checked items',
								'fair-redirect'
							) }
						</Button>
					</Stack>
				) }
			</Stack>
			{ del.element }
			<Drawer.Root
				swipeDirection="right"
				open={ !! editing }
				onOpenChange={ ( open ) => ! open && setEditing( null ) }
			>
				<Drawer.Popup size="small">
					<Drawer.Header>
						<Drawer.Title>
							{ __( 'Edit item', 'fair-redirect' ) }
						</Drawer.Title>
						<Drawer.CloseIconButton />
					</Drawer.Header>
					{ draft && (
						<Drawer.Content>
							<Stack direction="column" gap="lg">
								<InputControl
									label={ __( 'Title', 'fair-redirect' ) }
									value={ draft.title }
									onValueChange={ ( title ) =>
										setDraft( { ...draft, title } )
									}
								/>
								<RadioGroupControl
									label={ __( 'Status', 'fair-redirect' ) }
									value={ draft.status }
									onValueChange={ ( status ) =>
										setDraft( {
											...draft,
											status: status as Status,
										} )
									}
									items={ STATUS }
								/>
							</Stack>
						</Drawer.Content>
					) }
					<Drawer.Footer>
						<Drawer.Action
							onClick={ () => {
								if ( draft ) {
									setItems( ( list ) =>
										list.map( ( it ) =>
											it.id === draft.id
												? {
														...draft,
														updated:
															new Date().toISOString(),
													}
												: it
										)
									);
									done(
										__( 'Changes saved.', 'fair-redirect' )
									);
								}
								setEditing( null );
							} }
						>
							{ __( 'Save changes', 'fair-redirect' ) }
						</Drawer.Action>
					</Drawer.Footer>
				</Drawer.Popup>
			</Drawer.Root>
		</Panel>
	);
}
