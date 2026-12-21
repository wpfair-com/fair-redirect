import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';

/** The option as WordPress stores it (src/settings.php). */
export type StoredSettings = {
	status_code: number;
	ignore_case: boolean;
	ignore_slash: boolean;
	query_mode: 'pass' | 'ignore' | 'exact';
	auto_posts: boolean;
	auto_terms: boolean;
	trash_notice: boolean;
	log_404: boolean;
	log_referrer: boolean;
	log_agent: boolean;
	log_bots: boolean;
	log_days: number;
	log_max: number;
	log_ignore: string;
	stats: boolean;
	stats_days: number;
	short_prefix: string;
	short_code: number;
	short_nofollow: boolean;
	short_sponsored: boolean;
	country_source: string;
	check_targets: boolean;
	check_links: boolean;
	check_external: boolean;
	roles: string[];
	delete_data: boolean;
};

/** Number fields stay strings while they are typed. */
const NUMBERS = [ 'log_days', 'log_max', 'stats_days' ] as const;
type NumberKey = ( typeof NUMBERS )[ number ];

export type Settings = Omit< StoredSettings, NumberKey > &
	Record< NumberKey, string >;

export const DEFAULTS: Settings = {
	status_code: 301,
	ignore_case: true,
	ignore_slash: true,
	query_mode: 'pass',
	auto_posts: true,
	auto_terms: true,
	trash_notice: true,
	log_404: true,
	log_referrer: true,
	log_agent: false,
	log_bots: false,
	log_days: '30',
	log_max: '10000',
	log_ignore: '',
	stats: true,
	stats_days: '365',
	short_prefix: 'go',
	short_code: 307,
	short_nofollow: true,
	short_sponsored: true,
	country_source: 'none',
	check_targets: false,
	check_links: false,
	check_external: false,
	// Roles besides administrators (src/settings.php, #97).
	roles: [],
	delete_data: false,
};

// Same path as the preload in src/settings.php, so the first load needs no request.
const PATH = '/wp/v2/settings?_fields=wpfair_redirect_settings';

export const fromStored = ( stored: StoredSettings ): Settings => ( {
	...stored,
	log_days: String( stored.log_days ),
	log_max: String( stored.log_max ),
	stats_days: String( stored.stats_days ),
} );

export const toStored = ( settings: Settings ): StoredSettings => ( {
	...settings,
	log_days: Number( settings.log_days ),
	log_max: Number( settings.log_max ),
	stats_days: Number( settings.stats_days ),
} );

type Response = { wpfair_redirect_settings: StoredSettings };

/**
 * Reads the settings from /wp/v2/settings. A user the page says may not read them gets the 403 that
 * `isForbidden` knows without a request, so the console stays free of a failed request on every page
 * load (wpfair-com/boilerplate#194).
 */
export async function loadSettings(): Promise< Settings > {
	if ( pageData().can_read_settings === false ) {
		throw { data: { status: 403 } };
	}
	const response = await apiFetch< Response >( { path: PATH } );
	return fromStored( response.wpfair_redirect_settings );
}

/**
 * Whether a request failed because the user may not do it. /wp/v2/settings needs manage_options, the page
 * only `wpfair_redirect_manage`; such users get no Settings tab.
 *
 * @param error Error thrown by apiFetch.
 */
export const isForbidden = ( error: unknown ): boolean =>
	[ 401, 403 ].includes(
		( error as { data?: { status?: number } } )?.data?.status ?? 0
	);

/** The data src/settings.php embeds in the page as script module data. */
function pageData(): {
	settings?: Partial< StoredSettings >;
	can_read_settings?: boolean;
	roles?: { value: string; label: string }[];
} {
	const container = document.querySelector(
		'script[id="wp-script-module-data-wpfair-redirect-wp-admin"]'
	);
	if ( container instanceof HTMLScriptElement ) {
		try {
			return JSON.parse( container.text );
		} catch {}
	}
	return {};
}

/** Roles the Settings tab offers for the capability (src/settings.php), without administrators (#97). */
export const assignableRoles = (): { value: string; label: string }[] =>
	pageData().roles ?? [];

/**
 * The display settings the page embeds for users who may open it but not read /wp/v2/settings
 * (`wpfair_redirect_page_settings()`), on top of the defaults (#97).
 */
export const pageSettings = (): Settings =>
	fromStored( { ...toStored( DEFAULTS ), ...pageData().settings } );

/**
 * The settings as far as the user may read them: all of them with manage_options, the display settings
 * of the page otherwise (#97).
 */
export const loadDisplaySettings = (): Promise< Settings > =>
	loadSettings().catch( ( error ) => {
		if ( isForbidden( error ) ) {
			return pageSettings();
		}
		throw error;
	} );

/** Stores the settings and returns what WordPress saved. */
export async function saveSettings( settings: Settings ): Promise< Settings > {
	const response = await apiFetch< Response >( {
		path: PATH,
		method: 'POST',
		data: { wpfair_redirect_settings: toStored( settings ) },
	} );
	return fromStored( response.wpfair_redirect_settings );
}

/** Why the server refuses a short link prefix (a protected path, a page), or an empty string (#179). */
export async function checkPrefix( prefix: string ): Promise< string > {
	const response = await apiFetch< { message: string } >( {
		path: `/wpfair-redirect/v1/settings/prefix?prefix=${ encodeURIComponent(
			prefix
		) }`,
	} );
	return response.message;
}

/** Number of settings that differ between the draft and the saved state. */
export const countChanges = ( saved: Settings, draft: Settings ): number =>
	( Object.keys( draft ) as ( keyof Settings )[] ).filter(
		( key ) =>
			JSON.stringify( draft[ key ] ) !== JSON.stringify( saved[ key ] )
	).length;

const RANGES: Record< NumberKey, [ number, number ] > = {
	log_days: [ 1, 3650 ],
	log_max: [ 100, 1000000 ],
	stats_days: [ 1, 3650 ],
};

/** Error message for a number field, or an empty string when the value is valid. */
export const numberError = ( key: NumberKey, value: string ): string => {
	const [ min, max ] = RANGES[ key ];
	return /^\d+$/.test( value ) &&
		Number( value ) >= min &&
		Number( value ) <= max
		? ''
		: sprintf(
				/* translators: 1: minimum, 2: maximum */
				__(
					'Enter a whole number from %1$d to %2$d.',
					'wpfair-redirect'
				),
				min,
				max
			);
};

/** Error message for the short link prefix, or an empty string. */
export const prefixError = ( value: string ): string =>
	/^[a-z0-9][a-z0-9_-]{0,39}$/.test( value )
		? ''
		: __(
				'Use lowercase letters, digits, hyphens and underscores, starting with a letter or digit.',
				'wpfair-redirect'
			);

/**
 * Labels of the settings that can have an error, in the order the Settings tab shows them; the save bar names
 * the first one with an error.
 */
export const errorLabels = (): Record<
	NumberKey | 'short_prefix',
	string
> => ( {
	log_days: __( 'Keep entries for (days)', 'wpfair-redirect' ),
	log_max: __( 'Entries at most', 'wpfair-redirect' ),
	short_prefix: __( 'Prefix', 'wpfair-redirect' ),
	stats_days: __( 'Keep statistics for (days)', 'wpfair-redirect' ),
} );

/** Every validation error of the form, keyed by setting. */
export const formErrors = (
	draft: Settings
): Partial< Record< keyof Settings, string > > => {
	const errors: Partial< Record< keyof Settings, string > > = {};
	for ( const key of NUMBERS ) {
		const error = numberError( key, draft[ key ] );
		if ( error ) {
			errors[ key ] = error;
		}
	}
	const prefix = prefixError( draft.short_prefix );
	if ( prefix ) {
		errors.short_prefix = prefix;
	}
	return errors;
};
