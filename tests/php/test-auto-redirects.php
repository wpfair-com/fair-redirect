<?php
/**
 * Automatic redirects when a permalink changes: posts, pages with children, terms, rename back, chains,
 * and the notices.
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Auto_Redirects;
use Wpfair\Redirect\Error_Store;
use Wpfair\Redirect\Health;
use Wpfair\Redirect\Matcher;
use Wpfair\Redirect\Redirect_Store;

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
		wpfair_redirect_grant_capability();
	}

	public function tear_down(): void {
		Auto_Redirects::$max_children = 500;
		parent::tear_down();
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
		Error_Store::record( '/parent/child/' );
		$rebuilds = 0;
		add_action(
			'wpfair_redirect_redirects_changed',
			static function () use ( &$rebuilds ) {
				++$rebuilds;
			}
		);
		$this->rename( $parent, 'renamed' );
		$this->assertSame( get_permalink( $child ), $this->target( '/parent/child/' ) );
		$this->assertSame( 1, $rebuilds, 'One cache rebuild for the parent and its children (#194).' );
		$this->assertSame( 'fixed', Error_Store::query()[0]['status'], 'The 404 entry of the old child URL is fixed.' );
	}

	public function test_children_beyond_the_limit_get_a_notice_instead_of_a_redirect(): void {
		Auto_Redirects::$max_children = 2;
		$parent                       = self::factory()->post->create(
			array(
				'post_type' => 'page',
				'post_name' => 'parent',
			)
		);
		$children                     = self::factory()->post->create_many(
			3,
			array(
				'post_type'   => 'page',
				'post_parent' => $parent,
			)
		);
		self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_parent' => $children[0],
			)
		);
		wp_update_post(
			array(
				'ID'           => $parent,
				'post_content' => 'Same URL.',
			)
		);
		$this->assertSame( array(), Auto_Redirects::take_notices(), 'No notice while the URL stays.' );

		$this->rename( $parent, 'renamed' );
		$notices = Auto_Redirects::take_notices();
		$this->assertSame( 3, $notices[0]['count'], 'The page and 2 of its 4 descendants.' );
		$this->assertSame( 'skipped', $notices[1]['type'] );
		$this->assertSame( 2, $notices[1]['count'] );
		$text = Auto_Redirects::describe( $notices[1] );
		$this->assertStringContainsString( '2 pages below /parent/ got no redirect', $text['message'] );
		$this->assertStringContainsString( 'from /parent/* to /renamed/*', $text['message'] );
		$this->assertStringContainsString( 'source=%2Fparent%2F%2A&target=%2Frenamed%2F%2A', $text['actions'][0]['url'] );
	}

	public function test_children_of_a_renamed_front_page_beyond_the_limit_get_the_notice_too(): void {
		Auto_Redirects::$max_children = 1;
		$home                         = self::factory()->post->create(
			array(
				'post_type' => 'page',
				'post_name' => 'home',
			)
		);
		self::factory()->post->create_many(
			2,
			array(
				'post_type'   => 'page',
				'post_parent' => $home,
			)
		);
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $home );

		$this->rename( $home, 'start' );
		$notices = wp_list_pluck( Auto_Redirects::take_notices(), 'to', 'type' );
		$this->assertSame( '/start/', $notices['skipped'] ?? null, 'The front page stays at /, its children move.' );
	}

	public function test_a_front_page_among_the_children_does_not_hide_the_notice(): void {
		Auto_Redirects::$max_children = 1;
		$parent                       = self::factory()->post->create(
			array(
				'post_type' => 'page',
				'post_name' => 'parent',
			)
		);
		$children                     = self::factory()->post->create_many(
			2,
			array(
				'post_type'   => 'page',
				'post_parent' => $parent,
			)
		);
		update_option( 'show_on_front', 'page' );
		// Whichever child comes first, the one at / is among them.
		foreach ( $children as $child ) {
			update_option( 'page_on_front', $child );
			$this->rename( $parent, 'renamed-' . $child );
			$notices = wp_list_pluck( Auto_Redirects::take_notices(), 'to', 'type' );
			$this->assertSame( '/renamed-' . $child . '/', $notices['skipped'] ?? null );
		}
	}

	public function test_a_content_only_save_does_not_rebuild_the_cache(): void {
		$post     = self::factory()->post->create( array( 'post_name' => 'same' ) );
		$rebuilds = 0;
		add_action(
			'wpfair_redirect_redirects_changed',
			static function () use ( &$rebuilds ) {
				++$rebuilds;
			}
		);
		wp_update_post(
			array(
				'ID'           => $post,
				'post_content' => 'New text, same URL.',
			)
		);
		$this->assertSame( 0, $rebuilds, 'Saving without a new permalink writes no redirect, so no rebuild (#194).' );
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

	public function test_paths_below_a_renamed_term_follow_without_chains_or_loops(): void {
		$term = self::factory()->category->create( array( 'slug' => 'news' ) );
		wp_update_term( $term, 'category', array( 'slug' => 'updates' ) );
		$this->assertSame( home_url( '/category/updates/page/2/' ), $this->target( '/category/news/page/2/' ) );
		$this->assertSame( home_url( '/category/updates/feed/' ), $this->target( '/category/news/feed/' ) );
		// A second rename moves the target of the first wildcard along: one hop.
		wp_update_term( $term, 'category', array( 'slug' => 'latest' ) );
		$this->assertSame( home_url( '/category/latest/page/2/' ), $this->target( '/category/news/page/2/' ) );
		$this->assertSame( home_url( '/category/latest/page/2/' ), $this->target( '/category/updates/page/2/' ) );
		// Back to the first slug: no wildcard leads from /category/news/ any more, the others lead to it.
		wp_update_term( $term, 'category', array( 'slug' => 'news' ) );
		$this->assertNull( $this->target( '/category/news/page/2/' ) );
		$this->assertSame( home_url( '/category/news/page/2/' ), $this->target( '/category/latest/page/2/' ) );
		$this->assertSame( home_url( '/category/news/page/2/' ), $this->target( '/category/updates/page/2/' ) );
		$this->assertCount( 2, Redirect_Store::query( array( 'match_type' => 'wildcard' ) ) );
	}

	public function test_a_rename_back_moves_the_wildcards_when_the_exact_redirect_exists(): void {
		$term = self::factory()->category->create( array( 'slug' => 'news' ) );
		wp_update_term( $term, 'category', array( 'slug' => 'updates' ) );
		// A redirect from the path the term leaves next exists already, so no exact one is inserted.
		Redirect_Store::insert(
			array(
				'source'      => '/category/updates/',
				'target_type' => 'url',
				'target'      => '/elsewhere/',
				'status_code' => 301,
			)
		);
		wp_update_term( $term, 'category', array( 'slug' => 'news' ) );
		$this->assertNull( $this->target( '/category/news/page/2/' ), 'No wildcard loops from the current path.' );
		$this->assertSame( home_url( '/category/news/page/2/' ), $this->target( '/category/updates/page/2/' ) );
	}

	public function test_drafts_and_the_setting_turn_it_off(): void {
		$draft = self::factory()->post->create(
			array(
				'post_name'   => 'draft',
				'post_status' => 'draft',
			)
		);
		$this->rename( $draft, 'draft-2' );
		update_option( 'wpfair_redirect_settings', array( 'auto_posts' => false ) );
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

	public function test_remove_redirect_needs_the_right_to_edit_the_post(): void {
		$post = self::factory()->post->create( array( 'post_name' => 'not-yours' ) );
		$this->rename( $post, 'still-not-yours' );
		$ids = Auto_Redirects::take_notices()[0]['ids'];
		// An author with the plugin's capability may manage redirects, but not edit someone else's post.
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		get_user_by( 'id', $author )->add_cap( 'wpfair_redirect_manage' );
		wp_set_current_user( $author );
		$this->assertTrue( current_user_can( 'wpfair_redirect_manage' ) );
		$this->assertSame( 0, Auto_Redirects::undo_for( $ids ) );
		$this->assertSame( 1, Redirect_Store::count() );
		$this->assertSame( array( 'not-yours' ), get_post_meta( $post, '_wp_old_slug', false ) );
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

	public function test_the_old_url_of_a_trashed_post_answers_404_not_a_redirect_to_it(): void {
		$post = self::factory()->post->create( array( 'post_name' => 'trash-before' ) );
		$this->rename( $post, 'trash-after' );
		wp_trash_post( $post );
		// Neither wpfair Redirect nor WordPress' old slug leads to the hidden post (/?p=123, a 404 itself, #183).
		$this->assertNull( $this->target( '/trash-before/' ) );
		$this->go_to( '/trash-before/' );
		$this->assertTrue( is_404() );
		$this->assertSame( $post, _find_post_by_old_slug( 'post' ), 'WordPress still finds the post by its old slug.' );
		$this->assertSame( 0, apply_filters( 'old_slug_redirect_post_id', $post ) );
		// Restored, the old URL leads to it again: the slug and the redirect stayed.
		wp_untrash_post( $post );
		wp_publish_post( $post );
		$this->assertSame( $post, apply_filters( 'old_slug_redirect_post_id', $post ) );
		$this->assertSame( home_url( '/trash-after/' ), $this->target( '/trash-before/' ) );
	}

	public function test_the_old_slug_of_a_draft_leads_only_those_who_may_read_it(): void {
		$post = self::factory()->post->create( array( 'post_name' => 'draft-before' ) );
		$this->rename( $post, 'draft-after' );
		wp_update_post(
			array(
				'ID'          => $post,
				'post_status' => 'draft',
			)
		);
		$this->assertSame( $post, apply_filters( 'old_slug_redirect_post_id', $post ), 'An editor may preview it.' );
		wp_set_current_user( 0 );
		$this->assertSame( 0, apply_filters( 'old_slug_redirect_post_id', $post ) );
	}

	public function test_remove_redirect_finds_an_encoded_old_slug(): void {
		$post = self::factory()->post->create( array( 'post_name' => '東京' ) );
		$this->rename( $post, 'tokyo' );
		// WordPress stores the slug encoded; the redirect keeps the decoded path.
		$this->assertSame( array( '%e6%9d%b1%e4%ba%ac' ), get_post_meta( $post, '_wp_old_slug', false ) );
		Auto_Redirects::undo_for( Auto_Redirects::take_notices()[0]['ids'] );
		$this->assertSame( array(), get_post_meta( $post, '_wp_old_slug', false ) );
	}

	public function test_remove_redirect_finds_the_old_slug_behind_a_permalink_suffix(): void {
		$this->set_permalink_structure( '/%postname%.html' );
		$post = self::factory()->post->create( array( 'post_name' => 'before' ) );
		add_post_meta( $post, '_wp_old_slug', 'unrelated' );
		$this->rename( $post, 'after' );
		$notice = Auto_Redirects::take_notices()[0];
		$this->assertSame( '/before.html now redirects to /after.html.', Auto_Redirects::describe( $notice )['message'] );
		Auto_Redirects::undo_for( $notice['ids'] );
		// Only the slug of this change; another old slug of the post stays.
		$this->assertSame( array( 'unrelated' ), get_post_meta( $post, '_wp_old_slug', false ) );
	}

	public function test_a_url_wordpress_still_redirects_gets_a_notice_with_gone(): void {
		$answer = static fn() => array(
			'headers'  => array( 'location' => home_url( '/issue-newer/' ) ),
			'body'     => '',
			'response' => array(
				'code'    => 301,
				'message' => 'Moved Permanently',
			),
			'cookies'  => array(),
		);
		add_filter( 'pre_http_request', $answer );
		$this->assertSame( 1, Auto_Redirects::still_redirected( array( '/issue-new/' ) ) );
		remove_filter( 'pre_http_request', $answer );
		$notice = Auto_Redirects::take_notices()[0];
		$text   = Auto_Redirects::describe( $notice );
		$this->assertStringContainsString( 'WordPress itself still sends /issue-new/ to /issue-newer/', $text['message'] );
		$this->assertSame( 'Mark as gone (410)', $text['actions'][0]['label'] );

		// A URL that answers 404 leaves nothing to say.
		$missing = static fn() => array(
			'headers'  => array(),
			'body'     => '',
			'response' => array(
				'code'    => 404,
				'message' => 'Not Found',
			),
			'cookies'  => array(),
		);
		add_filter( 'pre_http_request', $missing );
		$this->assertSame( 0, Auto_Redirects::still_redirected( array( '/alpha/' ) ) );
		remove_filter( 'pre_http_request', $missing );
	}

	public function test_remove_redirect_finds_the_old_slug_when_the_date_changed_too(): void {
		$this->set_permalink_structure( '/%year%/%monthnum%/%day%/%postname%/' );
		$post = self::factory()->post->create(
			array(
				'post_name' => 'before',
				'post_date' => '2026-11-10 10:00:00',
			)
		);
		wp_update_post(
			array(
				'ID'            => $post,
				'post_name'     => 'after',
				'post_date'     => '2026-11-11 10:00:00',
				'post_date_gmt' => '2026-11-11 10:00:00',
			)
		);
		$notice = Auto_Redirects::take_notices()[0];
		$this->assertSame( '/2026/11/10/before/ now redirects to /2026/11/11/after/.', Auto_Redirects::describe( $notice )['message'] );
		// The notice remembers the exact slug, and its link carries it.
		$this->assertSame( array( 'before' ), array_values( $notice['slugs'] ) );
		$this->assertStringContainsString( 'slugs', Auto_Redirects::describe( $notice )['actions'][0]['url'] );
		Auto_Redirects::undo_for( $notice['ids'], $notice['slugs'] );
		$this->assertNotContains( 'before', get_post_meta( $post, '_wp_old_slug', false ) );
	}

	public function test_undo_takes_only_slug_characters(): void {
		$this->assertSame(
			array(
				4 => 'caf%c3%a9',
				5 => 'old_slug-2',
			),
			Auto_Redirects::slugs(
				array(
					'3' => "before\n",
					'4' => 'caf%c3%a9',
					'5' => 'old_slug-2',
					'6' => 'Upper',
					'7' => array( 'x' ),
					'8' => '',
				)
			)
		);
	}
}
