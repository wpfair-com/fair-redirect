/**
 * What `pnpm dist` copies, builds and refuses to ship (#12). No file access here, so it stays testable;
 * bin/dist.mts does the work.
 */

/** Local-only pages: IDs ending in `-dev`, shown by wpfair_redirect_menu_pages() on local sites only. */
export const isDevPage = ( page: string ) => page.endsWith( '-dev' );

/**
 * Files to copy for the release build and the pages to build: everything except the rules and the routes
 * of local-only pages. `routePage` returns route.page of a routes/<name>/package.json.
 */
export function planRelease(
	files: string[],
	pages: string[],
	routePage: ( file: string ) => string | undefined
) {
	const devRoutes = files
		.filter( ( file ) => /^routes\/[^/]+\/package\.json$/.test( file ) )
		.filter( ( file ) => isDevPage( routePage( file ) ?? '' ) )
		.map( ( file ) => file.split( '/' )[ 1 ] );
	return {
		devRoutes,
		pages: pages.filter( ( page ) => ! isDevPage( page ) ),
		copy: files.filter(
			( file ) =>
				! /^\.(wpfair|claude)(\/|$)/.test( file ) &&
				! devRoutes.some( ( route ) =>
					file.startsWith( `routes/${ route }/` )
				)
		),
	};
}

/**
 * Paths in the ZIP folder that must not ship: source, tests, anything of a local-only page and every hidden
 * file or folder (the rules, `.env`, caches of agent tools; Plugin Check rejects hidden files).
 */
export function forbidden( shipped: string[], devRoutes: string[] ): string[] {
	return shipped.filter(
		( file ) =>
			/^(docs|tests|bin|node_modules|routes)(\/|$)|\.(tsx?|scss)$|(^|\/)\./.test(
				file
			) ||
			/^build\/pages\/[^/]+-dev(\/|$)/.test( file ) ||
			devRoutes.some( ( route ) =>
				file.startsWith( `build/routes/${ route }/` )
			)
	);
}
