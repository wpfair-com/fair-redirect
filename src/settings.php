<?php
/**
 * Plugin settings (#15): one option, registered with the Settings API. WordPress serves it through its own
 * REST endpoint /wp/v2/settings, which checks `manage_options`; the Settings tab is shown only to users who
 * may change it. The schema rejects invalid values with an error before the sanitize callback runs.
 *
 * @package Fair\Redirect
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings and their defaults.
 *
 * @return array<string,mixed>
 */
function fair_redirect_settings_defaults(): array {
	return array(
		// New redirects.
		'status_code'     => 301,
		'ignore_case'     => true,
		'ignore_slash'    => true,
		'query_mode'      => 'pass',
		// Automatic redirects (#9).
		'auto_posts'      => true,
		'auto_terms'      => true,
		'trash_notice'    => true,
		// 404 log (#12).
		'log_404'         => true,
		'log_referrer'    => true,
		'log_agent'       => false,
		'log_bots'        => false,
		'log_days'        => 30,
		'log_max'         => 10000,
		'log_ignore'      => '',
		// Statistics (#11).
		'stats'           => true,
		'stats_days'      => 365,
		// Short links (#10).
		'short_prefix'    => 'go',
		'short_code'      => 307,
		'short_nofollow'  => true,
		// Links inserted in the editor get rel="sponsored" (#59).
		'short_sponsored' => true,
		// Access and uninstall.
		// Target check (#60): ask external targets once a week; off by default, it sends requests.
		'check_targets'   => false,
		// Broken links (#89): scan the content and ask the linked sites once a week; off, it sends requests.
		'check_links'     => false,
		// Every scan, by hand or weekly, also asks the linked sites; off, it checks only links within the site.
		'check_external'  => false,
		// Conditions (#63): where the country condition reads the visitor's country; none by default.
		'country_source'  => 'none',
		'roles'           => array( 'administrator' ),
		'delete_data'     => false,
	);
}

/**
 * Schema of the option for /wp/v2/settings.
 *
 * @return array<string,mixed>
 */
function fair_redirect_settings_schema(): array {
	$bool = array( 'type' => 'boolean' );
	$code = array(
		'type' => 'integer',
		'enum' => array( 301, 302, 303, 307, 308 ),
	);
	return array(
		'type'                 => 'object',
		'additionalProperties' => false,
		'properties'           => array(
			'status_code'     => array(
				'type' => 'integer',
				'enum' => array( 301, 302, 303, 307, 308, 410, 451 ),
			),
			'ignore_case'     => $bool,
			'ignore_slash'    => $bool,
			'query_mode'      => array(
				'type' => 'string',
				'enum' => array( 'pass', 'ignore', 'exact' ),
			),
			'auto_posts'      => $bool,
			'auto_terms'      => $bool,
			'trash_notice'    => $bool,
			'log_404'         => $bool,
			'log_referrer'    => $bool,
			'log_agent'       => $bool,
			'log_bots'        => $bool,
			'log_days'        => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 3650,
			),
			'log_max'         => array(
				'type'    => 'integer',
				'minimum' => 100,
				'maximum' => 1000000,
			),
			'log_ignore'      => array(
				'type'      => 'string',
				'maxLength' => 10000,
			),
			'stats'           => $bool,
			'stats_days'      => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 3650,
			),
			'short_prefix'    => array(
				'type'    => 'string',
				'pattern' => '^[a-z0-9][a-z0-9_-]{0,39}$',
			),
			'short_code'      => $code,
			'short_nofollow'  => $bool,
			'short_sponsored' => $bool,
			'check_targets'   => $bool,
			'check_links'     => $bool,
			'check_external'  => $bool,
			'country_source'  => array(
				'type' => 'string',
				'enum' => array( 'none', 'cloudflare', 'cloudfront', 'vercel', 'appengine', 'geoip' ),
			),
			'roles'           => array(
				'type'  => 'array',
				'items' => array( 'type' => 'string' ),
			),
			'delete_data'     => $bool,
		),
	);
}

/**
 * Sanitizes the settings option: known keys only, each cast and clamped, defaults for missing keys.
 *
 * @param mixed $value Value to store.
 * @return array<string,mixed>
 */
function fair_redirect_sanitize_settings( $value ): array {
	$value    = is_array( $value ) ? $value : array();
	$defaults = fair_redirect_settings_defaults();
	$schema   = fair_redirect_settings_schema()['properties'];
	$clean    = array();
	foreach ( $defaults as $key => $default ) {
		if ( ! array_key_exists( $key, $value ) ) {
			$clean[ $key ] = $default;
			continue;
		}
		$raw = $value[ $key ];
		switch ( $schema[ $key ]['type'] ) {
			case 'boolean':
				$clean[ $key ] = rest_sanitize_boolean( $raw );
				break;
			case 'integer':
				$int = (int) $raw;
				if ( isset( $schema[ $key ]['enum'] ) && ! in_array( $int, $schema[ $key ]['enum'], true ) ) {
					$int = $default;
				}
				if ( isset( $schema[ $key ]['minimum'] ) ) {
					$int = min( $schema[ $key ]['maximum'], max( $schema[ $key ]['minimum'], $int ) );
				}
				$clean[ $key ] = $int;
				break;
			case 'array':
				$roles         = array_values( array_intersect( array_map( 'strval', (array) $raw ), array_keys( wp_roles()->get_names() ) ) );
				$clean[ $key ] = array_values( array_unique( array_merge( array( 'administrator' ), $roles ) ) );
				break;
			default:
				$clean[ $key ] = is_string( $raw ) ? $raw : $default;
		}
	}
	$clean['query_mode']     = in_array( $clean['query_mode'], array( 'pass', 'ignore', 'exact' ), true ) ? $clean['query_mode'] : 'pass';
	$clean['country_source'] = in_array( $clean['country_source'], $schema['country_source']['enum'], true ) ? $clean['country_source'] : 'none';
	$clean['log_ignore']     = sanitize_textarea_field( $clean['log_ignore'] );
	$clean['short_prefix']   = sanitize_title( $clean['short_prefix'] );
	if ( '' === $clean['short_prefix'] || fair_redirect_prefix_conflict( $clean['short_prefix'] ) ) {
		// A prefix that hides a page is refused; the Settings tab says so before saving.
		$clean['short_prefix'] = (string) ( get_option( 'fair_redirect_settings', array() )['short_prefix'] ?? $defaults['short_prefix'] );
	}
	return $clean;
}

/**
 * The stored settings, completed with defaults.
 *
 * @return array<string,mixed>
 */
function fair_redirect_get_settings(): array {
	static $cache = null;
	$stored       = get_option( 'fair_redirect_settings', array() );
	$key          = md5( (string) wp_json_encode( $stored ) );
	if ( null === $cache || $cache[0] !== $key ) {
		$cache = array( $key, array_merge( fair_redirect_settings_defaults(), is_array( $stored ) ? $stored : array() ) );
	}
	return $cache[1];
}

/**
 * The page or post a short link prefix would hide, or 0.
 *
 * @param string $prefix Prefix without slashes.
 */
function fair_redirect_prefix_conflict( string $prefix ): int {
	if ( '' === $prefix ) {
		return 0;
	}
	$page = get_page_by_path( $prefix, OBJECT, get_post_types( array( 'public' => true ) ) );
	return $page ? (int) $page->ID : 0;
}

add_action(
	'init',
	static function () {
		register_setting(
			'fair_redirect',
			'fair_redirect_settings',
			array(
				'type'              => 'object',
				'default'           => fair_redirect_settings_defaults(),
				'sanitize_callback' => 'fair_redirect_sanitize_settings',
				'show_in_rest'      => array( 'schema' => fair_redirect_settings_schema() ),
			)
		);
	}
);

// The REST settings route checks the stored option against the schema, which allows no other keys: an option
// saved before a key was renamed or removed (keep_data, 2026-11-05) would come back as null. It gets the
// known keys, completed with defaults; the next save stores them that way.
add_filter(
	'rest_pre_get_setting',
	static function ( $value, string $name ) {
		return 'fair_redirect_settings' === $name ? array_intersect_key( fair_redirect_get_settings(), fair_redirect_settings_defaults() ) : $value;
	},
	10,
	2
);

/**
 * Gives the capability to the roles from the settings and takes it from the others. Administrators always
 * keep it, so nobody can lock themselves out.
 *
 * @param string[] $roles Roles that may manage redirects.
 */
function fair_redirect_sync_roles( array $roles ): void {
	$roles[] = 'administrator';
	foreach ( wp_roles()->role_objects as $name => $role ) {
		if ( in_array( $name, $roles, true ) ) {
			$role->add_cap( 'fair_redirect_manage' );
		} elseif ( $role->has_cap( 'fair_redirect_manage' ) ) {
			$role->remove_cap( 'fair_redirect_manage' );
		}
	}
}

/**
 * Follow-ups of a settings change: roles, and the sources of short links when the prefix changed.
 *
 * @param mixed $old_value Previous value.
 * @param mixed $value     New value.
 */
function fair_redirect_settings_changed( $old_value, $value ): void {
	$value = fair_redirect_sanitize_settings( $value );
	$old   = is_array( $old_value ) ? array_merge( fair_redirect_settings_defaults(), $old_value ) : fair_redirect_settings_defaults();
	fair_redirect_sync_roles( $value['roles'] );
	if ( $old['short_prefix'] !== $value['short_prefix'] ) {
		Fair\Redirect\Redirect_Store::move_short_prefix( $old['short_prefix'], $value['short_prefix'] );
	}
}
add_action( 'update_option_fair_redirect_settings', 'fair_redirect_settings_changed', 10, 2 );
add_action(
	'add_option_fair_redirect_settings',
	static function ( $option, $value ) {
		fair_redirect_settings_changed( array(), $value );
	},
	10,
	2
);

// The settings arrive with the page instead of after it, so the Settings tab shows no loading state.
add_filter(
	'fair_redirect_fair_redirect_wp_admin_preload_paths',
	static function ( array $paths ): array {
		$paths[] = '/wp/v2/settings?_fields=fair_redirect_settings';
		return $paths;
	}
);
