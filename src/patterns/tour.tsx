/**
 * Tour: a short guided tour over a plugin page, for plugins with several main functions (design.md,
 * onboarding by complexity). Each step points at one element with a title and one or two sentences;
 * Back, Next and Skip. Built on the `@wordpress/ui` Popover, which brings positioning, focus handling,
 * Escape and reduced motion. Finished or skipped, the tour stays off for this user: the flag lives in
 * `@wordpress/preferences`, which WordPress saves in the user's meta.
 */
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { store as preferencesStore } from '@wordpress/preferences';
import { Button, Popover, Stack, Text } from '@wordpress/ui';

/** Preference scope; `pnpm rename` turns it into the plugin's slug. */
const SCOPE = 'wpfair-redirect';

export type TourStep = {
	/** CSS selector of the element the step points at. */
	target: string;
	title: string;
	/** One or two sentences. */
	description: string;
};

/** The steps whose target is on the page: a missing target is skipped instead of pointing at nothing. */
export function visibleSteps(
	steps: TourStep[],
	root: ParentNode = document
): TourStep[] {
	return steps.filter( ( step ) => root.querySelector( step.target ) );
}

/** Whether the tour `id` is done for this user, and how to end or restart it (for a "Show the tour" link). */
export function useTour( id: string ) {
	const key = `tour-${ id }`;
	const done = useSelect(
		( select ) => !! select( preferencesStore ).get( SCOPE, key ),
		[ key ]
	);
	const { set } = useDispatch( preferencesStore );
	return {
		done,
		finish: () => set( SCOPE, key, true ),
		restart: () => set( SCOPE, key, false ),
	};
}

/** Shows the tour `id` once per user; render it after the content it points at. */
export function Tour( { id, steps }: { id: string; steps: TourStep[] } ) {
	const { done, finish } = useTour( id );
	const [ index, setIndex ] = useState( 0 );
	// Focus sits on Next on every step, so Enter moves on and Back vanishing on step 1 loses no focus.
	const next = useRef< HTMLButtonElement >( null );
	// The targets exist only after the first commit; until then there is nothing to point at.
	const [ mounted, setMounted ] = useState( false );
	useEffect( () => setMounted( true ), [] );
	const shown = mounted && ! done ? visibleSteps( steps ) : [];
	const step = shown[ Math.min( index, shown.length - 1 ) ];
	const anchor = step ? document.querySelector( step.target ) : null;
	useEffect( () => {
		anchor?.scrollIntoView?.( { block: 'nearest' } );
		next.current?.focus();
	}, [ anchor, index ] );
	if ( ! step || ! anchor ) {
		return null;
	}
	const position = shown.indexOf( step );
	const last = position === shown.length - 1;
	const end = () => {
		setIndex( 0 );
		finish();
	};
	return (
		<Popover.Root
			open
			modal
			onOpenChange={ ( open, details ) => {
				// Skip and Escape end the tour; a click outside does not end it by accident.
				if (
					! open &&
					( details.reason === 'escape-key' ||
						details.reason === 'close-press' )
				) {
					end();
				}
			} }
		>
			<Popover.Popup
				className="fair-tour"
				initialFocus={ next }
				positioner={
					<Popover.Positioner
						anchor={ anchor }
						side="bottom"
						sideOffset={ 8 }
					/>
				}
			>
				<Popover.Arrow />
				{ /* Text and buttons sit apart like in a dialog: gap xl between them, sm inside. */ }
				<Stack direction="column" gap="xl">
					<Stack direction="column" gap="sm">
						<Text variant="body-sm" className="fair-muted">
							{ sprintf(
								/* translators: 1: number of this step, 2: number of steps */
								__( 'Step %1$d of %2$d', 'wpfair-redirect' ),
								position + 1,
								shown.length
							) }
						</Text>
						<Popover.Title>{ step.title }</Popover.Title>
						<Popover.Description>
							{ step.description }
						</Popover.Description>
					</Stack>
					<Stack direction="row" gap="sm" justify="space-between">
						{ /* A Close part is what turns on the Popover's modal focus trap. */ }
						<Popover.Close render={ <Button variant="minimal" /> }>
							{ __( 'Skip tour', 'wpfair-redirect' ) }
						</Popover.Close>
						<Stack direction="row" gap="sm">
							{ position > 0 && (
								<Button
									variant="outline"
									onClick={ () => setIndex( position - 1 ) }
								>
									{ __( 'Back', 'wpfair-redirect' ) }
								</Button>
							) }
							<Button
								ref={ next }
								onClick={ () =>
									last ? end() : setIndex( position + 1 )
								}
							>
								{ last
									? __( 'Finish tour', 'wpfair-redirect' )
									: __( 'Next', 'wpfair-redirect' ) }
							</Button>
						</Stack>
					</Stack>
				</Stack>
			</Popover.Popup>
		</Popover.Root>
	);
}
