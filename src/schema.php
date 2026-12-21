<?php
/**
 * Schema versions and migrations. A plugin with its own tables lists one migration per schema version;
 * the stored version says which ones have run. The check runs on activation and on every `init`, because
 * WordPress installs updates without activation, often from cron, and the front end must not query a
 * table or column that does not exist yet. The version option is autoloaded, so the check costs no query.
 *
 * A step signals failure by throwing. The run stops there, the version stays at the last step that
 * worked, and a later request tries again; the page itself keeps working. Steps must be safe to run
 * twice: `dbDelta()` is, for data changes check before you change. A lock keeps parallel requests from
 * running the same step at once.
 *
 * @package Wpfair\Redirect
 */

defined( 'ABSPATH' ) || exit;

/**
 * Runs the migrations a stored schema version is missing, in order, and stores each version right after
 * its step. Returns at once when nothing is missing or another request holds the lock.
 *
 * @param string                     $option     Option that holds the schema version, e.g. `wpfair_redirect_db_version`.
 * @param array<int,callable():void> $migrations Schema version => step that brings the previous version to it; throws on failure.
 * @return int The stored schema version after the run.
 */
function wpfair_redirect_migrate( string $option, array $migrations ): int {
	global $wpdb;
	$stored = (int) get_option( $option, 0 );
	if ( ! $migrations || $stored >= max( array_keys( $migrations ) ) ) {
		return $stored;
	}

	$lock  = $option . '_lock';
	$token = wpfair_redirect_migration_lock( $lock );
	if ( '' === $token ) {
		return $stored;
	}

	// Another request may have finished the run between the read above and the lock: read the version
	// again from the database, past the autoloaded copy this request loaded at its start. When that read
	// fails, neither copy can be trusted; stop and let a later request try again.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the cached copy is the stale one.
	$fresh = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $option ) );
	if ( '' !== $wpdb->last_error ) {
		wpfair_redirect_migration_unlock( $lock, $token );
		return $stored;
	}
	$stored  = (int) $fresh;
	$running = 0;
	try {
		ksort( $migrations );
		foreach ( $migrations as $version => $step ) {
			if ( $version <= $stored ) {
				continue;
			}
			$running = $version;
			$step();
			$stored = $version;
			// Stored per step: if the next one fails, this one does not run again.
			update_option( $option, $stored, true );
		}
	} catch ( Throwable $error ) {
		/**
		 * A migration step failed; the stored version stays at the last step that worked.
		 *
		 * @param string    $option  Option of the schema version.
		 * @param int       $version Version whose step failed.
		 * @param Throwable $error   What the step threw.
		 */
		do_action( 'wpfair_redirect_migration_failed', $option, $running, $error );
	} finally {
		wpfair_redirect_migration_unlock( $lock, $token );
	}
	return $stored;
}

/**
 * Takes the migration lock. The lock is an option row whose value starts with the time it was taken.
 * A free lock is taken with INSERT IGNORE: of two requests only one inserts the row (add_option() would
 * not do, it overwrites an existing row). A lock older than 10 minutes belongs to a request that died:
 * the takeover is one UPDATE on the old value, so of two requests that see the same stale lock only one
 * wins. Both are compare-and-set in one statement, which the options API cannot express.
 *
 * @param string $lock Option name of the lock.
 * @return string Token of the lock, or an empty string when another request holds it.
 */
function wpfair_redirect_migration_lock( string $lock ): string {
	global $wpdb;
	$token = time() . '|' . wp_generate_uuid4();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic insert, see above.
	$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $wpdb->options, $lock, $token ) );
	wp_cache_delete( $lock, 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	if ( 1 === $inserted ) {
		return $token;
	}
	$held = (string) get_option( $lock, '' );
	if ( (int) $held > time() - 10 * MINUTE_IN_SECONDS ) {
		return '';
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- compare-and-set, see above.
	$taken = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $wpdb->options, $token, $lock, $held ) );
	wp_cache_delete( $lock, 'options' );
	return 1 === $taken ? $token : '';
}

/**
 * Releases the migration lock, but only if it is still ours.
 *
 * @param string $lock  Option name of the lock.
 * @param string $token Token from wpfair_redirect_migration_lock().
 */
function wpfair_redirect_migration_unlock( string $lock, string $token ): void {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- delete only our own lock; delete_option() cannot make it conditional.
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, $lock, $token ) );
	wp_cache_delete( $lock, 'options' );
}

/**
 * Every table of the plugin, key => name with the site's prefix (boilerplate #158). Stores, migrations,
 * uninstall.php, the test bootstrap, the demo seed and the system information read this list, so a new table
 * is added here once and none is forgotten when the data goes. Call it after switch_to_blog(): the prefix
 * belongs to the site.
 *
 * @return array{redirects: string, errors: string, stats: string, pages: string, trace: string, rotation: string, breakdown: string, links: string}
 */
function wpfair_redirect_tables(): array {
	global $wpdb;
	return array(
		'redirects' => $wpdb->prefix . 'wpfair_redirect',
		'errors'    => $wpdb->prefix . 'wpfair_redirect_404',
		'stats'     => $wpdb->prefix . 'wpfair_redirect_stats',
		'pages'     => $wpdb->prefix . 'wpfair_redirect_pages',
		'trace'     => $wpdb->prefix . 'wpfair_redirect_trace',
		'rotation'  => $wpdb->prefix . 'wpfair_redirect_rotation',
		'breakdown' => $wpdb->prefix . 'wpfair_redirect_breakdown',
		'links'     => $wpdb->prefix . 'wpfair_redirect_links',
	);
}

// Deleting a site of a network drops its tables (wpfair-com/boilerplate#194). WordPress drops only the tables it
// knows; it calls this filter switched to the site, so the list carries that site's prefix. The referrer table
// that schema version 10 replaced goes too: a site that never ran that migration still has it. Its options and
// cron events go with its options table.
add_filter(
	'wpmu_drop_tables',
	static function ( array $tables ): array {
		global $wpdb;
		return array_merge( $tables, array_values( wpfair_redirect_tables() ), array( $wpdb->prefix . 'wpfair_redirect_referrers' ) );
	}
);

/**
 * Runs a step on the current site, or on every site of the current network when `$network_wide` is set on
 * multisite: a network-wide deactivation reaches every site only this way (wpfair-com/boilerplate#194). Other
 * networks of the same installation keep the plugin active and are left alone; uninstall.php cleans the sites
 * of every network.
 *
 * @param bool            $network_wide Whether to run on every site, as WordPress passes it to (de)activation hooks.
 * @param callable():void $step         What to do on one site.
 */
function wpfair_redirect_each_site( bool $network_wide, callable $step ): void {
	if ( ! is_multisite() || ! $network_wide ) {
		$step();
		return;
	}
	foreach ( get_sites(
		array(
			'fields'     => 'ids',
			'number'     => 0,
			'network_id' => get_current_network_id(),
		)
	) as $site_id ) {
		switch_to_blog( (int) $site_id );
		$step();
		restore_current_blog();
	}
}

/**
 * Schema version 1: the four tables. dbDelta() wants two spaces after PRIMARY KEY and one key per line.
 *
 * @return array<string,string> Table name => CREATE TABLE statement.
 */
function wpfair_redirect_table_definitions(): array {
	global $wpdb;
	$t       = wpfair_redirect_tables();
	$charset = $wpdb->get_charset_collate();
	return array(
		$t['redirects'] => "CREATE TABLE {$t['redirects']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  source varchar(2000) NOT NULL DEFAULT '',
  source_hash char(32) NOT NULL DEFAULT '',
  match_type varchar(10) NOT NULL DEFAULT 'exact',
  ignore_case tinyint(1) NOT NULL DEFAULT 1,
  ignore_slash tinyint(1) NOT NULL DEFAULT 1,
  query_mode varchar(10) NOT NULL DEFAULT 'pass',
  target_type varchar(10) NOT NULL DEFAULT 'url',
  target varchar(2000) NOT NULL DEFAULT '',
  target_id bigint(20) unsigned NOT NULL DEFAULT 0,
  status_code smallint(3) unsigned NOT NULL DEFAULT 301,
  conditions text NULL,
  group_name varchar(100) NOT NULL DEFAULT '',
  note varchar(500) NOT NULL DEFAULT '',
  enabled tinyint(1) NOT NULL DEFAULT 1,
  position int(11) NOT NULL DEFAULT 0,
  starts_at datetime NULL DEFAULT NULL,
  ends_at datetime NULL DEFAULT NULL,
  max_hits int(10) unsigned NOT NULL DEFAULT 0,
  fallback varchar(2000) NOT NULL DEFAULT '',
  target_status smallint(3) unsigned NOT NULL DEFAULT 0,
  target_checked datetime NULL DEFAULT NULL,
  rotation text NULL,
  hits bigint(20) unsigned NOT NULL DEFAULT 0,
  last_hit datetime NULL DEFAULT NULL,
  origin varchar(60) NOT NULL DEFAULT 'manual',
  kind varchar(10) NOT NULL DEFAULT 'redirect',
  nofollow tinyint(1) NOT NULL DEFAULT 0,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY source_hash (source_hash),
  KEY match_type (match_type,enabled),
  KEY origin (origin),
  KEY target_id (target_type,target_id)
) $charset;",
		$t['errors']    => "CREATE TABLE {$t['errors']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  url varchar(2000) NOT NULL DEFAULT '',
  url_hash char(32) NOT NULL DEFAULT '',
  hits bigint(20) unsigned NOT NULL DEFAULT 0,
  first_seen datetime NOT NULL,
  last_seen datetime NOT NULL,
  referrer varchar(2000) NOT NULL DEFAULT '',
  agent varchar(255) NOT NULL DEFAULT '',
  status varchar(10) NOT NULL DEFAULT 'open',
  redirect_id bigint(20) unsigned NOT NULL DEFAULT 0,
  imported_hits bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY url_hash (url_hash),
  KEY status (status,last_seen),
  KEY last_seen (last_seen)
) $charset;",
		$t['stats']     => "CREATE TABLE {$t['stats']} (
  redirect_id bigint(20) unsigned NOT NULL,
  day date NOT NULL,
  hits int(10) unsigned NOT NULL DEFAULT 0,
  mobile int(10) unsigned NOT NULL DEFAULT 0,
  bots int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (redirect_id,day),
  KEY day (day)
) $charset;",
		$t['pages']     => "CREATE TABLE {$t['pages']} (
  redirect_id bigint(20) unsigned NOT NULL,
  day date NOT NULL,
  host varchar(191) NOT NULL DEFAULT '',
  path varchar(500) NOT NULL DEFAULT '',
  page_hash char(32) NOT NULL DEFAULT '',
  hits int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (redirect_id,day,page_hash),
  KEY page (redirect_id,page_hash),
  KEY day (day)
) $charset;",
		$t['trace']     => "CREATE TABLE {$t['trace']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created datetime NOT NULL,
  data longtext NOT NULL,
  PRIMARY KEY  (id),
  KEY created (created)
) $charset;",
		$t['rotation']  => "CREATE TABLE {$t['rotation']} (
  redirect_id bigint(20) unsigned NOT NULL,
  slot smallint(5) unsigned NOT NULL,
  hits bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (redirect_id,slot)
) $charset;",
		$t['breakdown'] => "CREATE TABLE {$t['breakdown']} (
  redirect_id bigint(20) unsigned NOT NULL,
  day date NOT NULL,
  dimension varchar(10) NOT NULL,
  value varchar(20) NOT NULL,
  hits int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (redirect_id,day,dimension,value),
  KEY day (day)
) $charset;",
		$t['links']     => "CREATE TABLE {$t['links']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  object_type varchar(10) NOT NULL DEFAULT 'post',
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  url varchar(2000) NOT NULL DEFAULT '',
  url_hash char(32) NOT NULL DEFAULT '',
  internal tinyint(1) NOT NULL DEFAULT 1,
  kind varchar(10) NOT NULL DEFAULT 'link',
  place varchar(255) NOT NULL DEFAULT '',
  text varchar(255) NOT NULL DEFAULT '',
  status smallint(3) unsigned NOT NULL DEFAULT 0,
  location varchar(2000) NOT NULL DEFAULT '',
  checked datetime NULL DEFAULT NULL,
  seen datetime NOT NULL,
  ignored tinyint(1) NOT NULL DEFAULT 0,
  failures tinyint(3) unsigned NOT NULL DEFAULT 0,
  failed datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY link (object_type,object_id,url_hash,kind),
  KEY url_hash (url_hash),
  KEY checked (checked),
  KEY seen (seen)
) $charset;",
	);
}

/**
 * Creates or updates the tables and checks that every column and key exists afterwards: dbDelta() reports
 * no errors, so the check is the only way to know the step worked.
 *
 * @throws RuntimeException When a table, column or key is missing after dbDelta().
 */
function wpfair_redirect_create_tables(): void {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$definitions = wpfair_redirect_table_definitions();
	dbDelta( array_values( $definitions ) );
	foreach ( $definitions as $table => $sql ) {
		preg_match_all( '/^  ([a-z_]+) [a-z]/m', $sql, $columns );
		preg_match_all( '/KEY\s+(?:([a-z_]+)\s+)?\(/', $sql, $keys );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema check right after dbDelta().
		$have_columns = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema check right after dbDelta().
		$have_keys = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), 2 );
		$want_keys = array_map( static fn( $key ) => '' === $key ? 'PRIMARY' : $key, $keys[1] );
		$missing   = array_merge(
			array_diff( $columns[1], $have_columns ),
			array_diff( $want_keys, $have_keys )
		);
		if ( $missing ) {
			throw new RuntimeException( sprintf( 'Table %s is missing %s.', esc_html( $table ), esc_html( implode( ', ', $missing ) ) ) );
		}
	}
}

/**
 * Gives the capability to manage redirects to administrators. Further roles come from the settings.
 */
function wpfair_redirect_grant_capability(): void {
	$role = get_role( 'administrator' );
	if ( $role && ! $role->has_cap( 'wpfair_redirect_manage' ) ) {
		$role->add_cap( 'wpfair_redirect_manage' );
	}
}

/**
 * The plugin's migrations, schema version => step.
 *
 * @return array<int,callable():void>
 */
function wpfair_redirect_migrations(): array {
	return array(
		1  => static function (): void {
			wpfair_redirect_create_tables();
			wpfair_redirect_grant_capability();
		},
		// Hit limit and fallback URL (#61). dbDelta() adds the columns of the full definition.
		2  => 'wpfair_redirect_create_tables',
		// Answer of the external target and when it was checked (#60).
		3  => 'wpfair_redirect_create_tables',
		// Rotation of short links: targets on the redirect, hits per target in their own table (#64).
		4  => 'wpfair_redirect_create_tables',
		// Hits per day by device type, browser and country, as counts only (#65).
		5  => 'wpfair_redirect_create_tables',
		// Links found in the content and their answer (#89).
		6  => 'wpfair_redirect_create_tables',
		// Where in a post a link sits: an ACF field or block (#93).
		7  => 'wpfair_redirect_create_tables',
		// Only roles with edit_posts may get the capability (#97): the stored roles are cleaned (no
		// administrator, no Subscriber) and the capability is taken from every other role right away.
		8  => static function (): void {
			$stored = get_option( 'wpfair_redirect_settings' );
			if ( is_array( $stored ) ) {
				update_option( 'wpfair_redirect_settings', wpfair_redirect_sanitize_settings( $stored ) );
			}
			wpfair_redirect_sync_roles( wpfair_redirect_get_settings()['roles'] );
		},
		// Failed checks of external links before they are listed (#143). An external link listed after one
		// failed check before this version counts as failed once and waits for its next check, like a new one.
		9  => static function (): void {
			global $wpdb;
			wpfair_redirect_create_tables();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, one data step; safe to run twice (failures = 0). Status 1 is Target_Check::NO_ANSWER.
			$updated = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET failures = 1, failed = checked, status = 0 WHERE internal = 0 AND failures = 0 AND checked IS NOT NULL AND (status = 1 OR status IN (404, 410, 429, 451) OR status >= 500)', wpfair_redirect_tables()['links'] ) );
			if ( false === $updated ) {
				// The runner keeps version 8, so the step runs again on a later request.
				throw new RuntimeException( 'Could not update the links table: ' . esc_html( $wpdb->last_error ) );
			}
		},
		// Referring pages per day instead of referring hosts without a day (#155): the hosts move over as
		// pages without a path on the day they were last seen, then their table goes. Safe to run twice.
		10 => static function (): void {
			global $wpdb;
			wpfair_redirect_create_tables();
			$old = $wpdb->prefix . 'wpfair_redirect_referrers';
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- own tables, one data step.
			if ( $old !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $old ) ) ) ) {
				return;
			}
			$moved = $wpdb->query( $wpdb->prepare( "INSERT INTO %i (redirect_id, day, host, path, page_hash, hits) SELECT redirect_id, DATE(last_seen), host, '', MD5(host), hits FROM %i ON DUPLICATE KEY UPDATE hits = VALUES(hits)", wpfair_redirect_tables()['pages'], $old ) );
			if ( false === $moved || false === $wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $old ) ) ) {
				// The runner keeps version 9, so the step runs again on a later request.
				throw new RuntimeException( 'Could not move the referring hosts: ' . esc_html( $wpdb->last_error ) );
			}
			// phpcs:enable
		},
		// The link text or image alt of a found link (#166); the next scan fills it.
		11 => 'wpfair_redirect_create_tables',
		// The options every request reads exist and are autoloaded, so reading them costs no query (#195).
		12 => 'wpfair_redirect_add_options',
		// The mark of deferred redirect writes, read on every page view (#220).
		13 => 'wpfair_redirect_add_options',
	);
}

/**
 * Adds the options every request reads, autoloaded: get_option() asks the database for a missing option on
 * every request. Leaves existing values alone.
 */
function wpfair_redirect_add_options(): void {
	add_option( 'wpfair_redirect_settings', wpfair_redirect_settings_defaults(), '', true );
	add_option( Wpfair\Redirect\Redirect_Store::STALE, 0, '', true );
	if ( false === get_option( Wpfair\Redirect\Trace::OPTION ) ) {
		Wpfair\Redirect\Trace::off();
	}
}

/**
 * Brings the plugin's schema up to date.
 */
function wpfair_redirect_maybe_migrate(): void {
	wpfair_redirect_migrate( 'wpfair_redirect_db_version', wpfair_redirect_migrations() );
}

add_action( 'init', 'wpfair_redirect_maybe_migrate', 1 );

/**
 * Activation, also network-wide: every site gets its tables right away instead of on its next request.
 *
 * @param bool $network_wide Whether the plugin is activated for the whole network.
 */
function wpfair_redirect_activate( bool $network_wide = false ): void {
	$sites = is_multisite() && $network_wide ? get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) : array( get_current_blog_id() );
	foreach ( $sites as $site_id ) {
		if ( is_multisite() ) {
			switch_to_blog( (int) $site_id );
		}
		wpfair_redirect_maybe_migrate();
		// Uninstall removes the trace state even when the data and the schema version are kept.
		wpfair_redirect_add_options();
		// Uninstall drops the trace table even when the data is kept; a reinstall creates it again
		// (dbDelta leaves existing tables as they are).
		wpfair_redirect_create_tables();
		// The roles of the settings, also after a reinstall that kept them (uninstall removes the capability
		// only with the data).
		wpfair_redirect_sync_roles( wpfair_redirect_get_settings()['roles'] );
		Wpfair\Redirect\Onboarding::activated();
		if ( is_multisite() ) {
			restore_current_blog();
		}
	}
}

// A site created after network activation gets the tables when it is created.
add_action(
	'wp_initialize_site',
	static function ( WP_Site $site ): void {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( is_plugin_active_for_network( plugin_basename( WPFAIR_REDIRECT_FILE ) ) ) {
			switch_to_blog( (int) $site->blog_id );
			wpfair_redirect_maybe_migrate();
			restore_current_blog();
		}
	},
	200
);
