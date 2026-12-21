<?php
/**
 * Plugin settings (#15): one option, registered with the Settings API. WordPress serves it through its own
 * REST endpoint /wp/v2/settings, which checks `manage_options`; the Settings tab is shown only to users who
 * may change it. The schema rejects invalid values with an error before the sanitize callback runs.
 *
 * @package Wpfair\Redirect
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings and their defaults.
 *
 * @return array<string,mixed>
 */
function wpfair_redirect_settings_defaults(): array {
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
		// Broken links (#89): scan the content once a week; links to other sites only with check_external.
		'check_links'     => false,
		// Every scan, by hand or weekly, also asks the linked sites; off, it checks only links within the site.
		'check_external'  => false,
		// Conditions (#63): where the country condition reads the visitor's country; none by default.
		'country_source'  => 'none',
		// Roles besides administrators that get the capability (wpfair_redirect_sync_roles(), #97).
		'roles'           => array(),
		'delete_data'     => false,
	);
}

/**
 * Schema of the option for /wp/v2/settings.
 *
 * @return array<string,mixed>
 */
function wpfair_redirect_settings_schema(): array {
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
			// One path per line.
			'log_ignore'      => array(
				'type'      => 'string',
				'format'    => 'textarea-field',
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
				'type'        => 'array',
				'items'       => array(
					'type' => 'string',
					'enum' => array_keys( wpfair_redirect_assignable_roles() ),
				),
				'uniqueItems' => true,
			),
			'delete_data'     => $bool,
		),
	);
}

/**
 * Sanitizes the settings option from the schema: known keys only, each cast to its type and kept inside
 * its enum and range, defaults for missing keys. Writes go through wpfair_redirect_sanitize_settings_update(),
 * REST and update_option() alike. Shared with the boilerplate (`fair_boilerplate_sanitize_settings()`, #169); the short link prefix adds
 * the one rule that depends on the site.
 *
 * @param mixed $value Value to store.
 * @return array<string,mixed>
 */
function wpfair_redirect_sanitize_settings( $value ): array {
	$value    = is_array( $value ) ? $value : array();
	$defaults = wpfair_redirect_settings_defaults();
	$schema   = wpfair_redirect_settings_schema()['properties'];
	$clean    = array();
	foreach ( $defaults as $key => $default ) {
		$rule          = $schema[ $key ];
		$clean[ $key ] = array_key_exists( $key, $value ) ? wpfair_redirect_sanitize_value( $value[ $key ], $rule, $default ) : $default;
	}
	$clean['short_prefix'] = sanitize_title( $clean['short_prefix'] );
	if ( '' === $clean['short_prefix'] || '' !== wpfair_redirect_prefix_error( $clean['short_prefix'] ) ) {
		// A protected prefix or one that hides a page is refused; the Settings tab checks it before saving (#179).
		$clean['short_prefix'] = (string) ( get_option( 'wpfair_redirect_settings', array() )['short_prefix'] ?? $defaults['short_prefix'] );
	}
	return $clean;
}

/**
 * Sanitizes a write of the settings option. Keys the write leaves out keep their stored value instead of
 * falling back to the default: /wp/v2/settings stores a partial object as it comes, so another client that
 * sends only `log_days` would otherwise reset `roles` and `delete_data` (wpfair-com/boilerplate#194).
 *
 * @param mixed $value Value to store.
 * @return array<string,mixed>
 */
function wpfair_redirect_sanitize_settings_update( $value ): array {
	return wpfair_redirect_sanitize_settings( ( is_array( $value ) ? $value : array() ) + wpfair_redirect_get_settings() );
}

/**
 * One value cast to its schema type. Booleans, integers (enum, minimum, maximum) and strings (enum,
 * maxLength, format `textarea-field` keeps line breaks); a plugin with other types or rules that depend on
 * the site adds a case here.
 *
 * @param mixed               $raw      Value to store.
 * @param array<string,mixed> $rule     Schema of the key.
 * @param mixed               $fallback Default of the key.
 * @return mixed
 */
function wpfair_redirect_sanitize_value( $raw, array $rule, $fallback ) {
	switch ( $rule['type'] ) {
		case 'boolean':
			return rest_sanitize_boolean( $raw );
		case 'integer':
			$int = is_numeric( $raw ) ? (int) $raw : $fallback;
			if ( isset( $rule['enum'] ) && ! in_array( $int, $rule['enum'], true ) ) {
				return $fallback;
			}
			return min( $rule['maximum'] ?? PHP_INT_MAX, max( $rule['minimum'] ?? PHP_INT_MIN, $int ) );
		case 'array':
			// A list of strings, each kept only when it is one of the item enum.
			$items = array_map( static fn( $item ) => sanitize_text_field( (string) $item ), array_filter( (array) $raw, 'is_scalar' ) );
			// With an enum, in the enum's order: a list stored another way then reads as no change.
			if ( isset( $rule['items']['enum'] ) ) {
				return array_values( array_intersect( $rule['items']['enum'], $items ) );
			}
			return array_values( array_unique( $items ) );
		case 'string':
			// The same format REST sanitizes with (rest_sanitize_value_from_schema()).
			$clean = 'textarea-field' === ( $rule['format'] ?? '' ) ? 'sanitize_textarea_field' : 'sanitize_text_field';
			$text  = is_scalar( $raw ) ? $clean( (string) $raw ) : $fallback;
			if ( isset( $rule['enum'] ) && ! in_array( $text, $rule['enum'], true ) ) {
				return $fallback;
			}
			return isset( $rule['maxLength'] ) ? mb_substr( $text, 0, $rule['maxLength'] ) : $text;
		default:
			return $fallback;
	}
}

/**
 * The stored settings, completed with defaults.
 *
 * @return array<string,mixed>
 */
function wpfair_redirect_get_settings(): array {
	static $cache = null;
	$stored       = get_option( 'wpfair_redirect_settings', array() );
	// Compared as they are: cheaper than hashing them on every call, and a changed option still shows.
	if ( null === $cache || $cache[0] !== $stored ) {
		$cache = array( $stored, array_merge( wpfair_redirect_settings_defaults(), is_array( $stored ) ? $stored : array() ) );
	}
	return $cache[1];
}

/**
 * The page or post a short link prefix would hide, or 0.
 *
 * @param string $prefix Prefix without slashes.
 */
function wpfair_redirect_prefix_conflict( string $prefix ): int {
	if ( '' === $prefix ) {
		return 0;
	}
	$page = get_page_by_path( $prefix, OBJECT, get_post_types( array( 'public' => true ) ) );
	return $page ? (int) $page->ID : 0;
}

/**
 * Why a short link prefix cannot be used, '' when it can (#179). A prefix under a protected path would save
 * short links that never redirect (Redirector::handle()), so it gets the message of a protected source.
 *
 * @param string $prefix Prefix without slashes.
 */
function wpfair_redirect_prefix_error( string $prefix ): string {
	$path = '/' . $prefix;
	$root = Wpfair\Redirect\Redirector::protected_root( $path );
	// A protected path below the prefix (a part of `/wp-content`) would catch some short links too.
	if ( '' === $root && array_filter( Wpfair\Redirect\Redirector::protected_paths(), static fn( $root_path ) => str_starts_with( strtolower( (string) $root_path ), $path . '/' ) ) ) {
		$root = $path;
	}
	if ( '' !== $root ) {
		return sprintf(
			/* translators: %s: a path WordPress uses itself, such as /wp-content */
			__( 'WordPress uses %s itself, so wpfair Redirect cannot redirect it. Choose another prefix.', 'wpfair-redirect' ),
			$root
		);
	}
	if ( wpfair_redirect_prefix_conflict( $prefix ) ) {
		return sprintf(
			/* translators: %s: prefix */
			__( 'The prefix /%s/ is the URL of a page of this site, so short links would hide it. Choose another prefix.', 'wpfair-redirect' ),
			$prefix
		);
	}
	return '';
}

add_action(
	'init',
	static function () {
		register_setting(
			'wpfair_redirect',
			'wpfair_redirect_settings',
			array(
				'type'              => 'object',
				'default'           => wpfair_redirect_settings_defaults(),
				'sanitize_callback' => 'wpfair_redirect_sanitize_settings_update',
				'show_in_rest'      => array( 'schema' => wpfair_redirect_settings_schema() ),
			)
		);
	}
);

// The REST settings route checks the stored option against the schema, which allows no other keys and only
// assignable roles: an option saved before a key was renamed or removed (keep_data, 2026-11-05), or with
// `administrator` in the roles (before #97), would come back as null or be refused when sent back. It gets
// the sanitized settings; the next save stores them that way.
add_filter(
	'rest_pre_get_setting',
	static function ( $value, string $name ) {
		return 'wpfair_redirect_settings' === $name ? wpfair_redirect_sanitize_settings( wpfair_redirect_get_settings() ) : $value;
	},
	10,
	2
);

// The Settings tab checks a new prefix before it asks to move the short links (#179). Read-only, and only for
// the users of the settings route (manage_options).
add_action(
	'rest_api_init',
	static function (): void {
		register_rest_route(
			'wpfair-redirect/v1',
			'/settings/prefix',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => static fn( WP_REST_Request $request ) => rest_ensure_response( array( 'message' => wpfair_redirect_prefix_error( (string) $request['prefix'] ) ) ),
				'permission_callback' => static fn() => current_user_can( 'manage_options' ),
				'args'                => array(
					'prefix' => array(
						'description' => __( 'Short link prefix to check, without slashes.', 'wpfair-redirect' ),
						'type'        => 'string',
						'required'    => true,
						'pattern'     => '^[a-z0-9][a-z0-9_-]{0,39}$',
					),
				),
			)
		);
	}
);

/**
 * Roles that can get the capability through the setting, slug => name (untranslated): only roles that work
 * in the admin (`edit_posts`), so members or customers who may log in never reach the redirects.
 * Administrators always have it and are not listed. The "User role" condition lists every role
 * (Conditions::types()); that is about visitors, not about who manages redirects (#97).
 *
 * @return array<string,string>
 */
function wpfair_redirect_assignable_roles(): array {
	$roles = array();
	foreach ( wp_roles()->role_objects as $slug => $role ) {
		if ( 'administrator' !== $slug && $role->has_cap( 'edit_posts' ) ) {
			$roles[ $slug ] = wp_roles()->role_names[ $slug ] ?? $slug;
		}
	}
	return $roles;
}

/**
 * Gives the capability to the roles from the settings and takes it from the others. Administrators always
 * keep it, so nobody can lock themselves out.
 *
 * @param string[] $roles Roles that may manage redirects.
 */
function wpfair_redirect_sync_roles( array $roles ): void {
	// Whatever the caller passes (a stored value from before #97, a role that lost edit_posts since): only
	// assignable roles get the capability.
	$roles   = array_values( array_intersect( $roles, array_keys( wpfair_redirect_assignable_roles() ) ) );
	$roles[] = 'administrator';
	foreach ( wp_roles()->role_objects as $name => $role ) {
		if ( in_array( $name, $roles, true ) ) {
			$role->add_cap( 'wpfair_redirect_manage' );
		} elseif ( $role->has_cap( 'wpfair_redirect_manage' ) ) {
			$role->remove_cap( 'wpfair_redirect_manage' );
		}
	}
}

/**
 * Puts the capability back in line with the setting when roles changed without a save: a role editor took
 * or gave the capability, cloned a role, re-created a role or took `edit_posts` from a chosen role (then the
 * role is no longer offered and loses the capability). Compares in memory and writes only on a difference,
 * so a normal request writes nothing. Administrators are never touched; deleted roles are skipped, their
 * slugs leave the stored option on the next changed save.
 */
function wpfair_redirect_reconcile_roles(): void {
	// The roles the sync would grant: a chosen role that lost edit_posts counts as settled once its capability is gone.
	$chosen = array_intersect( wpfair_redirect_get_settings()['roles'], array_keys( wpfair_redirect_assignable_roles() ) );
	foreach ( wp_roles()->role_objects as $slug => $role ) {
		if ( 'administrator' !== $slug && (bool) $role->has_cap( 'wpfair_redirect_manage' ) !== in_array( $slug, $chosen, true ) ) {
			wpfair_redirect_sync_roles( $chosen );
			// The current user's capabilities were read before init: refresh them so this request already follows.
			wp_get_current_user()->get_role_caps();
			return;
		}
	}
}
// Late, after plugins and code have registered their roles.
add_action( 'init', 'wpfair_redirect_reconcile_roles', 99 );

/**
 * Follow-ups of a settings change: roles, and the sources of short links when the prefix changed.
 *
 * @param mixed $old_value Previous value.
 * @param mixed $value     New value.
 */
function wpfair_redirect_settings_changed( $old_value, $value ): void {
	$value = wpfair_redirect_sanitize_settings( $value );
	$old   = is_array( $old_value ) ? array_merge( wpfair_redirect_settings_defaults(), $old_value ) : wpfair_redirect_settings_defaults();
	wpfair_redirect_sync_roles( $value['roles'] );
	if ( $old['short_prefix'] !== $value['short_prefix'] ) {
		Wpfair\Redirect\Redirect_Store::move_short_prefix( $old['short_prefix'], $value['short_prefix'] );
	}
}
add_action( 'update_option_wpfair_redirect_settings', 'wpfair_redirect_settings_changed', 10, 2 );
add_action(
	'add_option_wpfair_redirect_settings',
	static function ( $option, $value ) {
		wpfair_redirect_settings_changed( array(), $value );
	},
	10,
	2
);

/**
 * The settings the admin page needs to show itself, for every user who may open it (#97). /wp/v2/settings
 * needs manage_options; users with only the plugin's capability read these instead, so the short link
 * drawer and the lists show the site's values, not the built-in defaults. Display settings only: never a
 * key or anything a user without manage_options must not see.
 *
 * @return array<string,mixed>
 */
function wpfair_redirect_page_settings(): array {
	return array_intersect_key( wpfair_redirect_get_settings(), array_flip( array( 'status_code', 'short_prefix', 'short_code', 'short_nofollow', 'short_sponsored', 'stats', 'log_404' ) ) );
}

// Embedded in the page as script module data (`wp-script-module-data-wpfair-redirect-wp-admin`).
// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- core hook named after the script module ID.
add_filter(
	'script_module_data_wpfair-redirect-wp-admin',
	static function ( array $data ): array {
		if ( current_user_can( 'wpfair_redirect_manage' ) ) {
			$data['settings'] = wpfair_redirect_page_settings();
			// Users without it skip /wp/v2/settings instead of a 403 on every page load (wpfair-com/boilerplate#194).
			$data['can_read_settings'] = current_user_can( 'manage_options' );
		}
		// The role choice on the Settings tab; only its users need the names.
		if ( current_user_can( 'manage_options' ) ) {
			$data['roles'] = array();
			foreach ( wpfair_redirect_assignable_roles() as $value => $name ) {
				$data['roles'][] = array(
					'value' => $value,
					'label' => translate_user_role( $name ),
				);
			}
		}
		return $data;
	}
);

// The settings arrive with the page instead of after it, so the Settings tab shows no loading state.
add_filter(
	'wpfair_redirect_wpfair_redirect_wp_admin_preload_paths',
	static function ( array $paths ): array {
		$paths[] = '/wp/v2/settings?_fields=wpfair_redirect_settings';
		return $paths;
	}
);
