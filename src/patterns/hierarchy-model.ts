/**
 * Moving items in lists and two-level groups, free of WordPress so it stays unit-testable.
 * A "gap" is a position between items before the moved item is taken out: 0 is the start, length the end.
 * Moves that change nothing return the same array, so callers can skip an undo step.
 */
export type HierarchyItem = { id: string; label: string };
export type HierarchyGroup = {
	id: string;
	label: string;
	items: HierarchyItem[];
};

/** Moves the item at `from` into `gap` of the same list. */
export function reorderAtGap< T >(
	items: T[],
	from: number,
	gap: number
): T[] {
	if (
		! Number.isInteger( from ) ||
		! Number.isInteger( gap ) ||
		from < 0 ||
		from >= items.length ||
		gap < 0 ||
		gap > items.length ||
		gap === from ||
		gap === from + 1
	) {
		return items;
	}
	const next = [ ...items ];
	const [ item ] = next.splice( from, 1 );
	next.splice( gap > from ? gap - 1 : gap, 0, item );
	return next;
}

/** Moves item `id` into `gap` of group `target`, within one group or across groups. */
export function moveHierarchyItem< T extends HierarchyGroup >(
	groups: T[],
	id: string,
	target: string,
	gap: number
): T[] {
	const source = groups.find( ( group ) =>
		group.items.some( ( item ) => item.id === id )
	);
	const destination = groups.find( ( group ) => group.id === target );
	if (
		! source ||
		! destination ||
		! Number.isInteger( gap ) ||
		gap < 0 ||
		gap > destination.items.length
	) {
		return groups;
	}
	const from = source.items.findIndex( ( item ) => item.id === id );
	if ( source === destination ) {
		const items = reorderAtGap( source.items, from, gap );
		return items === source.items
			? groups
			: groups.map( ( group ) =>
					group === source ? { ...group, items } : group
				);
	}
	const item = source.items[ from ];
	return groups.map( ( group ) => {
		if ( group === source ) {
			return {
				...group,
				items: group.items.filter( ( entry ) => entry.id !== id ),
			};
		}
		if ( group === destination ) {
			const items = [ ...group.items ];
			items.splice( gap, 0, item );
			return { ...group, items };
		}
		return group;
	} );
}
