/**
 * Lists are always DataViews (design.md): search, filters, sort, pagination, the native view options
 * (columns, items per page, density), row and bulk actions. ListView adds the house defaults, the two
 * empty states and a skeleton while loading.
 */
import { DataViews, filterSortAndPaginate } from '@wordpress/dataviews';
import type { Action, Field, View } from '@wordpress/dataviews';
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { inbox, search as searchIcon } from '@wordpress/icons';
import { Button, EmptyState } from '@wordpress/ui';
import { SkeletonBlock } from './states';
import './list-view.scss';

export type { Action, Field, View };

/**
 * shortcut: filters, sorts and pages in the browser, fine for a few thousand rows; pass server results
 * and paginationInfo through DataViews directly once a plugin lists more.
 */
export function ListView< Item >( {
	items,
	fields,
	actions,
	defaultView,
	getItemId,
	isLoading = false,
	onClickItem,
	emptyTitle = __( 'No items yet', 'fair-redirect' ),
	emptyDescription = __( 'Items you create appear here.', 'fair-redirect' ),
	emptyActionLabel,
	onEmptyAction,
	selection,
	onChangeSelection,
	pinned,
	onUnpin,
}: {
	items: Item[];
	fields: Field< Item >[];
	actions?: Action< Item >[];
	/** The first view; users change it with the view options and the change stays for the session. */
	defaultView: View;
	getItemId: ( item: Item ) => string;
	isLoading?: boolean;
	onClickItem?: ( item: Item ) => void;
	emptyTitle?: string;
	emptyDescription?: string;
	/** The one action of the empty state (design.md: exactly one), e.g. "Create item". */
	emptyActionLabel: string;
	onEmptyAction: () => void;
	/**
	 * Controlled selection (item IDs) that stays across pages, for an action outside the list that reads it,
	 * such as "Import 12 chosen". Needs a bulk action, or DataViews shows no checkboxes; DataViews' own bulk
	 * actions still get the checked rows of the visible page only.
	 */
	selection?: string[];
	onChangeSelection?: ( selection: string[] ) => void;
	/**
	 * Item IDs shown first, in this order, whatever the sort: rows the user just created, so they do not
	 * vanish on a later page. Within search and filters. A new pin goes to the first page. The caller marks
	 * pinned rows itself (e.g. a "New" badge); ListView only orders them.
	 */
	pinned?: string[];
	/** The user chose another sort while rows were pinned: the caller lets them go (and their marks). */
	onUnpin?: () => void;
} ) {
	const [ view, setView ] = useState< View >( defaultView );
	// Each pin once, or its row would show twice while the pagination counts it once.
	const pins = [ ...new Set( pinned ?? [] ) ];
	// A new pin is on the first page: show it there, wherever the user was.
	const pinKey = pins.join( ',' );
	useEffect( () => {
		if ( pinKey ) {
			setView( ( current ) => ( { ...current, page: 1 } ) );
		}
	}, [ pinKey ] );
	// Another sort chosen by the user lets the pins go for good.
	const changeView = ( next: View ) => {
		if (
			pins.length &&
			onUnpin &&
			JSON.stringify( next.sort ?? null ) !==
				JSON.stringify( view.sort ?? null )
		) {
			onUnpin();
		}
		setView( next );
	};
	// Rows that are gone (deleted, list emptied) leave the selection; not while loading, when items is empty.
	useEffect( () => {
		if ( ! selection || ! onChangeSelection || isLoading ) {
			return;
		}
		const ids = new Set( items.map( getItemId ) );
		const kept = selection.filter( ( id ) => ids.has( id ) );
		if ( kept.length !== selection.length ) {
			onChangeSelection( kept );
		}
	}, [ items, selection, onChangeSelection, getItemId, isLoading ] );

	const filtered = filterSortAndPaginate( items, view, fields );
	const { paginationInfo } = filtered;
	let { data } = filtered;
	if ( pins.length ) {
		// Every match in the view's order, the pinned ones first, then the page.
		const all = filterSortAndPaginate(
			items,
			{ ...view, page: 1, perPage: Math.max( items.length, 1 ) },
			fields
		).data;
		const first = pins
			.map( ( id ) => all.find( ( item ) => getItemId( item ) === id ) )
			.filter( ( item ): item is Item => item !== undefined );
		const ordered = [
			...first,
			...all.filter( ( item ) => ! pins.includes( getItemId( item ) ) ),
		];
		const perPage = view.perPage ?? 10;
		const page = view.page ?? 1;
		data = ordered.slice( ( page - 1 ) * perPage, page * perPage );
	}

	if ( isLoading ) {
		return <SkeletonBlock rows={ Math.min( view.perPage ?? 10, 10 ) } />;
	}

	// The user's own search or filters hide every row: offer to clear them. Otherwise, also when the default
	// view hides every row (e.g. all done), say why the list is empty and offer the first step.
	const narrowed =
		( view.search ?? '' ) !== ( defaultView.search ?? '' ) ||
		JSON.stringify( view.filters ?? [] ) !==
			JSON.stringify( defaultView.filters ?? [] );
	const empty =
		items.length && narrowed ? (
			<EmptyState.Root>
				<EmptyState.Icon icon={ searchIcon } />
				<EmptyState.Title>
					{ __( 'No items match', 'fair-redirect' ) }
				</EmptyState.Title>
				<EmptyState.Description>
					{ __(
						'Change the search or the filters to see more.',
						'fair-redirect'
					) }
				</EmptyState.Description>
				<EmptyState.Actions>
					<Button
						variant="outline"
						onClick={ () =>
							// Back to the default view's search and filters, not none: those are not the user's.
							setView( {
								...view,
								search: defaultView.search ?? '',
								filters: defaultView.filters ?? [],
								page: 1,
							} )
						}
					>
						{ __( 'Clear search and filters', 'fair-redirect' ) }
					</Button>
				</EmptyState.Actions>
			</EmptyState.Root>
		) : (
			<EmptyState.Root>
				<EmptyState.Icon icon={ inbox } />
				<EmptyState.Title>{ emptyTitle }</EmptyState.Title>
				<EmptyState.Description>
					{ emptyDescription }
				</EmptyState.Description>
				<EmptyState.Actions>
					<Button onClick={ onEmptyAction }>
						{ emptyActionLabel }
					</Button>
				</EmptyState.Actions>
			</EmptyState.Root>
		);

	return (
		<div className="fair-list">
			{ /* @ts-expect-error DataViews types getItemId through a conditional type that TypeScript cannot resolve for a generic Item; it is always passed here. */ }
			<DataViews< Item >
				data={ data }
				fields={ fields }
				view={ view }
				onChangeView={ changeView }
				paginationInfo={ paginationInfo }
				defaultLayouts={ { table: {}, list: {} } }
				actions={ actions }
				getItemId={ getItemId }
				onClickItem={ onClickItem }
				isItemClickable={ () => !! onClickItem }
				config={ { perPageSizes: [ 10, 20, 50, 100 ] } }
				empty={ empty }
				{ ...( selection && onChangeSelection
					? {
							selection,
							// DataViews reports the selection of the visible page only; keep what is
							// chosen on the other pages, so paging never loses a choice.
							onChangeSelection: (
								next:
									| string[]
									| ( ( current: string[] ) => string[] )
							) => {
								const page = data.map( getItemId );
								const value =
									typeof next === 'function'
										? next( selection )
										: next;
								onChangeSelection( [
									...selection.filter(
										( id ) => ! page.includes( id )
									),
									...value.filter( ( id ) =>
										page.includes( id )
									),
								] );
							},
						}
					: {} ) }
			/>
		</div>
	);
}
