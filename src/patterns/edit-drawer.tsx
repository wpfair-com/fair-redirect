/**
 * Drawer for creating or editing one item next to a list (backport from wpfair Redirect's redirect drawer,
 * #104): the form as children, Cancel and Save in the footer, a failed save stays in the drawer with its
 * message, the input is kept. The message scrolls into view and takes focus, since a long form may hide the top
 * of the drawer (#193), and goes away with the next change. Below 1280 px drawers are the side panels of design.md.
 */
import { useEffect, useId, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, Drawer, Notice, Stack } from '@wordpress/ui';
import type { ReactNode } from 'react';
import { useDiscardGuard, useLeaveWarning } from './discard';
import { errorMessage } from './format';

export function EditDrawer( {
	open,
	title,
	saveLabel,
	saveDisabled,
	dirty = false,
	values,
	onClose,
	onSave,
	children,
}: {
	open: boolean;
	title: string;
	/** Verb plus object, such as "Create item" or "Save changes" (voice.md). */
	saveLabel: string;
	/** For an incomplete form; say why next to the field. */
	saveDisabled?: boolean;
	/** The form differs from what it opened with: closing asks first, leaving the page warns (#136). */
	dirty?: boolean;
	/**
	 * The form's state (plain data): a change clears a failed save's message. Needed for selects, radios
	 * and checkboxes of `@wordpress/ui`, which fire no change event; text fields clear it without (#193).
	 */
	values?: unknown;
	onClose: () => void;
	/** Saves; a thrown error stays in the drawer, success closes it. */
	onSave: () => Promise< void >;
	children: ReactNode;
} ) {
	const [ saving, setSaving ] = useState( false );
	const guard = useDiscardGuard( open && dirty, onClose );
	useLeaveWarning( open && dirty );
	const [ error, setError ] = useState( '' );
	const formId = useId();
	const notice = useRef< HTMLDivElement >( null );
	// focus() also scrolls the message into view when the form is scrolled down.
	useEffect( () => notice.current?.focus(), [ error ] );
	// Compared as text, so a caller may pass a new object on every render.
	const signature = JSON.stringify( values );
	useEffect( () => setError( '' ), [ signature ] );
	useEffect( () => {
		if ( open ) {
			setError( '' );
		}
	}, [ open ] );

	const save = async () => {
		setSaving( true );
		setError( '' );
		try {
			await onSave();
			onClose();
		} catch ( e ) {
			setError( errorMessage( e ) );
		} finally {
			setSaving( false );
		}
	};

	return (
		<Drawer.Root
			open={ open }
			// Not while saving: the result belongs to this drawer, and a failure must stay visible.
			onOpenChange={ ( next: boolean ) =>
				! next && ! saving && guard.request()
			}
		>
			<Drawer.Popup size="medium">
				<Drawer.Header>
					<Drawer.Title>{ title }</Drawer.Title>
					<Drawer.CloseIconButton />
				</Drawer.Header>
				<Drawer.Content>
					{ /* A form, so Enter in a field saves instead of reloading the admin page. */ }
					<form
						id={ formId }
						// A typed change clears a failed save's message; `values` covers the other controls.
						onChange={ () => setError( '' ) }
						onSubmit={ ( event ) => {
							event.preventDefault();
							// The drawer is a portal: without this, a form around it would submit too.
							event.stopPropagation();
							if ( ! saveDisabled && ! saving ) {
								save();
							}
						} }
					>
						<Stack direction="column" gap="lg">
							{ error && (
								<div ref={ notice } tabIndex={ -1 }>
									<Notice.Root intent="error" role="alert">
										<Notice.Description>
											{ error }
										</Notice.Description>
									</Notice.Root>
								</div>
							) }
							{ children }
						</Stack>
					</form>
				</Drawer.Content>
				<Drawer.Footer>
					<Button
						variant="outline"
						onClick={ guard.request }
						disabled={ saving }
					>
						{ __( 'Cancel', 'wpfair-redirect' ) }
					</Button>
					<Button
						type="submit"
						form={ formId }
						loading={ saving }
						disabled={ saveDisabled || saving }
					>
						{ saveLabel }
					</Button>
				</Drawer.Footer>
			</Drawer.Popup>
			{ guard.dialog }
		</Drawer.Root>
	);
}
