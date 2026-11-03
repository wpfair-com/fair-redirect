<?php
/**
 * Removes everything the plugin stored when it is deleted.
 *
 * @package Fair\Boilerplate
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'fair_boilerplate_db_version' );
delete_option( 'fair_boilerplate_settings' );
