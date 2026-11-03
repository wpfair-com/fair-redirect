/**
 * Data of a tab that survives switching tabs: PluginPage mounts only the active tab, so without this every
 * switch would show the skeleton again. Cached data shows at once and is refreshed quietly; the skeleton
 * appears only on the first load.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { message } from './api';

const store = new Map< string, unknown >();

/** Forgets every cached value; for tests. */
export const clearCache = () => store.clear();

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

	const setData = useCallback(
		( next: T | ( ( current: T | undefined ) => T ) ) => {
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
		setError( '' );
		if ( ! store.has( key ) ) {
			setLoading( true );
		}
		return loaderRef.current().then(
			( value ) => {
				setData( value );
				setLoading( false );
			},
			( e: unknown ) => {
				setError( message( e ) );
				setLoading( false );
			}
		);
	}, [ key, setData ] );

	useEffect( () => {
		setDataState( store.get( key ) as T | undefined );
		setLoading( ! store.has( key ) );
		reload();
		// eslint-disable-next-line react-hooks/exhaustive-deps -- deps are the caller's.
	}, [ key, ...deps ] );

	return { data, setData, error, loading, reload };
}
