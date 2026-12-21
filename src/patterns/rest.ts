/**
 * Helpers for REST lists and long jobs (backports from wpfair Redirect, #104): every row of a list route,
 * a job in batches with progress, and a file the browser saves.
 */
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

/**
 * One page as the raw response, for its X-WP-TotalPages header. With `parse: false` apiFetch throws the raw
 * response of an error and skips its nonce refresh, so this reads the REST error from it and, after an
 * expired nonce, lets a parsed request refresh the nonce and asks once more.
 *
 * @param path  Route with query and page arguments.
 * @param retry Whether an expired nonce may be refreshed.
 */
async function fetchPage( path: string, retry = true ): Promise< Response > {
	try {
		return await apiFetch< Response, false >( { path, parse: false } );
	} catch ( error ) {
		const rest =
			error instanceof Response
				? await error.json().catch( () => error )
				: error;
		if ( retry && rest?.code === 'rest_cookie_invalid_nonce' ) {
			await apiFetch( { path } );
			return fetchPage( path, false );
		}
		throw rest;
	}
}

/**
 * Every row of a list route, page by page (`per_page` up to the route's maximum, 100 for core-style
 * collection params). A route that caps `per_page` below `perPage` returns a short first page, and the
 * list ends there: pass the route's maximum.
 * shortcut: loads the whole list into the browser for ListView; fine for tens of thousands of rows,
 * server-side paging through DataViews once a site has more.
 *
 * @param path    Route with query, without page arguments.
 * @param perPage Rows per request.
 */
export async function loadAll< T >(
	path: string,
	perPage = 100
): Promise< T[] > {
	const rows: T[] = [];
	const glue = path.includes( '?' ) ? '&' : '?';
	// The cap stops a route that ignores `page` from looping for ever; reaching it is an error, not a short list.
	for ( let page = 1; page <= 1000; page++ ) {
		const response = await fetchPage(
			`${ path }${ glue }per_page=${ perPage }&page=${ page }`
		);
		const batch: T[] = await response.json();
		rows.push( ...batch );
		// Core routes answer a page past the last one with an error, not an empty list: stop at the last page
		// they name. Routes without the header end on a short page.
		const pages = response.headers.get( 'X-WP-TotalPages' );
		if (
			batch.length < perPage ||
			( pages !== null && page >= Number( pages ) )
		) {
			return rows;
		}
	}
	throw new Error(
		__(
			'The list is too long to load at once. Filter it and try again.',
			'wpfair-redirect'
		)
	);
}

/** What one batch of a long job returns: where the next one starts and whether the job is done. */
export type Batch = { next: number; done: boolean };

/**
 * Runs a job in batches (an import, a scan) until a batch says it is done, and reports each one, so the
 * page can show progress and no single request runs into a time limit. `next` must be greater than the
 * offset a batch got; a job that deletes as it goes keeps a cursor (the last ID) as its offset instead of
 * counting from 0.
 *
 * @param run        One batch from an offset; a thrown error stops the job.
 * @param onProgress Called after every batch with it and the batches so far.
 * @param maxBatches Safety cap for a job that never says done.
 *
 * @return Every batch, in order; throws when the job does not finish within the cap or does not move on.
 */
export async function runBatches< R extends Batch >(
	run: ( offset: number ) => Promise< R >,
	onProgress: ( batch: R, all: R[] ) => void = () => {},
	maxBatches = 1000
): Promise< R[] > {
	const all: R[] = [];
	let offset = 0;
	for ( let i = 0; i < maxBatches; i++ ) {
		const batch = await run( offset );
		all.push( batch );
		// A new array each time, so a caller that stores it in state re-renders.
		onProgress( batch, [ ...all ] );
		if ( batch.done ) {
			return all;
		}
		// A batch that does not move on would run the same work again.
		if ( batch.next <= offset ) {
			throw new Error(
				__( 'The job did not move on. Try again.', 'wpfair-redirect' )
			);
		}
		offset = batch.next;
	}
	throw new Error(
		__( 'The job did not finish. Try again.', 'wpfair-redirect' )
	);
}

/** Saves a text file or a Blob in the browser, for exports. */
export function download(
	filename: string,
	type: string,
	content: string | Blob
): void {
	const url = URL.createObjectURL(
		content instanceof Blob ? content : new Blob( [ content ], { type } )
	);
	const link = document.createElement( 'a' );
	link.href = url;
	link.download = filename;
	document.body.appendChild( link );
	link.click();
	link.remove();
	// Some browsers abort a download whose URL is freed in the same tick.
	setTimeout( () => URL.revokeObjectURL( url ), 1000 );
}
