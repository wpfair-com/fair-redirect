/**
 * Quick add (docs/DESIGN.md, #185): a form across a list card, directly under its head, for adding a row without
 * the drawer. On phones it starts as one button that opens the form, so the rows show first (#194).
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, Stack } from '@wordpress/ui';
import type { ReactNode } from 'react';

// Below WordPress's "small" breakpoint (600 px).
const PHONE = '(max-width: 599px)';

/** Whether the screen is narrower than 600 px; `ListView` switches to the list layout there too. */
export function usePhone() {
	const [ phone, setPhone ] = useState(
		() => !! window.matchMedia?.( PHONE ).matches
	);
	useEffect( () => {
		const query = window.matchMedia?.( PHONE );
		if ( ! query ) {
			return;
		}
		const update = () => setPhone( query.matches );
		update();
		query.addEventListener( 'change', update );
		return () => query.removeEventListener( 'change', update );
	}, [] );
	return phone;
}

/**
 * The children are the fields (`className="fair-quick-add__text"` on text fields, each choice wrapped in
 * `<div className="fair-quick-add__choice">`) and the submit button last; Enter in a field submits.
 */
export function QuickAdd( {
	label,
	onSubmit,
	focus = false,
	children,
}: {
	/** Opens the form on phones; the same words as the submit button, e.g. "Create redirect". */
	label: string;
	onSubmit: () => void;
	/** Opens the form and focuses its first field on mount, for a link that came to add a row (an empty state elsewhere). */
	focus?: boolean;
	children: ReactNode;
} ) {
	const phone = usePhone();
	const [ open, setOpen ] = useState( focus );
	const form = useRef< HTMLFormElement >( null );
	// Opened by the button or by `focus`: the first field takes the focus.
	useEffect( () => {
		if ( open ) {
			form.current
				?.querySelector< HTMLElement >( 'input, [role="combobox"]' )
				?.focus();
		}
	}, [ open ] );
	if ( phone && ! open ) {
		return (
			<div>
				<Button
					aria-expanded={ false }
					onClick={ () => setOpen( true ) }
				>
					{ label }
				</Button>
			</div>
		);
	}
	return (
		<form
			ref={ form }
			onSubmit={ ( event ) => {
				event.preventDefault();
				onSubmit();
			} }
		>
			<Stack
				direction="row"
				gap="sm"
				align="end"
				wrap="wrap"
				className="fair-quick-add"
			>
				{ children }
			</Stack>
		</form>
	);
}
