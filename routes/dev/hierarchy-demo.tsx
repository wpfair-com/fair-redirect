import { useDispatch } from '@wordpress/data';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';
import { HierarchyList, Panel, moveHierarchyItem } from '../../src/patterns';
import type { HierarchyGroup } from '../../src/patterns';

// 2 groups of 3 items: enough to drag within and between groups, short enough for the page.
const GROUPS: HierarchyGroup[] = [ 'A', 'B' ].map( ( letter, g ) => ( {
	id: letter,
	label: sprintf(
		/* translators: %s: group letter */
		__( 'Group %s', 'wpfair-redirect' ),
		letter
	),
	items: Array.from( { length: 3 }, ( _, i ) => {
		const n = g * 3 + i + 1;
		return {
			id: String( n ),
			label: sprintf(
				/* translators: %d: item number */
				__( 'Item %d', 'wpfair-redirect' ),
				n
			),
		};
	} ),
} ) );

export function HierarchyDemo() {
	const { createSuccessNotice } = useDispatch( noticesStore );
	const [ groups, setGroups ] = useState( GROUPS );
	const [ selected, setSelected ] = useState< string >();
	return (
		<Panel
			title="HierarchyList"
			description={ __(
				'Two levels sorted by dragging or with the arrow buttons; every move is announced and can be undone.',
				'wpfair-redirect'
			) }
		>
			<HierarchyList
				groups={ groups }
				selectedId={ selected }
				onSelect={ setSelected }
				onMove={ ( id, target, gap ) => {
					const next = moveHierarchyItem( groups, id, target, gap );
					if ( next === groups ) {
						return;
					}
					const before = groups;
					setGroups( next );
					// One notice id: a new move replaces the previous snackbar, so only the latest Undo can run.
					createSuccessNotice(
						__( 'Item moved.', 'wpfair-redirect' ),
						{
							id: 'fair-hierarchy-move',
							type: 'snackbar',
							actions: [
								{
									label: __( 'Undo', 'wpfair-redirect' ),
									onClick: () => setGroups( before ),
								},
							],
						}
					);
				} }
			/>
		</Panel>
	);
}
