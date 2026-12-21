<?php
/**
 * Short links where people write (#59): the block editor button and the admin bar entry.
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Editor_Links;

require_once __DIR__ . '/elementor-stub.php';

/**
 * Tests for src/class-editor-links.php.
 */
class Test_Editor_Links extends WP_UnitTestCase {

	public function tear_down(): void {
		wp_dequeue_script( 'wpfair-redirect-short-links' );
		wp_deregister_script( 'wpfair-redirect-short-links' );
		wp_dequeue_style( 'wpfair-redirect-short-links' );
		wp_dequeue_script( 'wpfair-redirect-link-jump' );
		wp_deregister_script( 'wpfair-redirect-link-jump' );
		unset( $_GET['wpfair-redirect-link'], $_GET['post'] );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_the_button_loads_only_for_users_who_manage_redirects(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		Editor_Links::script();
		$this->assertFalse( wp_script_is( 'wpfair-redirect-short-links', 'enqueued' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( 'wpfair_redirect_settings', array( 'short_prefix' => 'out' ) );
		Editor_Links::script();
		$this->assertTrue( wp_script_is( 'wpfair-redirect-short-links', 'enqueued' ) );
		$data = wp_scripts()->get_data( 'wpfair-redirect-short-links', 'data' );
		$this->assertStringContainsString( '"base":"' . home_url( '/out/' ) . '"', $data );
		$this->assertStringContainsString( '"sponsored":"1"', $data, 'Sponsored by default.' );
		$this->assertStringContainsString( '"createAndInsert":"Create and insert"', $data, 'Texts come translated from PHP.' );
	}

	public function test_the_jump_to_a_broken_link_loads_only_with_a_link_and_for_users_who_manage_redirects(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Editor_Links::link_jump();
		$this->assertFalse( wp_script_is( 'wpfair-redirect-link-jump', 'enqueued' ), 'Not without a link.' );

		$_GET['wpfair-redirect-link'] = 'http://example.org/lost-page/';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		Editor_Links::link_jump();
		$this->assertFalse( wp_script_is( 'wpfair-redirect-link-jump', 'enqueued' ), 'Not for an editor without the capability.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Editor_Links::link_jump();
		$this->assertTrue( wp_script_is( 'wpfair-redirect-link-jump', 'enqueued' ) );
		$data = wp_scripts()->get_data( 'wpfair-redirect-link-jump', 'data' );
		$this->assertStringContainsString( '"url":"http://example.org/lost-page/"', $data );
		$this->assertStringContainsString( '"found":"The broken link is in the selected block."', $data );
		$this->assertStringContainsString( '"named":"The broken link \\"%s\\" is in the selected block."', $data );
	}

	public function test_the_classic_editor_gets_the_jump_with_the_post_and_its_permalink(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$post                         = self::factory()->post->create();
		$_GET['wpfair-redirect-link'] = 'http://example.org/lost-page/';
		$_GET['post']                 = (string) $post;

		set_current_screen( 'post' );
		get_current_screen()->is_block_editor( true );
		Editor_Links::link_jump_classic();
		$this->assertFalse( wp_script_is( 'wpfair-redirect-link-jump', 'enqueued' ), 'Not on the block editor screen: link_jump() serves it.' );

		get_current_screen()->is_block_editor( false );
		Editor_Links::link_jump_classic();
		$this->assertTrue( wp_script_is( 'wpfair-redirect-link-jump', 'enqueued' ) );
		$this->assertSame( array(), wp_scripts()->registered['wpfair-redirect-link-jump']->deps, 'No block editor packages in the Classic Editor.' );
		$data = wp_scripts()->get_data( 'wpfair-redirect-link-jump', 'data' );
		$this->assertStringContainsString( '"editor":"classic"', $data );
		$this->assertStringContainsString( '"post":"' . $post . '"', $data );
		$this->assertStringContainsString( '"base":"' . get_permalink( $post ) . '"', $data );
		$this->assertStringContainsString( 'not in the content of this post', $data );
	}

	public function test_the_classic_jump_stays_off_other_screens(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['wpfair-redirect-link'] = 'http://example.org/lost-page/';
		set_current_screen( 'edit-post' );
		Editor_Links::link_jump_classic();
		$this->assertFalse( wp_script_is( 'wpfair-redirect-link-jump', 'enqueued' ) );
	}

	/**
	 * Runs to_elementor() for a post and returns where it redirected, or '' for no redirect.
	 *
	 * @param int $post Post ID.
	 */
	private function elementor_redirect( int $post ): string {
		$_GET['wpfair-redirect-link'] = 'http://example.org/lost page/?a=1&b=2';
		$_GET['post']                 = (string) $post;
		$_GET['action']               = 'edit';
		// to_elementor() exits after the redirect, so the filter leaves it with the location.
		$catch = static function ( $location ) {
			throw new RuntimeException( $location ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test only.
		};
		add_filter( 'wp_redirect', $catch );
		try {
			Editor_Links::to_elementor();
			return '';
		} catch ( RuntimeException $redirect ) {
			return $redirect->getMessage();
		} finally {
			remove_filter( 'wp_redirect', $catch );
			unset( $_GET['action'] );
		}
	}

	public function test_a_post_not_built_with_elementor_opens_as_it_is(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( '', $this->elementor_redirect( self::factory()->post->create() ) );
	}

	public function test_an_elementor_post_opens_in_elementor_with_the_broken_url(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$post = self::factory()->post->create();
		update_post_meta( $post, '_elementor_edit_mode', 'builder' );
		$location = $this->elementor_redirect( $post );
		$this->assertStringStartsWith( admin_url( 'post.php' ), $location );
		wp_parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );
		$this->assertSame( (string) $post, $query['post'] );
		$this->assertSame( 'elementor', $query['action'] );
		$this->assertSame( esc_url_raw( 'http://example.org/lost page/?a=1&b=2' ), $query['wpfair-redirect-link'], 'The URL survives the redirect whole.' );
	}

	public function test_an_elementor_post_the_user_cannot_edit_opens_as_it_is(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$post   = self::factory()->post->create( array( 'post_author' => self::factory()->user->create( array( 'role' => 'author' ) ) ) );
		update_post_meta( $post, '_elementor_edit_mode', 'builder' );
		get_userdata( $author )->add_cap( 'wpfair_redirect_manage' );
		wp_set_current_user( $author );
		$this->assertTrue( current_user_can( 'wpfair_redirect_manage' ) );
		$this->assertFalse( current_user_can( 'edit_post', $post ) );
		$this->assertSame( '', $this->elementor_redirect( $post ) );
	}

	public function test_the_jump_drops_a_url_that_is_not_one(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['wpfair-redirect-link'] = 'javascript:alert(1)';
		Editor_Links::link_jump();
		$this->assertFalse( wp_script_is( 'wpfair-redirect-link-jump', 'enqueued' ) );
	}

	public function test_sponsored_follows_the_setting(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( 'wpfair_redirect_settings', array( 'short_sponsored' => false ) );
		Editor_Links::script();
		$this->assertStringContainsString( '"sponsored":""', wp_scripts()->get_data( 'wpfair-redirect-short-links', 'data' ) );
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
			$node = $bar->get_node( 'wpfair-redirect-short-link' );
			$this->assertSame( $expected, null !== $node, $role );
			if ( $node ) {
				$this->assertSame( 'new-content', $node->parent );
				$this->assertStringEndsWith( 'admin.php?page=wpfair-redirect-wp-admin&tab=links&create=1', $node->href );
			}
		}
	}
}
