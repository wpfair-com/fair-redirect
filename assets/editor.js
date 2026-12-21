/**
 * Block editor: shows the notices of wpfair Redirect (automatic redirect created, with Remove redirect) after a
 * save, and once when the editor opens, so a notice left by Remove redirect, which reloads the editor,
 * shows too. Plain script without a build step; the texts and links come translated from the REST route.
 *
 * @param {Object} wp The WordPress globals.
 */
( function ( wp ) {
	const { subscribe, select, dispatch } = wp.data;
	let saving = false;
	let opened = false;

	const show = function () {
		wp.apiFetch( { path: '/wpfair-redirect/v1/notices', method: 'POST' } )
			.then( function ( notices ) {
				notices.forEach( function ( notice ) {
					dispatch( 'core/notices' ).createNotice(
						'info',
						notice.message,
						{
							isDismissible: true,
							actions: notice.actions.map( function ( action ) {
								return {
									label: action.label,
									url: action.url,
								};
							} ),
						}
					);
				} );
			} )
			.catch( function () {} );
	};

	subscribe( function () {
		const editor = select( 'core/editor' );
		if ( ! editor ) {
			return;
		}
		if ( ! opened ) {
			opened = true;
			show();
		}
		const now = editor.isSavingPost() && ! editor.isAutosavingPost();
		if ( saving && ! now ) {
			show();
		}
		saving = now;
	} );
} )( window.wp );
