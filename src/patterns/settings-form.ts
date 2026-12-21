/**
 * State of a settings tab (backport from wpfair Redirect, #104): load, draft, number of unsaved changes, save
 * with the success snackbar, discard, and the fallback for users who may open the page but not read the
 * settings. The Settings tab of the boilerplate (routes/main/stage.tsx) uses it; SaveBar shows its result.
 */
import { useDispatch } from '@wordpress/data';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';
import { useLeaveWarning } from './discard';
import { errorMessage } from './format';

/** Number of settings that differ between two states; lists compare by content. */
export const countChanges = < T extends object >(
	saved: T,
	draft: T
): number =>
	( Object.keys( draft ) as ( keyof T )[] ).filter(
		( key ) =>
			JSON.stringify( draft[ key ] ) !== JSON.stringify( saved[ key ] )
	).length;

export function useSettingsForm< T extends object >( {
	initial,
	load,
	save,
	isInvalid = () => false,
	fallback,
}: {
	/** Defaults, shown until the settings are loaded. */
	initial: T;
	load: () => Promise< T >;
	/** Stores the draft and returns what was stored. */
	save: ( draft: T ) => Promise< T >;
	/** Blocks saving while the draft has an error the form shows next to its field. */
	isInvalid?: ( draft: T ) => boolean;
	/**
	 * A failed load that is no error for the page, such as a user without the right to read the
	 * settings: the values to show instead, or undefined for the error state.
	 */
	fallback?: ( error: unknown ) => T | undefined;
} ) {
	const [ state, setState ] = useState< 'loading' | 'ready' | 'error' >(
		'loading'
	);
	const [ saved, setSaved ] = useState( initial );
	const [ draft, setDraft ] = useState( initial );
	const [ saving, setSaving ] = useState( false );
	const [ saveError, setSaveError ] = useState( '' );
	const [ fellBack, setFellBack ] = useState( false );
	const { createSuccessNotice } = useDispatch( noticesStore );
	const calls = useRef( { load, fallback } );
	calls.current = { load, fallback };

	const reload = useCallback( () => {
		setState( 'loading' );
		calls.current.load().then(
			( settings ) => {
				setSaved( settings );
				setDraft( settings );
				setState( 'ready' );
			},
			( error ) => {
				const shown = calls.current.fallback?.( error );
				if ( shown === undefined ) {
					setState( 'error' );
					return;
				}
				setSaved( shown );
				setDraft( shown );
				setFellBack( true );
				setState( 'ready' );
			}
		);
	}, [] );
	useEffect( reload, [ reload ] );

	const submit = async () => {
		// Save and "Try again" follow the same rule: nothing invalid leaves the form.
		if ( isInvalid( draft ) ) {
			return;
		}
		const sent = draft;
		setSaving( true );
		setSaveError( '' );
		try {
			const stored = await save( sent );
			setSaved( stored );
			// Keep what the user typed while the request ran.
			setDraft( ( current ) => ( current === sent ? stored : current ) );
			createSuccessNotice( __( 'Settings saved.', 'wpfair-redirect' ), {
				type: 'snackbar',
			} );
		} catch ( error ) {
			setSaveError( errorMessage( error ) );
		} finally {
			setSaving( false );
		}
	};

	// Leaving the page with unsaved settings asks first (#136).
	useLeaveWarning( countChanges( saved, draft ) > 0 );

	return {
		state,
		saved,
		draft,
		/** Changes some settings of the draft. */
		set: ( patch: Partial< T > ) =>
			setDraft( ( current ) => ( { ...current, ...patch } ) ),
		changes: countChanges( saved, draft ),
		saving,
		saveError,
		save: submit,
		discard: () => {
			setDraft( saved );
			setSaveError( '' );
		},
		reload,
		/** True when `fallback` supplied the values: the user may not read the settings. */
		fellBack,
	};
}
