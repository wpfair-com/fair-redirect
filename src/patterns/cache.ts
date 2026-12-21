/**
 * Data of a tab that survives switching tabs (backport from wpfair Redirect, #104): PluginPage mounts only the
 * active tab, so without this every switch would show the skeleton again. Cached data shows at once and is
 * refreshed quietly; the skeleton appears only on the first load.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { errorMessage } from './format';

const store = new Map< string, unknown >();

/** Forgets every cached value; for tests, and after a change that makes all of them stale. */
export const clearCache = (): void => store.clear();

/**
 * Loads data once per key and keeps it for the page's lifetime.
 *
 * @param key    Cache key, for example the route path with its query.
 * @param loader Loads the data; a thrown error shows as `error`.
 * @param deps   Values that reload the data when they change.
 */
export function useCached< T >(
	key: string,
	loader: () => Promise< T >,
	deps: unknown[] = []
) {
	const [ data, setDataState ] = useState< T | undefined >(
		() => store.get( key ) as T | undefined
	);
	const [ error, setError ] = useState( '' );
	const [ loading, setLoading ] = useState( ! store.has( key ) );
	const loaderRef = useRef( loader );
	loaderRef.current = loader;
	// Only the newest request may write: a slower one for another key, or one that started before a save
	// through setData, would show stale rows.
	const latest = useRef( 0 );

	/** Changes the data, for example after a save, so the cache and the page agree. */
	const setData = useCallback(
		( next: T | ( ( current: T | undefined ) => T ) ) => {
			latest.current++;
			// The data is known now: a load it overtook must not leave the skeleton or its error behind.
			setLoading( false );
			setError( '' );
			setDataState( ( current ) => {
				const value =
					typeof next === 'function'
						? ( next as ( c: T | undefined ) => T )( current )
						: next;
				store.set( key, value );
				return value;
			} );
		},
		[ key ]
	);

	const reload = useCallback( () => {
		const request = ++latest.current;
		setError( '' );
		if ( ! store.has( key ) ) {
			setLoading( true );
		}
		return loaderRef.current().then(
			( value ) => {
				if ( request !== latest.current ) {
					return;
				}
				store.set( key, value );
				setDataState( value );
				setLoading( false );
			},
			( e: unknown ) => {
				if ( request !== latest.current ) {
					return;
				}
				setError( errorMessage( e ) );
				setLoading( false );
			}
		);
	}, [ key ] );

	useEffect( () => {
		setDataState( store.get( key ) as T | undefined );
		setLoading( ! store.has( key ) );
		reload();
		// A load still running when the tab closes or the key changes must not write into the shared cache
		// later, over a save made since (#207).
		return () => {
			// eslint-disable-next-line react-hooks/exhaustive-deps -- a counter, not a DOM node: its newest value is meant.
			latest.current++;
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps -- deps are the caller's.
	}, [ key, ...deps ] );

	return { data, setData, error, loading, reload };
}
