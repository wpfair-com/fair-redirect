/**
 * Two-level structure (sections with items, chapters with lessons) that users sort by dragging or with
 * buttons. Every drag has a keyboard and touch alternative (arrows within a group, a menu across groups);
 * each move is announced with the new position.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	chevronDown,
	chevronUp,
	dragHandle,
	moreVertical,
} from '@wordpress/icons';
import { Button, IconButton, Menu, Text, VisuallyHidden } from '@wordpress/ui';
import type { HierarchyGroup } from './hierarchy-model';
import './hierarchy.scss';

export * from './hierarchy-model';

// shortcut: two levels; free nesting (pages under pages under pages) needs a tree model, see issue #8.
export function HierarchyList( {
	groups,
	onMove,
	selectedId,
	onSelect,
	label = __( 'Structure', 'fair-boilerplate' ),
}: {
	groups: HierarchyGroup[];
	/** Called with the item, the target group and the gap (see hierarchy-model.ts). */
	onMove: ( id: string, targetGroup: string, gap: number ) => void;
	selectedId?: string;
	onSelect?: ( id: string ) => void;
	label?: string;
} ) {
	const [ collapsed, setCollapsed ] = useState< string[] >( [] );
	const [ dragged, setDragged ] = useState< string | null >( null );
	const [ target, setTarget ] = useState( '' );
	const [ announcement, setAnnouncement ] = useState( '' );
	// After a move across groups the focused menu disappears; focus follows the item to its new place.
	const [ refocus, setRefocus ] = useState< string | null >( null );
	const navRef = useRef< HTMLElement >( null );
	useEffect( () => {
		if ( ! refocus ) {
			return;
		}
		navRef.current
			?.querySelector< HTMLElement >(
				`[data-item="${ CSS.escape( refocus ) }"] [data-move-menu]`
			)
			?.focus();
		setRefocus( null );
	}, [ groups, refocus ] );

	const move = ( id: string, group: HierarchyGroup, gap: number ) => {
		const from = group.items.findIndex( ( i ) => i.id === id );
		const item = groups
			.flatMap( ( g ) => g.items )
			.find( ( i ) => i.id === id );
		onMove( id, group.id, gap );
		// Position after the move, so consecutive moves of one item still change the announcement.
		const position = from !== -1 && gap > from ? gap : gap + 1;
		setAnnouncement(
			sprintf(
				/* translators: 1: item label, 2: position, 3: group label */
				__(
					'%1$s moved to position %2$d in %3$s.',
					'fair-boilerplate'
				),
				item?.label ?? id,
				position,
				group.label
			)
		);
		setCollapsed( ( old ) => old.filter( ( key ) => key !== group.id ) );
		setDragged( null );
		setTarget( '' );
	};

	// Drop zone between two items; visible while dragging, highlighted under the pointer.
	const gapZone = ( group: HierarchyGroup, gap: number ) => (
		<li
			key={ `gap-${ gap }` }
			aria-hidden="true"
			className={ `fair-hierarchy__gap${ dragged ? ' is-dragging' : '' }${
				target === `${ group.id }-${ gap }` ? ' is-target' : ''
			}` }
			onDragOver={ ( event ) => {
				if ( dragged ) {
					event.preventDefault();
					setTarget( `${ group.id }-${ gap }` );
				}
			} }
			onDrop={ ( event ) => {
				event.preventDefault();
				if ( dragged ) {
					move( dragged, group, gap );
				}
			} }
		/>
	);

	return (
		<nav ref={ navRef } aria-label={ label } className="fair-hierarchy">
			<VisuallyHidden render={ <span role="status" /> }>
				{ announcement }
			</VisuallyHidden>
			{ groups.map( ( group ) => {
				const open = ! collapsed.includes( group.id );
				return (
					<section key={ group.id } className="fair-hierarchy__group">
						<Button
							variant="minimal"
							tone="neutral"
							aria-expanded={ open }
							className="fair-hierarchy__head"
							onClick={ () =>
								setCollapsed( ( old ) =>
									open
										? [ ...old, group.id ]
										: old.filter(
												( id ) => id !== group.id
											)
								)
							}
						>
							<Button.Icon
								icon={ open ? chevronUp : chevronDown }
							/>
							{ sprintf(
								/* translators: 1: group label, 2: number of items */
								__( '%1$s (%2$d)', 'fair-boilerplate' ),
								group.label,
								group.items.length
							) }
						</Button>
						{ open && (
							<ul aria-label={ group.label }>
								{ gapZone( group, 0 ) }
								{ group.items.flatMap( ( item, index ) => [
									<li
										key={ item.id }
										data-item={ item.id }
										className={ `fair-hierarchy__item${ selectedId === item.id ? ' is-selected' : '' }` }
									>
										<IconButton
											icon={ dragHandle }
											label={ sprintf(
												/* translators: %s: item label */
												__(
													'Drag %s',
													'fair-boilerplate'
												),
												item.label
											) }
											variant="minimal"
											tone="neutral"
											size="compact"
											draggable
											onDragStart={ ( event ) => {
												setDragged( item.id );
												event.dataTransfer.setData(
													'text/plain',
													item.id
												);
												event.dataTransfer.effectAllowed =
													'move';
											} }
											onDragEnd={ () => {
												setDragged( null );
												setTarget( '' );
											} }
										/>
										{ onSelect ? (
											<Button
												variant="minimal"
												tone="neutral"
												className="fair-hierarchy__label"
												aria-pressed={
													selectedId === item.id
												}
												onClick={ () =>
													onSelect( item.id )
												}
											>
												{ item.label }
											</Button>
										) : (
											<Text
												variant="body-md"
												className="fair-hierarchy__label"
											>
												{ item.label }
											</Text>
										) }
										<IconButton
											icon={ chevronUp }
											label={ sprintf(
												/* translators: %s: item label */
												__(
													'Move %s up',
													'fair-boilerplate'
												),
												item.label
											) }
											variant="minimal"
											tone="neutral"
											size="compact"
											disabled={ index === 0 }
											onClick={ () =>
												move(
													item.id,
													group,
													index - 1
												)
											}
										/>
										<IconButton
											icon={ chevronDown }
											label={ sprintf(
												/* translators: %s: item label */
												__(
													'Move %s down',
													'fair-boilerplate'
												),
												item.label
											) }
											variant="minimal"
											tone="neutral"
											size="compact"
											disabled={
												index === group.items.length - 1
											}
											onClick={ () =>
												move(
													item.id,
													group,
													index + 2
												)
											}
										/>
										{ groups.length > 1 && (
											<Menu.Root>
												<Menu.Trigger
													render={
														<IconButton
															data-move-menu
															icon={
																moreVertical
															}
															label={ sprintf(
																/* translators: %s: item label */
																__(
																	'Move %s to another group',
																	'fair-boilerplate'
																),
																item.label
															) }
															variant="minimal"
															tone="neutral"
															size="compact"
														/>
													}
												/>
												<Menu.Popup>
													{ groups
														.filter(
															( other ) =>
																other.id !==
																group.id
														)
														.map( ( other ) => (
															<Menu.Item
																key={ other.id }
																onClick={ () => {
																	move(
																		item.id,
																		other,
																		other
																			.items
																			.length
																	);
																	setRefocus(
																		item.id
																	);
																} }
															>
																<Menu.ItemLabel>
																	{ sprintf(
																		/* translators: %s: group label */
																		__(
																			'Move to %s',
																			'fair-boilerplate'
																		),
																		other.label
																	) }
																</Menu.ItemLabel>
															</Menu.Item>
														) ) }
												</Menu.Popup>
											</Menu.Root>
										) }
									</li>,
									gapZone( group, index + 1 ),
								] ) }
								{ ! group.items.length && (
									<li className="fair-hierarchy__empty">
										<Text
											variant="body-sm"
											className="fair-muted"
										>
											{ __(
												'No items in this group yet. Drag one here.',
												'fair-boilerplate'
											) }
										</Text>
									</li>
								) }
							</ul>
						) }
					</section>
				);
			} ) }
		</nav>
	);
}
