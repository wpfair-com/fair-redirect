/**
 * Search of posts and pages by title, shared by the redirect editor (target "Post or page") and the
 * "Redirect this URL" drawer (#113). Asks from two letters on, a quarter second after the last key.
 */
import { useEffect, useState } from '@wordpress/element';
import { api } from './api';

export type PostResult = { id: number; title: string; url: string };

/** The posts found and whether an answer is still to come, so "nothing found" waits for it. */
export function usePostSearch( search: string ): {
	results: PostResult[];
	pending: boolean;
} {
	const [ results, setResults ] = useState< PostResult[] >( [] );
	const [ pending, setPending ] = useState( false );
	useEffect( () => {
		if ( search.trim().length < 2 ) {
			setResults( [] );
			setPending( false );
			return;
		}
		setPending( true );
		let current = true;
		const done = ( found: PostResult[] ) => {
			if ( current ) {
				setResults( found );
				setPending( false );
			}
		};
		const timer = setTimeout( () => {
			api.searchPosts( search ).then( done, () => done( [] ) );
		}, 250 );
		return () => {
			current = false;
			clearTimeout( timer );
		};
	}, [ search ] );
	return { results, pending };
}
