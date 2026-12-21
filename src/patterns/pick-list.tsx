/**
 * Pick list (backport from wpfair Redirect, #141): one search field with one compact list for choosing a
 * post or page as a target. Without a search it lists the caller's suggestions (each with an optional
 * badge, such as "92 % similar"); typing searches all posts and pages. Not one button per suggestion.
 */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';
import type { ReactNode } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, InputControl, Text, VisuallyHidden } from '@wordpress/ui';
import { errorMessage } from './format';
import { ErrorNotice, SkeletonBlock } from './states';
import './pick-list.scss';

export type PickItem = {
	id: number;
	title: string;
	url: string;
	/** Shown on the right, for example how well a suggestion fits. */
	badge?: ReactNode;
};

/**
 * Search of posts and pages by title, from two letters on and a quarter second after the last key.
 * `pending` says an answer is still to come, so "nothing found" waits for it; `error` is the message
 * of a failed search (empty otherwise), and `retry` sends the same search again.
 *
 * @param search What the user typed.
 */
export function usePostSearch( search: string ): {
	results: PickItem[];
	pending: boolean;
	searching: boolean;
	error: string;
	retry: () => void;
} {
	const [ results, setResults ] = useState< PickItem[] >( [] );
	const [ pending, setPending ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ attempt, setAttempt ] = useState( 0 );
	const searching = search.trim().length >= 2;
	useEffect( () => {
		setError( '' );
		if ( ! searching ) {
			setResults( [] );
			setPending( false );
			return;
		}
		setPending( true );
		let current = true;
		const done = ( found: PickItem[], failed = '' ) => {
			if ( current ) {
				setResults( found );
				setError( failed );
				setPending( false );
			}
		};
		const timer = setTimeout( () => {
			apiFetch< PickItem[] >( {
				path: `/wp/v2/search?type=post&per_page=10&_fields=id,title,url&search=${ encodeURIComponent(
					search
				) }`,
			} ).then(
				// The route sends titles with HTML entities (It&#8217;s); the list shows them as text.
				( found ) =>
					done(
						found.map( ( item ) => ( {
							...item,
							title:
								new DOMParser().parseFromString(
									item.title,
									'text/html'
								).documentElement.textContent ?? '',
						} ) )
					),
				( failure ) => done( [], errorMessage( failure ) )
			);
		}, 250 );
		return () => {
			current = false;
			clearTimeout( timer );
		};
	}, [ search, searching, attempt ] );
	return {
		results,
		pending,
		searching,
		error,
		retry: () => setAttempt( ( n ) => n + 1 ),
	};
}

/** Path of a URL of this site, shorter to read than the full URL. */
const pathOf = ( url: string ): string => {
	try {
		const parsed = new URL( url );
		return parsed.pathname + parsed.search;
	} catch {
		return url;
	}
};

/**
 * The search field and the list. The whole row is the button; the chosen item is marked with
 * `aria-pressed`. One live region says how many were found, or why the list is empty. Give it a `key`
 * to start empty again, for example when the drawer opens for another item.
 *
 * @param props
 * @param props.picked        ID of the chosen item, 0 for none.
 * @param props.onPick        Called with the chosen item.
 * @param props.suggestions   Listed without a search; null while they load.
 * @param props.noSuggestions Why the list is empty without a search, once the suggestions are there.
 * @param props.description   Help below the field.
 */
export function PickList( {
	picked,
	onPick,
	suggestions = [],
	noSuggestions,
	description,
}: {
	picked: number;
	onPick: ( item: PickItem ) => void;
	suggestions?: PickItem[] | null;
	noSuggestions?: string;
	description?: string;
} ) {
	const [ search, setSearch ] = useState( '' );
	const { results, pending, searching, error, retry } =
		usePostSearch( search );
	// While a search runs, the answers of the last one are not offered as choices.
	const loading = searching ? pending : suggestions === null;
	let list = suggestions ?? [];
	if ( searching ) {
		list = pending ? [] : results;
	}

	let empty = '';
	if ( searching && ! pending && ! error && ! results.length ) {
		empty = __( 'No post or page matches the search.', 'wpfair-redirect' );
	} else if ( ! searching && suggestions?.length === 0 && noSuggestions ) {
		empty = noSuggestions;
	}

	return (
		<div className="fair-pick-field">
			<InputControl
				label={ __( 'Search posts and pages', 'wpfair-redirect' ) }
				description={ description }
				value={ search }
				onValueChange={ setSearch }
			/>
			{ loading && <SkeletonBlock rows={ 3 } /> }
			{ searching && ! pending && error && (
				<div role="alert">
					<ErrorNotice
						title={ __(
							'Posts and pages could not be searched.',
							'wpfair-redirect'
						) }
						message={ error }
						onRetry={ retry }
					/>
				</div>
			) }
			<div role="status">
				{ searching && ! pending && results.length > 0 && (
					<VisuallyHidden>
						{ sprintf(
							/* translators: %d: number of posts and pages found */
							_n(
								'%d post or page found.',
								'%d posts and pages found.',
								results.length,
								'wpfair-redirect'
							),
							results.length
						) }
					</VisuallyHidden>
				) }
				{ empty && (
					<Text variant="body-sm" className="fair-muted">
						{ empty }
					</Text>
				) }
			</div>
			{ list.length > 0 && (
				<ul className="fair-pick-list">
					{ list.map( ( item ) => (
						<li key={ item.id }>
							<Button
								variant="unstyled"
								className="fair-pick"
								aria-pressed={ item.id === picked }
								onClick={ () => onPick( item ) }
							>
								<span className="fair-pick__text">
									<span className="fair-pick__title">
										{ item.title ||
											__(
												'(no title)',
												'wpfair-redirect'
											) }
									</span>
									<span className="fair-pick__url fair-code">
										{ pathOf( item.url ) }
									</span>
								</span>
								{ item.badge }
							</Button>
						</li>
					) ) }
				</ul>
			) }
		</div>
	);
}
