import { useDispatch } from '@wordpress/data';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { copy, pencil, trash, unseen } from '@wordpress/icons';
import { store as noticesStore } from '@wordpress/notices';
import {
	Badge,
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
	{ value: 'active', label: __( 'Active', 'fair-boilerplate' ) },
	{ value: 'inactive', label: __( 'Inactive', 'fair-boilerplate' ) },
	{ value: 'draft', label: __( 'Draft', 'fair-boilerplate' ) },
];
const BADGE = { active: 'stable', inactive: 'none', draft: 'draft' } as const;
const TYPES = [
	{ value: 'page', label: __( 'Page', 'fair-boilerplate' ) },
	{ value: 'post', label: __( 'Post', 'fair-boilerplate' ) },
	{ value: 'product', label: __( 'Product', 'fair-boilerplate' ) },
];

// 50 deterministic sample rows, so screenshots and tests stay stable.
const SAMPLE: Item[] = Array.from( { length: 50 }, ( _, i ) => ( {
	id: i + 1,
	title: sprintf(
		/* translators: %d: item number */
		__( 'Item %d', 'fair-boilerplate' ),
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
		label: __( 'Title', 'fair-boilerplate' ),
		type: 'text',
		enableHiding: false,
		enableGlobalSearch: true,
	},
	{
		id: 'status',
		label: __( 'Status', 'fair-boilerplate' ),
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
		label: __( 'Type', 'fair-boilerplate' ),
		type: 'text',
		elements: TYPES,
		filterBy: { operators: [ 'isAny' ] },
	},
	{ id: 'views', label: __( 'Views', 'fair-boilerplate' ), type: 'integer' },
	{
		id: 'updated',
		label: __( 'Updated', 'fair-boilerplate' ),
		type: 'date',
	},
];

const VIEW: View = {
	type: 'table',
	titleField: 'title',
	fields: [ 'status', 'type', 'views', 'updated' ],
	sort: { field: 'updated', direction: 'desc' },
	page: 1,
	perPage: 10,
	filters: [],
	layout: { density: 'balanced' },
};

export function ListDemo() {
	const { createSuccessNotice } = useDispatch( noticesStore );
	const [ items, setItems ] = useState( SAMPLE );
	const [ data, setData ] = useState( 'sample' );
	const [ editing, setEditing ] = useState< Item | null >( null );
	const [ draft, setDraft ] = useState< Item | null >( null );
	const done = ( message: string ) =>
		createSuccessNotice( message, { type: 'snackbar' } );

	const edit = ( item: Item ) => {
		setEditing( item );
		setDraft( item );
	};
	const del = useConfirmAction< Item >(
		{
			id: 'delete',
			label: __( 'Delete', 'fair-boilerplate' ),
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
					'fair-boilerplate'
				),
				selected.length
			),
			description: __( 'This cannot be undone.', 'fair-boilerplate' ),
			confirmLabel: __( 'Delete', 'fair-boilerplate' ),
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
							'fair-boilerplate'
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
			label: __( 'Edit', 'fair-boilerplate' ),
			icon: pencil,
			isPrimary: true,
			callback: ( [ item ] ) => edit( item ),
		},
		{
			id: 'duplicate',
			label: __( 'Duplicate', 'fair-boilerplate' ),
			icon: copy,
			callback: ( [ item ] ) => {
				const id = Math.max( ...items.map( ( it ) => it.id ) ) + 1;
				setItems( ( list ) => [
					{
						...item,
						id,
						title: sprintf(
							/* translators: %s: item title */
							__( '%s (copy)', 'fair-boilerplate' ),
							item.title
						),
						status: 'draft',
						updated: new Date().toISOString(),
					},
					...list,
				] );
				done( __( 'Item duplicated.', 'fair-boilerplate' ) );
			},
		},
		{
			id: 'deactivate',
			label: __( 'Deactivate', 'fair-boilerplate' ),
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
				done( __( 'Deactivated.', 'fair-boilerplate' ) );
			},
		},
		del.action as Action< Item >,
	];

	return (
		<Panel
			title="ListView"
			description={ __(
				'DataViews with search, filters, sort, view options (columns, items per page, density), row and bulk actions. Click a row to edit it.',
				'fair-boilerplate'
			) }
		>
			<Stack direction="column" gap="lg">
				<RadioGroupControl
					label={ __( 'Data', 'fair-boilerplate' ) }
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
							label: __( '50 sample items', 'fair-boilerplate' ),
						},
						{
							value: 'none',
							label: __( 'No items', 'fair-boilerplate' ),
						},
						{
							value: 'loading',
							label: __( 'Loading', 'fair-boilerplate' ),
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
					emptyActionLabel={ __(
						'Add sample items',
						'fair-boilerplate'
					) }
					onEmptyAction={ () => {
						setItems( SAMPLE );
						setData( 'sample' );
					} }
				/>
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
							{ __( 'Edit item', 'fair-boilerplate' ) }
						</Drawer.Title>
						<Drawer.CloseIconButton />
					</Drawer.Header>
					{ draft && (
						<Drawer.Content>
							<Stack direction="column" gap="lg">
								<InputControl
									label={ __( 'Title', 'fair-boilerplate' ) }
									value={ draft.title }
									onValueChange={ ( title ) =>
										setDraft( { ...draft, title } )
									}
								/>
								<RadioGroupControl
									label={ __( 'Status', 'fair-boilerplate' ) }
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
										__(
											'Changes saved.',
											'fair-boilerplate'
										)
									);
								}
								setEditing( null );
							} }
						>
							{ __( 'Save changes', 'fair-boilerplate' ) }
						</Drawer.Action>
					</Drawer.Footer>
				</Drawer.Popup>
			</Drawer.Root>
		</Panel>
	);
}
