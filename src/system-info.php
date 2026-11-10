<?php
/**
 * System information for support (boilerplate #115): versions, environment, the plugin's settings and its
 * own numbers as plain text, shown on the Settings tab with a Copy button, so a forum post or ticket has the
 * facts in one paste. Store-the-minimum applies (`.wpfair/.claude/rules/core.md`): no site address, no user
 * data, no free text from the settings, no URLs from the tables.
 *
 * WordPress has Site Health → Info with its own copy button, but a casual user does not look there, it
 * needs `view_site_health_checks`, and it knows nothing about the plugin's schema or settings. So the
 * block lives in the plugin, and the plugin's own lines also go to Site Health (`debug_information`).
 *
 * @package Fair\Redirect
 */

defined( 'ABSPATH' ) || exit;

/**
 * The lines, label => value. Labels and values stay English on purpose, like Site Health's copy: the
 * reader is support. Other code adds its own facts through the filter `fair_redirect_system_info`.
 *
 * @return array<string,string>
 */
function fair_redirect_system_info(): array {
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

	$lines = array(
		'Plugin'         => 'Fair Redirect ' . get_file_data( FAIR_REDIRECT_FILE, array( 'Version' => 'Version' ) )['Version'],
		'Schema version' => (string) get_option( 'fair_redirect_db_version', 0 ),
		'WordPress'      => get_bloginfo( 'version' ),
		'PHP'            => PHP_VERSION,
		'Multisite'      => is_multisite() ? 'yes' : 'no',
		'Language'       => get_locale(),
		'Theme'          => $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ),
		'Active plugins' => implode( ', ', $active ),
		'Settings'       => (string) wp_json_encode( fair_redirect_settings_for_support( fair_redirect_get_settings() ) ),
	);

	/**
	 * Lines of the system information on the Settings tab and in Site Health, label => value (strings).
	 * Add facts that help support; never a key, a token, an address or personal data.
	 *
	 * @param array<string,string> $lines Lines.
	 */
	$lines = (array) apply_filters( 'fair_redirect_system_info', $lines );
	return array_map( static fn( $value ) => is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value ), $lines );
}

/**
 * Settings as support may see them: switches, numbers and fixed choices (an `enum` in the schema, also as a
 * list) as they are; every free-text value (the paths to leave out, the prefix) only as "set" or "empty",
 * whatever its name. The roles have no `enum` in the schema, so they show as "set".
 *
 * @param array<string,mixed> $settings Settings.
 * @return array<string,mixed>
 */
function fair_redirect_settings_for_support( array $settings ): array {
	$schema = fair_redirect_settings_schema()['properties'];
	foreach ( $settings as $name => $value ) {
		$choices = $schema[ $name ]['enum'] ?? null;
		$items   = $schema[ $name ]['items']['enum'] ?? null;
		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || ( is_array( $choices ) && in_array( $value, $choices, true ) ) ) {
			continue;
		}
		// A list of fixed choices is no free text either.
		if ( is_array( $value ) && is_array( $items ) && ! array_diff( $value, $items ) ) {
			continue;
		}
		$settings[ $name ] = empty( $value ) ? 'empty' : 'set';
	}
	return $settings;
}

/**
 * Fair Redirect's own lines: how much data there is and what runs in the background.
 *
 * Cheap on purpose, since every load of the Settings tab and of Site Health → Info runs it: one query per
 * table without a WHERE (InnoDB counts along the smallest index; redirects and short links come from the
 * same pass, grouped by `kind`), the scan state from its option, and the cron schedule from the autoloaded
 * cron option. No URL, no referrer, no user.
 *
 * @param array<string,string> $lines Lines.
 * @return array<string,string>
 */
function fair_redirect_system_info_own( array $lines ): array {
	global $wpdb;
	$tables = fair_redirect_tables();
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own tables, Settings tab and Site Health only.
	$kinds  = array_column( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT kind, COUNT(*) AS n FROM %i GROUP BY kind', $tables['redirects'] ), ARRAY_A ), 'n', 'kind' );
	$errors = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $tables['errors'] ) );
	$links  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $tables['links'] ) );
	// phpcs:enable
	$scan = Fair\Redirect\Link_Scan::state();
	$next = static function ( string $hook ): string {
		$time = wp_next_scheduled( $hook );
		return $time ? 'next ' . gmdate( 'Y-m-d H:i', $time ) . ' UTC' : 'off';
	};

	return $lines + array(
		'Redirects'           => (string) (int) ( $kinds['redirect'] ?? 0 ),
		'Short links'         => (string) (int) ( $kinds['short'] ?? 0 ),
		'404 log entries'     => (string) $errors,
		'Links found'         => (string) $links,
		'Link scan'           => $scan['phase'] . ( $scan['finished'] ? ', finished ' . $scan['finished'] : '' ) . ', ' . $scan['scanned'] . ' scanned, ' . $scan['checked'] . ' checked',
		'Trace'               => Fair\Redirect\Trace::active() ? 'on' : 'off',
		'Weekly link scan'    => $next( Fair\Redirect\Link_Scan::EVENT ),
		'Weekly target check' => $next( Fair\Redirect\Target_Check::EVENT ),
		'Daily cleanup'       => $next( 'fair_redirect_daily' ),
	);
}
add_filter( 'fair_redirect_system_info', 'fair_redirect_system_info_own' );

/**
 * The lines as the text the Copy button puts on the clipboard.
 */
function fair_redirect_system_info_text(): string {
	$text = '';
	foreach ( fair_redirect_system_info() as $label => $value ) {
		$text .= $label . ': ' . $value . "\n";
	}
	return $text;
}

// Only for users who see the Settings tab: it lists other plugins and the settings.
// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- core hook named after the script module ID.
add_filter(
	'script_module_data_fair-redirect-wp-admin',
	static function ( array $data ): array {
		if ( current_user_can( 'manage_options' ) ) {
			$data['systemInfo'] = fair_redirect_system_info_text();
		}
		return $data;
	}
);

// The plugin's own lines in Tools → Site Health → Info, where many support answers start; WordPress,
// PHP, theme and plugins are in core's sections there already.
add_filter(
	'debug_information',
	static function ( array $info ): array {
		$core   = array( 'WordPress', 'PHP', 'Multisite', 'Language', 'Theme', 'Active plugins' );
		$fields = array();
		foreach ( array_diff_key( fair_redirect_system_info(), array_flip( $core ) ) as $label => $value ) {
			$fields[ sanitize_key( str_replace( ' ', '_', $label ) ) ] = array(
				'label' => $label,
				'value' => $value,
			);
		}
		$info['fair-redirect'] = array(
			'label'  => 'Fair Redirect',
			'fields' => $fields,
		);
		return $info;
	}
);
