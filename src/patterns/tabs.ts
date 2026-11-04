/** Tab ID from the `tab` query parameter, or the first tab when it is missing or unknown. */
export const readTab = ( search: string, ids: string[] ): string => {
	const id = new URLSearchParams( search ).get( 'tab' );
	return id && ids.includes( id ) ? id : ids[ 0 ];
};

/**
 * Marks the admin submenu entry of the active tab as current after a tab change without reload.
 * Entries link to `…&tab=<id>`; the entry without `tab` is the first tab. Tabs without an entry change nothing.
 */
export const markSubmenu = ( id: string, firstId: string ): void => {
	const page = new URLSearchParams( window.location.search ).get( 'page' );
	const links = [
		...document.querySelectorAll< HTMLAnchorElement >(
			'#adminmenu .wp-submenu a'
		),
	]
		.map( ( link ) => ( {
			link,
			params: new URL( link.href ).searchParams,
		} ) )
		.filter( ( { params } ) => params.get( 'page' ) === page );
	const isActive = ( params: URLSearchParams ) =>
		( params.get( 'tab' ) ?? firstId ) === id;
	if ( ! links.some( ( { params } ) => isActive( params ) ) ) {
		return;
	}
	for ( const { link, params } of links ) {
		const active = isActive( params );
		link.classList.toggle( 'current', active );
		link.parentElement?.classList.toggle( 'current', active );
		if ( active ) {
			link.setAttribute( 'aria-current', 'page' );
		} else {
			link.removeAttribute( 'aria-current' );
		}
	}
};

/**
 * The browser title with the active tab's label in front. WordPress titles an admin page
 * "<menu entry> ‹ <site> — WordPress"; the part before the first " ‹ " becomes the label. A title without
 * that separator (a translation that writes it differently) stays as it is.
 */
export const tabTitle = ( title: string, label: string ): string => {
	const at = title.indexOf( ' ‹ ' );
	return at < 0 ? title : label + title.slice( at );
};
