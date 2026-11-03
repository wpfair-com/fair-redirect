import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

/** Settings as the form edits them; the number stays a string while it is typed. */
export type Settings = { showStats: boolean; perPage: string };

/** The option as WordPress stores it (src/settings.php). */
export type StoredSettings = { show_stats: boolean; per_page: number };

export const DEFAULTS: Settings = { showStats: true, perPage: '20' };

// Same path as the preload in src/settings.php, so the first load needs no request.
const PATH = '/wp/v2/settings?_fields=fair_boilerplate_settings';

export const fromStored = ( stored: StoredSettings ): Settings => ( {
	showStats: stored.show_stats,
	perPage: String( stored.per_page ),
} );

export const toStored = ( settings: Settings ): StoredSettings => ( {
	show_stats: settings.showStats,
	per_page: Number( settings.perPage ),
} );

type Response = { fair_boilerplate_settings: StoredSettings };

/** Reads the settings from /wp/v2/settings. */
export async function loadSettings(): Promise< Settings > {
	const response = await apiFetch< Response >( { path: PATH } );
	return fromStored( response.fair_boilerplate_settings );
}

/** Stores the settings and returns what WordPress saved. */
export async function saveSettings( settings: Settings ): Promise< Settings > {
	const response = await apiFetch< Response >( {
		path: PATH,
		method: 'POST',
		data: { fair_boilerplate_settings: toStored( settings ) },
	} );
	return fromStored( response.fair_boilerplate_settings );
}

/** The message of a failed request; apiFetch rejects with the REST error object. */
export const requestError = ( error: unknown ): string =>
	( error as { message?: string } )?.message ||
	__( 'The server did not answer.', 'fair-boilerplate' );

/** Number of settings that differ between the draft and the saved state. */
export const countChanges = ( saved: Settings, draft: Settings ): number =>
	( Object.keys( draft ) as ( keyof Settings )[] ).filter(
		( key ) => draft[ key ] !== saved[ key ]
	).length;

/** Error message for "Items per page", or an empty string when the value is valid. */
export const perPageError = ( value: string ): string =>
	/^\d+$/.test( value ) && Number( value ) >= 1 && Number( value ) <= 100
		? ''
		: __( 'Enter a whole number from 1 to 100.', 'fair-boilerplate' );
