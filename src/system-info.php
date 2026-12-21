<?php
/**
 * System information for support (boilerplate #115): versions, environment, the plugin's settings and its
 * own numbers as plain text, shown on the Settings tab with a Copy button, so a forum post or ticket has the
 * facts in one paste. The tab fetches it from `wpfair-redirect/v1/system-info` when it opens; no other admin
 * view builds it. Store-the-minimum applies (`.wpfair/.claude/rules/core.md`): no site address, no user
 * data, no free text from the settings, no URLs from the tables.
 *
 * WordPress has Site Health → Info with its own copy button, but a casual user does not look there, it
 * needs `view_site_health_checks`, and it knows nothing about the plugin's schema or settings. So the
 * block lives in the plugin, and the plugin's own lines also go to Site Health (`debug_information`).
 *
 * @package Wpfair\Redirect
 */

defined( 'ABSPATH' ) || exit;

/**
 * The lines, label => value. Labels and values stay English on purpose, like Site Health's copy: the
 * reader is support. Row counts of the plugin's tables are in already; a plugin adds its own facts (counts by
 * kind, a mode, an API status) through the filter `wpfair_redirect_system_info`.
 *
 * @return array<string,string>
 */
function wpfair_redirect_system_info(): array {
	global $wpdb;
	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	$plugins = get_plugins();
	$files   = (array) get_option( 'active_plugins', array() );
	if ( is_multisite() ) {
		$files = array_merge( $files, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
	}
	$active = array();
	foreach ( array_unique( $files ) as $file ) {
		if ( isset( $plugins[ $file ] ) ) {
			$active[] = $plugins[ $file ]['Name'] . ' ' . $plugins[ $file ]['Version'];
		}
	}
	$theme = wp_get_theme();

	// Rows per table of wpfair_redirect_tables(); "missing" means no migration has created it on this site,
	// "unavailable" that the database refused the lookup (its error stays out: support text, not a log).
	$tables = array();
	foreach ( wpfair_redirect_tables() as $name => $table ) {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own tables, Settings tab and Site Health only.
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		if ( '' !== $wpdb->last_error ) {
			$state = 'unavailable';
		} elseif ( ! $exists ) {
			$state = 'missing';
		} else {
			$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
			$state = '' !== $wpdb->last_error || null === $count ? 'unavailable' : (string) (int) $count;
		}
		// phpcs:enable
		$tables[] = $name . ': ' . $state;
	}

	$lines = array(
		'Plugin'         => 'wpfair Redirect ' . get_file_data( WPFAIR_REDIRECT_FILE, array( 'Version' => 'Version' ) )['Version'],
		'Schema version' => (string) get_option( 'wpfair_redirect_db_version', 0 ),
		'Table rows'     => $tables ? implode( ', ', $tables ) : 'no tables',
		'WordPress'      => get_bloginfo( 'version' ),
		'PHP'            => PHP_VERSION,
		'Multisite'      => is_multisite() ? 'yes' : 'no',
		'Language'       => get_locale(),
		'Theme'          => $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ),
		'Active plugins' => implode( ', ', $active ),
		'Settings'       => (string) wp_json_encode( wpfair_redirect_settings_for_support( wpfair_redirect_get_settings() ) ),
	);

	/**
	 * Lines of the system information on the Settings tab and in Site Health, label => value (strings).
	 * Add facts that help support; never a key, a token, an address or personal data.
	 *
	 * @param array<string,string> $lines Lines.
	 */
	$lines = (array) apply_filters( 'wpfair_redirect_system_info', $lines );
	return array_map( static fn( $value ) => is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value ), $lines );
}

/**
 * Settings as support may see them: switches, numbers and fixed choices (an `enum` in the schema, also as a
 * list) as they are; every free-text value (the paths to leave out, the prefix) only as "set" or "empty",
 * whatever its name. The roles are a list from an `enum` (#97), so they show as they are.
 *
 * @param array<string,mixed> $settings Settings.
 * @return array<string,mixed>
 */
function wpfair_redirect_settings_for_support( array $settings ): array {
	$schema = wpfair_redirect_settings_schema()['properties'];
	foreach ( $settings as $name => $value ) {
		$choices = $schema[ $name ]['enum'] ?? null;
		$items   = $schema[ $name ]['items']['enum'] ?? null;
		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || ( is_array( $choices ) && in_array( $value, $choices, true ) ) ) {
			continue;
		}
		// A list of fixed choices (roles) is no free text either.
		if ( is_array( $value ) && is_array( $items ) && ! array_diff( $value, $items ) ) {
			continue;
		}
		$settings[ $name ] = empty( $value ) ? 'empty' : 'set';
	}
	return $settings;
}

/**
 * The plugin's own lines: how much data there is and what runs in the background.
 *
 * Runs only when someone opens the Settings tab (route `wpfair-redirect/v1/system-info`) or Site Health →
 * Info, never on other admin views. The rows per table are in the line `Table rows` already; this adds one
 * `GROUP BY kind` over the redirects (`kind` has no index, so one full pass gives both numbers instead of
 * two). The scan state comes from its option, the schedule from the autoloaded cron option. No URL, no
 * referrer, no user.
 *
 * @param array<string,string> $lines Lines.
 * @return array<string,string>
 */
function wpfair_redirect_system_info_own( array $lines ): array {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, Settings tab and Site Health only.
	$kinds = array_column( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT kind, COUNT(*) AS n FROM %i GROUP BY kind', wpfair_redirect_tables()['redirects'] ), ARRAY_A ), 'n', 'kind' );
	$scan  = Wpfair\Redirect\Link_Scan::state();
	$next  = static function ( string $hook ): string {
		$time = wp_next_scheduled( $hook );
		return $time ? 'next ' . gmdate( 'Y-m-d H:i', $time ) . ' UTC' : 'off';
	};

	return $lines + array(
		'Redirects'           => (string) (int) ( $kinds['redirect'] ?? 0 ),
		'Short links'         => (string) (int) ( $kinds['short'] ?? 0 ),
		'Link scan'           => $scan['phase'] . ( $scan['finished'] ? ', finished ' . $scan['finished'] : '' ) . ', ' . $scan['scanned'] . ' scanned, ' . $scan['checked'] . ' checked',
		'Trace'               => Wpfair\Redirect\Trace::active() ? 'on' : 'off',
		'Weekly link scan'    => $next( Wpfair\Redirect\Link_Scan::EVENT ),
		'Weekly target check' => $next( Wpfair\Redirect\Target_Check::EVENT ),
		'Daily cleanup'       => $next( 'wpfair_redirect_daily' ),
	);
}
add_filter( 'wpfair_redirect_system_info', 'wpfair_redirect_system_info_own' );

/**
 * The lines as the text the Copy button puts on the clipboard.
 */
function wpfair_redirect_system_info_text(): string {
	$text = '';
	foreach ( wpfair_redirect_system_info() as $label => $value ) {
		$text .= $label . ': ' . $value . "\n";
	}
	return $text;
}

// The text for the Settings tab, fetched when the tab opens (#133), not built into every admin page:
// `get_plugins()` reads every plugin header from disk, and a plugin's own lines may count its tables.
// Only for administrators, like the Settings tab: it lists other plugins and the settings.
add_action(
	'rest_api_init',
	static function (): void {
		register_rest_route(
			'wpfair-redirect/v1',
			'/system-info',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => static fn() => rest_ensure_response( array( 'text' => wpfair_redirect_system_info_text() ) ),
				'permission_callback' => static fn() => current_user_can( 'manage_options' ),
			)
		);
	}
);

// The plugin's own lines in Tools → Site Health → Info, where many support answers start; WordPress,
// PHP, theme and plugins are in core's sections there already.
add_filter(
	'debug_information',
	static function ( array $info ): array {
		$core   = array( 'WordPress', 'PHP', 'Multisite', 'Language', 'Theme', 'Active plugins' );
		$fields = array();
		foreach ( array_diff_key( wpfair_redirect_system_info(), array_flip( $core ) ) as $label => $value ) {
			$fields[ sanitize_key( str_replace( ' ', '_', $label ) ) ] = array(
				'label' => $label,
				'value' => $value,
			);
		}
		$info['wpfair-redirect'] = array(
			'label'  => 'wpfair Redirect',
			'fields' => $fields,
		);
		return $info;
	}
);
