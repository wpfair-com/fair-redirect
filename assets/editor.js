/**
 * Block editor: after a save, shows the notices of Fair Redirect (automatic redirect created, with Remove redirect).
 * Plain script without a build step; the texts and links come translated from the REST route.
 *
 * @param {Object} wp The WordPress globals.
 */
( function ( wp ) {
	const { subscribe, select, dispatch } = wp.data;
	let saving = false;

	subscribe( function () {
		const editor = select( 'core/editor' );
		if ( ! editor ) {
			return;
		}
		const now = editor.isSavingPost() && ! editor.isAutosavingPost();
		if ( saving && ! now ) {
			wp.apiFetch( { path: '/fair-redirect/v1/notices', method: 'POST' } )
				.then( function ( notices ) {
					notices.forEach( function ( notice ) {
						dispatch( 'core/notices' ).createNotice(
							'info',
							notice.message,
							{
								isDismissible: true,
								actions: notice.actions.map(
									function ( action ) {
										return {
											label: action.label,
											url: action.url,
										};
									}
								),
							}
						);
					} );
				} )
				.catch( function () {} );
		}
		saving = now;
	} );
} )( window.wp );
