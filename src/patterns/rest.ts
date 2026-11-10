/**
 * Helpers for REST lists and long jobs (backports from Fair Redirect, #104): every row of a list route,
 * a job in batches with progress, and a file the browser saves.
 */
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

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
		const batch = await apiFetch< T[] >( {
			path: `${ path }${ glue }per_page=${ perPage }&page=${ page }`,
		} );
		rows.push( ...batch );
		if ( batch.length < perPage ) {
			return rows;
		}
	}
	throw new Error(
		__(
			'The list is too long to load at once. Filter it and try again.',
			'fair-redirect'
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
				__( 'The job did not move on. Try again.', 'fair-redirect' )
			);
		}
		offset = batch.next;
	}
	throw new Error(
		__( 'The job did not finish. Try again.', 'fair-redirect' )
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
