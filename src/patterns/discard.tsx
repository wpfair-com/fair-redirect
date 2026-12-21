/**
 * Unsaved changes (#136, from wpfair Redirect): a drawer or form with changes asks before it drops them, and
 * the browser warns before the page is left. Without changes nothing asks.
 */
import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { ConfirmDialog } from './confirm';

/**
 * Asks "Discard changes?" before `close` runs while `dirty`. Call `request` wherever the drawer would
 * close (Escape, the X, a click outside, Cancel) and render `dialog` next to it.
 *
 * @param dirty Whether there are unsaved changes.
 * @param close Closes without saving.
 */
export function useDiscardGuard( dirty: boolean, close: () => void ) {
	const [ asking, setAsking ] = useState( false );
	return {
		request: () => ( dirty ? setAsking( true ) : close() ),
		dialog: (
			<ConfirmDialog
				open={ asking }
				onOpenChange={ setAsking }
				title={ __( 'Discard changes?', 'wpfair-redirect' ) }
				description={ __(
					'Your changes are not saved and will be lost.',
					'wpfair-redirect'
				) }
				confirmLabel={ __( 'Discard changes', 'wpfair-redirect' ) }
				cancelLabel={ __( 'Keep editing', 'wpfair-redirect' ) }
				irreversible
				onConfirm={ () => {
					setAsking( false );
					close();
				} }
			/>
		),
	};
}

/**
 * The browser's own warning before the page is left (reload, another admin page, closing the tab) while
 * `dirty`. Browsers show their own text; the page cannot change it.
 *
 * @param dirty Whether there are unsaved changes.
 */
export function useLeaveWarning( dirty: boolean ): void {
	useEffect( () => {
		if ( ! dirty ) {
			return;
		}
		const warn = ( event: BeforeUnloadEvent ) => {
			event.preventDefault();
			// Older browsers need a return value to show the warning.
			event.returnValue = '';
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ dirty ] );
}
