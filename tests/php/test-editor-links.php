<?php
/**
 * Short links where people write (#59): the block editor button and the admin bar entry.
 *
 * @package Fair\Redirect
 */

use Fair\Redirect\Editor_Links;

/**
 * Tests for src/class-editor-links.php.
 */
class Test_Editor_Links extends WP_UnitTestCase {

	public function tear_down(): void {
		wp_dequeue_script( 'fair-redirect-short-links' );
		wp_deregister_script( 'fair-redirect-short-links' );
		wp_dequeue_style( 'fair-redirect-short-links' );
		wp_dequeue_script( 'fair-redirect-link-jump' );
		wp_deregister_script( 'fair-redirect-link-jump' );
		unset( $_GET['fair-redirect-link'], $_GET['post'] );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_the_button_loads_only_for_users_who_manage_redirects(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		Editor_Links::script();
		$this->assertFalse( wp_script_is( 'fair-redirect-short-links', 'enqueued' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( 'fair_redirect_settings', array( 'short_prefix' => 'out' ) );
		Editor_Links::script();
		$this->assertTrue( wp_script_is( 'fair-redirect-short-links', 'enqueued' ) );
		$data = wp_scripts()->get_data( 'fair-redirect-short-links', 'data' );
		$this->assertStringContainsString( '"base":"' . home_url( '/out/' ) . '"', $data );
		$this->assertStringContainsString( '"sponsored":"1"', $data, 'Sponsored by default.' );
		$this->assertStringContainsString( '"createAndInsert":"Create and insert"', $data, 'Texts come translated from PHP.' );
	}

	public function test_the_jump_to_a_broken_link_loads_only_with_a_link_and_for_users_who_manage_redirects(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Editor_Links::link_jump();
		$this->assertFalse( wp_script_is( 'fair-redirect-link-jump', 'enqueued' ), 'Not without a link.' );

		$_GET['fair-redirect-link'] = 'http://example.org/lost-page/';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		Editor_Links::link_jump();
		$this->assertFalse( wp_script_is( 'fair-redirect-link-jump', 'enqueued' ), 'Not for an editor without the capability.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Editor_Links::link_jump();
		$this->assertTrue( wp_script_is( 'fair-redirect-link-jump', 'enqueued' ) );
		$data = wp_scripts()->get_data( 'fair-redirect-link-jump', 'data' );
		$this->assertStringContainsString( '"url":"http://example.org/lost-page/"', $data );
		$this->assertStringContainsString( '"found":"The broken link is in the selected block."', $data );
	}

	public function test_the_classic_editor_gets_the_jump_with_the_post_and_its_permalink(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$post                       = self::factory()->post->create();
		$_GET['fair-redirect-link'] = 'http://example.org/lost-page/';
		$_GET['post']               = (string) $post;

		set_current_screen( 'post' );
		get_current_screen()->is_block_editor( true );
		Editor_Links::link_jump_classic();
		$this->assertFalse( wp_script_is( 'fair-redirect-link-jump', 'enqueued' ), 'Not on the block editor screen: link_jump() serves it.' );

		get_current_screen()->is_block_editor( false );
		Editor_Links::link_jump_classic();
		$this->assertTrue( wp_script_is( 'fair-redirect-link-jump', 'enqueued' ) );
		$this->assertSame( array(), wp_scripts()->registered['fair-redirect-link-jump']->deps, 'No block editor packages in the Classic Editor.' );
		$data = wp_scripts()->get_data( 'fair-redirect-link-jump', 'data' );
		$this->assertStringContainsString( '"editor":"classic"', $data );
		$this->assertStringContainsString( '"post":"' . $post . '"', $data );
		$this->assertStringContainsString( '"base":"' . get_permalink( $post ) . '"', $data );
		$this->assertStringContainsString( 'not in the content of this post', $data );
	}

	public function test_the_classic_jump_stays_off_other_screens(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['fair-redirect-link'] = 'http://example.org/lost-page/';
		set_current_screen( 'edit-post' );
		Editor_Links::link_jump_classic();
		$this->assertFalse( wp_script_is( 'fair-redirect-link-jump', 'enqueued' ) );
	}

	public function test_without_elementor_the_editor_opens_as_it_is(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['fair-redirect-link'] = 'http://example.org/lost-page/';
		$_GET['post']               = (string) self::factory()->post->create();
		$_GET['action']             = 'edit';
		$redirected                 = false;
		$catch                      = function () use ( &$redirected ) {
			$redirected = true;
			return false;
		};
		add_filter( 'wp_redirect', $catch );
		Editor_Links::to_elementor();
		remove_filter( 'wp_redirect', $catch );
		unset( $_GET['action'] );
		$this->assertFalse( $redirected );
	}

	public function test_the_jump_drops_a_url_that_is_not_one(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['fair-redirect-link'] = 'javascript:alert(1)';
		Editor_Links::link_jump();
		$this->assertFalse( wp_script_is( 'fair-redirect-link-jump', 'enqueued' ) );
	}

	public function test_sponsored_follows_the_setting(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( 'fair_redirect_settings', array( 'short_sponsored' => false ) );
		Editor_Links::script();
		$this->assertStringContainsString( '"sponsored":""', wp_scripts()->get_data( 'fair-redirect-short-links', 'data' ) );
	}

	public function test_the_admin_bar_offers_a_new_short_link_to_users_who_manage_redirects(): void {
		require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
		foreach ( array(
			'editor'        => false,
			'administrator' => true,
		) as $role => $expected ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$bar = new WP_Admin_Bar();
			$bar->add_node(
				array(
					'id'    => 'new-content',
					'title' => 'New',
				)
			);
			Editor_Links::admin_bar( $bar );
			$node = $bar->get_node( 'fair-redirect-short-link' );
			$this->assertSame( $expected, null !== $node, $role );
			if ( $node ) {
				$this->assertSame( 'new-content', $node->parent );
				$this->assertStringEndsWith( 'admin.php?page=fair-redirect-wp-admin&tab=links&create=1', $node->href );
			}
		}
	}
}
