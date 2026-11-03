<?php
/**
 * Removes everything the plugin stored when it is deleted.
 *
 * @package Fair\Redirect
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'fair_redirect_db_version' );
delete_option( 'fair_redirect_settings' );
