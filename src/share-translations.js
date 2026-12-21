// Printed by wpfair_redirect_share_translations() on the plugin's pages (#134): copies this plugin's
// translations into "default", which the bundled packages read. WordPress' own entries keep priority.
( ( i18n ) => {
	const own = i18n?.getLocaleData( 'wpfair-redirect' );
	if ( ! own ) {
		return;
	}
	const core = i18n.getLocaleData() || {};
	// wp-i18n always gives "default" a header with an English plural function; only a Plural-Forms string
	// from a WordPress language pack is a real one.
	const header = core[ '' ] || {};
	const corePlurals = [ 'Plural-Forms', 'plural-forms', 'plural_forms' ].some(
		( name ) => typeof header[ name ] === 'string'
	);
	i18n.setLocaleData(
		Object.fromEntries(
			Object.entries( own ).filter( ( [ key ] ) =>
				key === '' ? ! corePlurals : ! ( key in core )
			)
		)
	);
} )( window.wp?.i18n );
