<?php
/**
 * Automatic redirects when a permalink changes: posts, pages with children, terms, rename back, chains,
 * and the notices.
 *
 * @package Fair\Redirect
 */

use Fair\Redirect\Auto_Redirects;
use Fair\Redirect\Health;
use Fair\Redirect\Matcher;
use Fair\Redirect\Redirect_Store;

/**
 * Tests for src/class-auto-redirects.php.
 */
class Test_Auto_Redirects extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		// Taxonomies register their permalink structure when they are created.
		create_initial_taxonomies();
		Redirect_Store::rebuild();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		fair_redirect_grant_capability();
	}

	/**
	 * Target of a path for a visitor on a 404.
	 *
	 * @param string $path Path.
	 */
	private function target( string $path ): ?string {
		$match = Matcher::find( $path, Health::visitor( array( 'not_found' => true ) ) );
		return $match ? $match['url'] : null;
	}

	/**
	 * Renames a post.
	 *
	 * @param int    $id   Post ID.
	 * @param string $slug New slug.
	 */
	private function rename( int $id, string $slug ): void {
		wp_update_post(
			array(
				'ID'        => $id,
				'post_name' => $slug,
			)
		);
	}

	public function test_a_renamed_post_redirects_from_the_old_url(): void {
		$post = self::factory()->post->create( array( 'post_name' => 'before' ) );
		$this->rename( $post, 'after' );
		$this->assertSame( home_url( '/after/' ), $this->target( '/before/' ) );
		$this->assertSame( 'auto', Redirect_Store::query()[0]['origin'] );
	}

	public function test_the_redirect_never_hides_a_live_page(): void {
		$post = self::factory()->post->create( array( 'post_name' => 'before' ) );
		$this->rename( $post, 'after' );
		$match = Matcher::find( '/before/', Health::visitor( array( 'not_found' => false ) ) );
		$this->assertNull( $match );
	}

	public function test_children_of_a_renamed_page_redirect_too(): void {
		$parent = self::factory()->post->create(
			array(
				'post_type' => 'page',
				'post_name' => 'parent',
			)
		);
		$child  = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'child',
				'post_parent' => $parent,
			)
		);
		$this->rename( $parent, 'renamed' );
		$this->assertSame( get_permalink( $child ), $this->target( '/parent/child/' ) );
	}

	public function test_renaming_back_removes_the_redirect(): void {
		$post = self::factory()->post->create( array( 'post_name' => 'first' ) );
		$this->rename( $post, 'second' );
		$this->rename( $post, 'first' );
		$sources = array_column( Redirect_Store::query(), 'source' );
		$this->assertNotContains( '/first/', $sources );
		$this->assertContains( '/second/', $sources );
	}

	public function test_redirects_to_the_old_url_follow_the_post(): void {
		$post   = self::factory()->post->create( array( 'post_name' => 'old-target' ) );
		$manual = Redirect_Store::insert(
			array(
				'source' => '/legacy',
				'target' => '/old-target/',
			)
		);
		$this->rename( $post, 'new-target' );
		$this->assertSame( 'post', Redirect_Store::get( $manual )['target_type'] );
		$this->assertSame( home_url( '/new-target/' ), $this->target( '/legacy' ) );
		$this->assertCount( 1, Health::trace( '/legacy' )['steps'], 'No chain.' );
	}

	public function test_a_renamed_term_redirects(): void {
		$term = self::factory()->category->create( array( 'slug' => 'news' ) );
		wp_update_term( $term, 'category', array( 'slug' => 'updates' ) );
		$this->assertSame( get_term_link( $term ), $this->target( '/category/news/' ) );
	}

	public function test_drafts_and_the_setting_turn_it_off(): void {
		$draft = self::factory()->post->create(
			array(
				'post_name'   => 'draft',
				'post_status' => 'draft',
			)
		);
		$this->rename( $draft, 'draft-2' );
		update_option( 'fair_redirect_settings', array( 'auto_posts' => false ) );
		$post = self::factory()->post->create( array( 'post_name' => 'off' ) );
		$this->rename( $post, 'off-2' );
		$this->assertSame( 0, Redirect_Store::count() );
	}

	public function test_notice_with_undo_after_a_rename(): void {
		$post = self::factory()->post->create( array( 'post_name' => 'with-notice' ) );
		$this->rename( $post, 'renamed-notice' );
		$notices = Auto_Redirects::take_notices();
		$this->assertSame( 'created', $notices[0]['type'] );
		$text = Auto_Redirects::describe( $notices[0] );
		// Both URLs, and an action that says what it does (#109).
		$this->assertSame( '/with-notice/ now redirects to /renamed-notice/.', $text['message'] );
		$this->assertSame( 'Remove redirect', $text['actions'][0]['label'] );
		// WordPress keeps the old slug and would redirect from it itself (wp_old_slug_redirect()).
		$this->go_to( '/with-notice/' );
		$this->assertSame( $post, _find_post_by_old_slug( 'post' ) );
		$this->assertSame( 1, Auto_Redirects::undo_for( $notices[0]['ids'] ) );
		$this->assertSame( 0, Redirect_Store::count() );
		// Now nothing leads there: the old URL answers 404.
		$this->go_to( '/with-notice/' );
		$this->assertTrue( is_404() );
		$this->assertSame( 0, _find_post_by_old_slug( 'post' ) );
	}

	public function test_undo_removes_exactly_one_change_including_children(): void {
		$parent = self::factory()->post->create(
			array(
				'post_type' => 'page',
				'post_name' => 'p1',
			)
		);
		self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_name'   => 'child',
				'post_parent' => $parent,
			)
		);
		$this->rename( $parent, 'p2' );
		Auto_Redirects::take_notices();
		$this->rename( $parent, 'p3' );
		$second = Auto_Redirects::take_notices()[0];
		$this->assertSame( 2, $second['count'], 'Parent and child.' );
		$this->assertSame( '/p2/ now redirects to /p3/, and 1 page below it too.', Auto_Redirects::describe( $second )['message'] );
		$this->assertSame( 'Remove redirects', Auto_Redirects::describe( $second )['actions'][0]['label'] );
		$this->assertSame( 2, Auto_Redirects::undo_for( $second['ids'] ) );
		$sources = array_column( Redirect_Store::query(), 'source' );
		sort( $sources );
		$this->assertSame( array( '/p1/', '/p1/child/' ), $sources, 'The first change stays.' );
	}

	public function test_trash_leaves_a_notice_with_redirect_and_gone(): void {
		$post = self::factory()->post->create(
			array(
				'post_name'  => 'to-trash',
				'post_title' => 'To trash',
			)
		);
		wp_trash_post( $post );
		$notices = Auto_Redirects::take_notices();
		$this->assertSame( '/to-trash/', $notices[0]['path'] );
		$this->assertCount( 2, Auto_Redirects::describe( $notices[0] )['actions'] );
	}
}
