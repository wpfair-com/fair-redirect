<?php
/**
 * Plugin settings: one option, registered with the Settings API. WordPress serves it through its own
 * REST endpoint /wp/v2/settings, which checks `manage_options`; apiFetch sends the REST nonce. The schema
 * rejects invalid values with an error before the sanitize callback runs.
 *
 * @package Fair\Redirects
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings and their defaults.
 *
 * @return array{show_stats: bool, per_page: int}
 */
function fair_redirects_settings_defaults(): array {
	return array(
		'show_stats' => true,
		'per_page'   => 20,
	);
}

/**
 * Sanitizes the settings option: known keys only, each cast and clamped, defaults for missing keys.
 *
 * @param mixed $value Value to store.
 * @return array{show_stats: bool, per_page: int}
 */
function fair_redirects_sanitize_settings( $value ): array {
	$value    = is_array( $value ) ? $value : array();
	$defaults = fair_redirects_settings_defaults();
	return array(
		'show_stats' => isset( $value['show_stats'] ) ? rest_sanitize_boolean( $value['show_stats'] ) : $defaults['show_stats'],
		'per_page'   => isset( $value['per_page'] ) ? min( 100, max( 1, absint( $value['per_page'] ) ) ) : $defaults['per_page'],
	);
}

/**
 * The stored settings, completed with defaults.
 *
 * @return array{show_stats: bool, per_page: int}
 */
function fair_redirects_get_settings(): array {
	return fair_redirects_sanitize_settings( get_option( 'fair_redirects_settings', array() ) );
}

add_action(
	'init',
	static function () {
		register_setting(
			'fair_redirects',
			'fair_redirects_settings',
			array(
				'type'              => 'object',
				'default'           => fair_redirects_settings_defaults(),
				'sanitize_callback' => 'fair_redirects_sanitize_settings',
				'show_in_rest'      => array(
					'schema' => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'properties'           => array(
							'show_stats' => array( 'type' => 'boolean' ),
							'per_page'   => array(
								'type'    => 'integer',
								'minimum' => 1,
								'maximum' => 100,
							),
						),
					),
				),
			)
		);
	}
);

// The settings arrive with the page instead of after it, so the Settings tab shows no loading state.
add_filter(
	'fair_redirects_fair_redirects_wp_admin_preload_paths',
	static function ( array $paths ): array {
		$paths[] = '/wp/v2/settings?_fields=fair_redirects_settings';
		return $paths;
	}
);
