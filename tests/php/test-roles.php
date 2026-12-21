<?php
/**
 * Who may manage redirects (#97): only roles that work in the admin, administrators always, the page's
 * display settings for users without manage_options, the capability in every WP-CLI subcommand, and the
 * setting as the one source when a role editor changes roles (boilerplate #149).
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\CLI;

require_once __DIR__ . '/wp-cli-stub.php';
require_once dirname( __DIR__, 2 ) . '/src/class-cli.php';

/**
 * Tests for the roles setting in src/settings.php, migration 8 and src/class-cli.php.
 */
class Test_Roles extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		WP_CLI::$out = array();
	}

	public function tear_down(): void {
		get_role( 'author' )->add_cap( 'edit_posts' );
		remove_role( 'wpfair_redirect_clone' );
		update_option( 'wpfair_redirect_settings', array( 'roles' => array() ) );
		wpfair_redirect_reconcile_roles();
		parent::tear_down();
	}

	public function test_only_roles_that_work_in_the_admin_are_offered(): void {
		$roles = array_keys( wpfair_redirect_assignable_roles() );
		$this->assertContains( 'editor', $roles );
		$this->assertContains( 'contributor', $roles );
		$this->assertNotContains( 'subscriber', $roles );
		$this->assertNotContains( 'administrator', $roles );
	}

	public function test_a_subscriber_never_gets_the_capability(): void {
		update_option( 'wpfair_redirect_settings', array( 'roles' => array( 'subscriber', 'administrator', 'author', 'editor', 'author' ) ) );
		// In the order of the list, without administrator and subscriber.
		$this->assertSame( array( 'editor', 'author' ), get_option( 'wpfair_redirect_settings' )['roles'] );
		$this->assertFalse( get_role( 'subscriber' )->has_cap( 'wpfair_redirect_manage' ) );
		$this->assertTrue( get_role( 'author' )->has_cap( 'wpfair_redirect_manage' ) );
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'wpfair_redirect_manage' ) );

		// Called directly with a role that may not have it (an old stored value): left out.
		wpfair_redirect_sync_roles( array( 'subscriber', 'editor' ) );
		$this->assertFalse( get_role( 'subscriber' )->has_cap( 'wpfair_redirect_manage' ) );
		$this->assertTrue( get_role( 'editor' )->has_cap( 'wpfair_redirect_manage' ) );
	}

	public function test_rest_refuses_a_role_outside_the_list(): void {
		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the REST test pattern of WordPress core.
		do_action( 'rest_api_init', $wp_rest_server );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$send = static function ( array $roles ): WP_REST_Response {
			$request = new WP_REST_Request( 'POST', '/wp/v2/settings' );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( array( 'wpfair_redirect_settings' => array( 'roles' => $roles ) + wpfair_redirect_get_settings() ) ) );
			return rest_do_request( $request );
		};
		$this->assertSame( 400, $send( array( 'subscriber' ) )->get_status() );
		$this->assertSame( 400, $send( array( 'administrator' ) )->get_status() );
		$this->assertSame( 200, $send( array( 'editor' ) )->get_status() );
		$this->assertSame( array( 'editor' ), wpfair_redirect_get_settings()['roles'] );
	}

	public function test_migration_8_cleans_the_stored_roles_and_takes_the_capability_away(): void {
		global $wpdb;
		// As saved before #97: administrator in the list, a subscriber with the capability.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test setup, bypasses the sanitize callback on purpose.
		$wpdb->replace(
			$wpdb->options,
			array(
				'option_name'  => 'wpfair_redirect_settings',
				'option_value' => maybe_serialize( array( 'roles' => array( 'administrator', 'subscriber' ) ) ),
				'autoload'     => 'on',
			)
		);
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'wpfair_redirect_settings', 'options' );
		$this->assertSame( array( 'administrator', 'subscriber' ), get_option( 'wpfair_redirect_settings' )['roles'], 'The old value is stored.' );
		get_role( 'subscriber' )->add_cap( 'wpfair_redirect_manage' );

		wpfair_redirect_migrations()[8]();
		$this->assertSame( array(), get_option( 'wpfair_redirect_settings' )['roles'] );
		$this->assertFalse( get_role( 'subscriber' )->has_cap( 'wpfair_redirect_manage' ) );
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'wpfair_redirect_manage' ) );
	}

	public function test_the_page_carries_display_settings_and_roles_only_for_who_may_see_them(): void {
		update_option(
			'wpfair_redirect_settings',
			array(
				'short_nofollow' => false,
				'roles'          => array( 'editor' ),
			)
		);
		$data = static fn() => apply_filters( 'script_module_data_wpfair-redirect-wp-admin', array() ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- core hook named after the script module ID.

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$editor = $data();
		$this->assertFalse( $editor['settings']['short_nofollow'] );
		$this->assertSame( 'go', $editor['settings']['short_prefix'] );
		$this->assertArrayNotHasKey( 'roles', $editor, 'Roles only for the Settings tab.' );
		$this->assertArrayNotHasKey( 'country_source', $editor['settings'], 'Display settings only.' );
		// The page skips /wp/v2/settings for them instead of a 403 on every load (wpfair-com/boilerplate#194).
		$this->assertFalse( $editor['can_read_settings'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( array(), $data() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( $data()['can_read_settings'] );
		$this->assertNotContains( 'administrator', array_column( $data()['roles'], 'value' ) );
		$this->assertContains( 'editor', array_column( $data()['roles'], 'value' ) );
	}

	public function test_roles_changed_outside_the_setting_are_put_back_in_line(): void {
		update_option( 'wpfair_redirect_settings', array( 'roles' => array( 'editor', 'author' ) ) );
		// A: a role editor took the capability from a chosen role.
		get_role( 'editor' )->remove_cap( 'wpfair_redirect_manage' );
		// B: a chosen role lost edit_posts, so the setting no longer offers it.
		get_role( 'author' )->remove_cap( 'edit_posts' );
		// C: a role editor cloned a role with the capability, or gave it to a role that is not chosen.
		add_role(
			'wpfair_redirect_clone',
			'Clone',
			array(
				'edit_posts'             => true,
				'wpfair_redirect_manage' => true,
			)
		);
		get_role( 'contributor' )->add_cap( 'wpfair_redirect_manage' );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		$this->assertFalse( current_user_can( 'wpfair_redirect_manage' ) );

		wpfair_redirect_reconcile_roles();

		$this->assertTrue( get_role( 'editor' )->has_cap( 'wpfair_redirect_manage' ) );
		$this->assertFalse( get_role( 'author' )->has_cap( 'wpfair_redirect_manage' ) );
		$this->assertFalse( get_role( 'wpfair_redirect_clone' )->has_cap( 'wpfair_redirect_manage' ) );
		$this->assertFalse( get_role( 'contributor' )->has_cap( 'wpfair_redirect_manage' ) );
		// The current request already follows, and administrators are never touched.
		$this->assertTrue( current_user_can( 'wpfair_redirect_manage' ) );
		$this->assertTrue( get_role( 'administrator' )->has_cap( 'wpfair_redirect_manage' ) );
	}

	public function test_a_chosen_role_that_only_loses_edit_posts_loses_the_capability_once(): void {
		update_option( 'wpfair_redirect_settings', array( 'roles' => array( 'editor', 'author' ) ) );
		// The only change: a role editor took edit_posts from a chosen role (boilerplate #189).
		get_role( 'author' )->remove_cap( 'edit_posts' );

		wpfair_redirect_reconcile_roles();
		$this->assertFalse( get_role( 'author' )->has_cap( 'wpfair_redirect_manage' ) );
		$this->assertTrue( get_role( 'editor' )->has_cap( 'wpfair_redirect_manage' ) );

		// The next request finds nothing to do: a sync would write the roles option (add_cap for editor).
		$writes = 0;
		$count  = static function ( $value ) use ( &$writes ) {
			++$writes;
			return $value;
		};
		add_filter( 'pre_update_option_' . wp_roles()->role_key, $count );
		wpfair_redirect_reconcile_roles();
		remove_filter( 'pre_update_option_' . wp_roles()->role_key, $count );
		$this->assertSame( 0, $writes );
	}

	public function test_the_sync_gives_the_capability_to_assignable_roles_only(): void {
		update_option( 'wpfair_redirect_settings', array( 'roles' => array( 'editor', 'author' ) ) );
		get_role( 'author' )->remove_cap( 'edit_posts' );

		// Called with roles the setting would no longer offer, as a stored value from before the change.
		wpfair_redirect_sync_roles( array( 'editor', 'author', 'subscriber' ) );

		$this->assertTrue( get_role( 'editor' )->has_cap( 'wpfair_redirect_manage' ) );
		$this->assertFalse( get_role( 'author' )->has_cap( 'wpfair_redirect_manage' ) );
		$this->assertFalse( get_role( 'subscriber' )->has_cap( 'wpfair_redirect_manage' ) );
	}

	public function test_reconcile_writes_only_on_a_difference(): void {
		update_option( 'wpfair_redirect_settings', array( 'roles' => array( 'editor' ) ) );
		$writes = 0;
		$count  = static function ( $value ) use ( &$writes ) {
			++$writes;
			return $value;
		};
		add_filter( 'pre_update_option_' . wp_roles()->role_key, $count );

		wpfair_redirect_reconcile_roles();
		$this->assertSame( 0, $writes );

		// An administrator without the capability is left alone too: no write, no change.
		get_role( 'administrator' )->remove_cap( 'wpfair_redirect_manage' );
		$writes = 0;
		wpfair_redirect_reconcile_roles();
		$this->assertSame( 0, $writes );
		$this->assertFalse( get_role( 'administrator' )->has_cap( 'wpfair_redirect_manage' ) );
		get_role( 'administrator' )->add_cap( 'wpfair_redirect_manage' );

		get_role( 'author' )->add_cap( 'wpfair_redirect_manage' );
		$writes = 0;
		wpfair_redirect_reconcile_roles();
		$this->assertGreaterThan( 0, $writes );
		remove_filter( 'pre_update_option_' . wp_roles()->role_key, $count );
	}

	public function test_every_cli_subcommand_needs_the_capability(): void {
		wp_set_current_user( 0 );
		$cli   = new CLI();
		$calls = array(
			'list_'        => array( array(), array() ),
			'get'          => array( array( '1' ), array() ),
			'add'          => array( array( '/a', '/b' ), array() ),
			'update'       => array( array( '1' ), array() ),
			'delete'       => array( array( '1' ) ),
			'enable'       => array( array( '1' ) ),
			'disable'      => array( array( '1' ) ),
			'test'         => array( array( '/a' ) ),
			'check'        => array( array(), array() ),
			'import'       => array( array( 'redirection' ), array() ),
			'export'       => array( array(), array() ),
			'errors'       => array( array( 'clear' ), array() ),
			'broken_links' => array( array( 'scan' ), array() ),
			'flush_cache'  => array(),
		);
		foreach ( $calls as $method => $args ) {
			try {
				$cli->$method( ...$args );
				$this->fail( "$method ran without the capability." );
			} catch ( RuntimeException $e ) {
				$this->assertStringContainsString( '--user=admin', $e->getMessage(), $method );
			}
		}
		$this->assertSame( array(), WP_CLI::$out, 'Nothing ran.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$cli->flush_cache();
		$this->assertStringStartsWith( 'Success: Cache rebuilt', WP_CLI::$out[0] );
	}
}
