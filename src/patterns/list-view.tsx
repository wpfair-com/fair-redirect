/**
 * Lists are always DataViews (design.md): search, filters, sort, pagination, the native view options
 * (columns, items per page, density), row and bulk actions. ListView adds the house defaults, the two
 * empty states and a skeleton while loading.
 */
import { DataViews, filterSortAndPaginate } from '@wordpress/dataviews';
import type { Action, Field, View } from '@wordpress/dataviews';
import {
	useEffect,
	useLayoutEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { inbox, search as searchIcon } from '@wordpress/icons';
import { Button, EmptyState } from '@wordpress/ui';
import { usePhone } from './quick-add';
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
	emptyTitle = __( 'No items yet', 'wpfair-redirect' ),
	emptyDescription = __( 'Items you create appear here.', 'wpfair-redirect' ),
	emptyActionLabel,
	onEmptyAction,
	selection,
	onChangeSelection,
	pinned,
	onUnpin,
	hideWhenNarrow,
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
	/**
	 * Columns (field IDs of the view) that hide while the table is wider than its card, the first to hide
	 * first, so the table does not scroll sideways under the fixed actions column (#194). Never the title or
	 * what a row needs to be understood, such as its status. The user can still show them in the view options.
	 */
	hideWhenNarrow?: string[];
} ) {
	const [ view, setView ] = useState< View >( defaultView );
	// Below 600 px a table becomes DataViews' list layout, title, fields and actions stacked, as even title and
	// status are wider than a phone (#203). Not without a title to lead the row, and not with a controlled
	// selection: the list layout has no checkboxes and a tap would replace the choice.
	const phone = usePhone();
	const asList =
		phone && view.type === 'table' && !! view.titleField && ! selection;
	const type = asList ? 'list' : view.type;
	const listRef = useRef< HTMLDivElement >( null );
	// How many of the optional columns are hidden now, and those the user showed again in the view options.
	const [ hiddenCount, setHiddenCount ] = useState( 0 );
	const [ shownByUser, setShownByUser ] = useState< string[] >( [] );
	const [ width, setWidth ] = useState( 0 );
	// Only the table has columns; the other layouts show every field.
	const optional =
		type === 'table'
			? ( hideWhenNarrow ?? [] ).filter(
					( id ) =>
						view.fields?.includes( id ) &&
						! shownByUser.includes( id )
				)
			: [];
	const hidden = optional.slice( 0, hiddenCount );
	// A wider card shows every column again, then the layout effect below hides what still does not fit.
	useEffect( () => {
		const element = listRef.current;
		if ( ! element || ! hideWhenNarrow?.length ) {
			return;
		}
		let last = 0;
		const observer = new ResizeObserver( ( [ entry ] ) => {
			const next = Math.round( entry.contentRect.width );
			if ( next > last ) {
				setHiddenCount( 0 );
			}
			last = next;
			setWidth( next );
		} );
		observer.observe( element );
		return () => observer.disconnect();
	}, [ isLoading, hideWhenNarrow?.length ] );
	// DataViews draws the edge of the fixed actions column from the last scroll or resize; tell it the table
	// changed, or the edge stays after the columns hid and nothing scrolls any more.
	useEffect( () => {
		listRef.current
			?.querySelector( '.dataviews-layout__container' )
			?.dispatchEvent( new Event( 'scroll' ) );
	}, [ hiddenCount ] );
	// A field the default view filters by shows as a filter chip the user can reset, not only as a count on
	// the filter button (DataViews' primary filter, #194).
	const defaultFilters = JSON.stringify(
		( defaultView.filters ?? [] ).map( ( filter ) => filter.field )
	);
	const shownFields = useMemo( () => {
		const filtered: string[] = JSON.parse( defaultFilters );
		return fields.map( ( field ) =>
			filtered.includes( field.id ) && field.filterBy !== false
				? {
						...field,
						filterBy: { ...field.filterBy, isPrimary: true },
					}
				: field
		);
	}, [ fields, defaultFilters ] );
	// Each pin once, or its row would show twice while the pagination counts it once.
	const pins = [ ...new Set( pinned ?? [] ) ];
	// A new pin is on the first page: show it there, wherever the user was.
	const pinKey = pins.join( ',' );
	useEffect( () => {
		if ( pinKey ) {
			setView( ( current ) => ( { ...current, page: 1 } ) );
		}
	}, [ pinKey ] );
	const changeView = ( fromList: View ) => {
		// The list layout stands in for the table on phones only; the view keeps its own layout.
		const shown = asList
			? ( { ...fromList, type: view.type } as View )
			: fromList;
		// DataViews sees the view without the hidden columns. One it lists again was shown by the user; the
		// others go back to their places, so a wider card shows them again.
		const own = view.fields ?? [];
		const fieldsBack = [ ...( shown.fields ?? [] ) ];
		const shownAgain = hidden.filter( ( id ) => fieldsBack.includes( id ) );
		if ( shownAgain.length ) {
			setShownByUser( ( list ) => [ ...list, ...shownAgain ] );
		}
		for ( const id of hidden.filter(
			( field ) => ! fieldsBack.includes( field )
		) ) {
			const before = own
				.slice( 0, own.indexOf( id ) )
				.reverse()
				.find( ( field ) => fieldsBack.includes( field ) );
			fieldsBack.splice(
				before ? fieldsBack.indexOf( before ) + 1 : 0,
				0,
				id
			);
		}
		const next = hidden.length ? { ...shown, fields: fieldsBack } : shown;
		// Other columns or another layout: start again from every column; the layout effect hides what does
		// not fit before the browser paints.
		if (
			next.type !== view.type ||
			JSON.stringify( next.fields ?? [] ) !==
				JSON.stringify( view.fields ?? [] ) ||
			shownAgain.length
		) {
			setHiddenCount( 0 );
		}
		// Another sort chosen by the user lets the pins go for good.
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

	// Too wide for its card: hide the next optional column, before the browser paints.
	useLayoutEffect( () => {
		const box = listRef.current?.querySelector(
			'.dataviews-layout__container'
		);
		if (
			box &&
			box.scrollWidth > box.clientWidth + 1 &&
			hiddenCount < optional.length
		) {
			setHiddenCount( hiddenCount + 1 );
		}
	}, [ hiddenCount, optional.length, data, view, width ] );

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
					{ __( 'No items match', 'wpfair-redirect' ) }
				</EmptyState.Title>
				<EmptyState.Description>
					{ __(
						'Change the search or the filters to see more.',
						'wpfair-redirect'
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
						{ __( 'Clear search and filters', 'wpfair-redirect' ) }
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
		<div className="fair-list" ref={ listRef }>
			{ /* @ts-expect-error DataViews types getItemId through a conditional type that TypeScript cannot resolve for a generic Item; it is always passed here. */ }
			<DataViews< Item >
				data={ data }
				fields={ shownFields }
				view={
					hidden.length || asList
						? ( {
								...view,
								type,
								fields: view.fields?.filter(
									( id ) => ! hidden.includes( id )
								),
							} as View )
						: view
				}
				onChangeView={ changeView }
				paginationInfo={ paginationInfo }
				// On phones the list layout only, so the view options offer no table that does not fit.
				defaultLayouts={
					asList ? { list: {} } : { table: {}, list: {} }
				}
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
