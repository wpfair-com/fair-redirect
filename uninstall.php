<?php
/**
 * Removes everything the plugin stored when it is deleted.
 *
 * @package Fair\Redirects
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'fair_redirects_db_version' );
delete_option( 'fair_redirects_settings' );
