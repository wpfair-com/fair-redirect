<?php
/**
 * Automatic redirects (#9): when the URL of published content changes, the old URL redirects to the
 * content. The redirect targets the post or term, not a URL, so later changes need no new redirect and no
 * chain appears; it carries the condition "only when the page does not exist", so it never hides content
 * that takes over the old URL. Changing the URL back removes it.
 *
 * Trashing or deleting published content leaves a notice with one action each: redirect the URL, or
 * answer 410 Gone.
 *
 * @package Fair\Redirect
 */

namespace Fair\Redirect;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks for posts and terms.
 */
class Auto_Redirects {

	/**
	 * Paths of posts before the update, post ID => path.
	 *
	 * @var array<int,string>
	 */
	private static array $old_posts = array();

	/**
	 * Paths of terms before the update, term ID => path.
	 *
	 * @var array<int,string>
	 */
	private static array $old_terms = array();

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_action( 'pre_post_update', array( self::class, 'before_post' ) );
		add_action( 'post_updated', array( self::class, 'after_post' ), 10, 3 );
		add_action( 'edit_terms', array( self::class, 'before_term' ), 10, 2 );
		add_action( 'edited_term', array( self::class, 'after_term' ), 10, 3 );
		add_action( 'wp_trash_post', array( self::class, 'removed_post' ) );
		add_action( 'before_delete_post', array( self::class, 'removed_post' ) );
		add_action( 'admin_notices', array( self::class, 'notices' ) );
		add_action( 'admin_post_fair_redirect_gone', array( self::class, 'mark_gone' ) );
		add_action( 'admin_post_fair_redirect_undo', array( self::class, 'undo' ) );
		add_action( 'enqueue_block_editor_assets', array( self::class, 'editor_script' ) );
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * Whether posts of a type get automatic redirects.
	 *
	 * @param string $type Post type.
	 */
	private static function watched( string $type ): bool {
		$object = get_post_type_object( $type );
		return $object && $object->public && 'attachment' !== $type;
	}

	/**
	 * Path of a URL of this site.
	 *
	 * @param string $url URL.
	 */
	private static function path( string $url ): string {
		$parts = Path::split( $url );
		return $parts['path'] . ( '' !== $parts['query'] ? '?' . $parts['query'] : '' );
	}

	/**
	 * Remembers the paths of a post and its published descendants before an update.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function before_post( int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! fair_redirect_get_settings()['auto_posts'] || ! $post || 'publish' !== $post->post_status || ! self::watched( $post->post_type ) || wp_is_post_revision( $post ) ) {
			return;
		}
		self::$old_posts[ $post->ID ] = self::path( (string) get_permalink( $post ) );
		if ( is_post_type_hierarchical( $post->post_type ) ) {
			$parents = array( $post->ID );
			for ( $depth = 0; $depth < 5 && $parents; $depth++ ) {
				$parents = get_posts(
					array(
						'post_type'       => $post->post_type,
						'post_status'     => 'publish',
						'post_parent__in' => $parents,
						'posts_per_page'  => 500, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- bounded: descendants whose URL changes with the parent.
						'fields'          => 'ids',
						'no_found_rows'   => true,
					)
				);
				foreach ( $parents as $child ) {
					self::$old_posts[ $child ] = self::path( (string) get_permalink( $child ) );
				}
				if ( count( self::$old_posts ) >= 500 ) {
					break;
				}
			}
		}
	}

	/**
	 * Creates redirects for every remembered path that changed.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $after   Post after the update.
	 * @param \WP_Post $before  Post before the update.
	 */
	public static function after_post( int $post_id, \WP_Post $after, \WP_Post $before ): void {
		if ( ! isset( self::$old_posts[ $post_id ] ) ) {
			return;
		}
		$old_paths       = self::$old_posts;
		self::$old_posts = array();
		if ( 'publish' !== $after->post_status || 'publish' !== $before->post_status ) {
			return;
		}
		$created = array();
		$moved   = array();
		foreach ( $old_paths as $id => $old ) {
			clean_post_cache( $id );
			$path     = self::path( (string) get_permalink( $id ) );
			$redirect = self::create( $old, $path, 'post', (int) $id );
			if ( $redirect ) {
				$created[] = $redirect;
				// The edited post first: the notice names its old and new URL (#109).
				$moved[ $id === $post_id ? 0 : count( $moved ) + 1 ] = array( $old, $path );
			}
		}
		if ( $created ) {
			ksort( $moved );
			$first = reset( $moved );
			// The notice remembers exactly these redirects, so Undo removes this change and nothing else.
			self::remember_notice(
				array(
					'type'  => 'created',
					'count' => count( $created ),
					'ids'   => $created,
					'from'  => $first[0],
					'to'    => $first[1],
				)
			);
		}
	}

	/**
	 * Remembers the path of a term before an update.
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function before_term( int $term_id, string $taxonomy ): void {
		$object = get_taxonomy( $taxonomy );
		if ( ! fair_redirect_get_settings()['auto_terms'] || ! $object || ! $object->public ) {
			return;
		}
		$link = get_term_link( $term_id, $taxonomy );
		if ( ! is_wp_error( $link ) ) {
			self::$old_terms[ $term_id ] = self::path( $link );
		}
	}

	/**
	 * Creates a redirect when a term's path changed.
	 *
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function after_term( int $term_id, int $tt_id, string $taxonomy ): void {
		if ( ! isset( self::$old_terms[ $term_id ] ) ) {
			return;
		}
		$old = self::$old_terms[ $term_id ];
		unset( self::$old_terms[ $term_id ] );
		clean_term_cache( $term_id, $taxonomy );
		$link = get_term_link( $term_id, $taxonomy );
		if ( ! is_wp_error( $link ) ) {
			self::create( $old, self::path( $link ), 'term', $term_id );
		}
	}

	/**
	 * Creates the redirect from the old path, removes one that the new path would hide, and points
	 * redirects that targeted the old path at the content.
	 *
	 * @param string $old  Old path.
	 * @param string $current New path.
	 * @param string $type post or term.
	 * @param int    $id   Post or term ID.
	 * @return int ID of the new redirect, 0 when none was created.
	 */
	public static function create( string $old, string $current, string $type, int $id ): int {
		if ( '' === $old || '' === $current || Path::key( $old, true, true ) === Path::key( $current, true, true ) ) {
			return 0;
		}
		// The URL went back to an earlier one: the automatic redirect from it would point to itself.
		foreach ( Redirect_Store::find_by_target( $type, $id ) as $row ) {
			if ( 'auto' === $row['origin'] && Path::key( Path::stored( $row['source'] )['path'], true, true ) === Path::key( Path::stored( $current )['path'], true, true ) ) {
				Redirect_Store::delete( array( $row['id'] ) );
			}
		}
		// Redirects that pointed at the old URL follow the content from now on: no chains.
		foreach ( array( $old, untrailingslashit( $old ), home_url( $old ) ) as $target ) {
			foreach ( Redirect_Store::find_by_target( 'url', 0, $target ) as $row ) {
				Redirect_Store::update(
					$row['id'],
					array(
						'target_type' => $type,
						'target_id'   => $id,
					)
				);
			}
		}
		$result = Redirect_Store::insert(
			array(
				'source'      => $old,
				'target_type' => $type,
				'target_id'   => $id,
				'status_code' => 301,
				'origin'      => 'auto',
				'conditions'  => array(
					array(
						'type'  => 'not_found',
						'value' => 'yes',
					),
				),
			)
		);
		return is_int( $result ) ? $result : 0;
	}

	/**
	 * Leaves a notice when published content goes to the trash or is deleted.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function removed_post( int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! fair_redirect_get_settings()['trash_notice'] || ! $post || 'publish' !== $post->post_status || ! self::watched( $post->post_type ) || ! current_user_can( 'fair_redirect_manage' ) ) {
			return;
		}
		self::remember_notice(
			array(
				'type'  => 'removed',
				'path'  => self::path( (string) get_permalink( $post ) ),
				'title' => get_the_title( $post ),
			)
		);
	}

	/**
	 * Stores a notice for the current user; shown once on the next admin page or in the block editor.
	 *
	 * @param array<string,mixed> $notice Notice.
	 */
	private static function remember_notice( array $notice ): void {
		$user = get_current_user_id();
		if ( ! $user || ! user_can( $user, 'fair_redirect_manage' ) ) {
			return;
		}
		$notices   = (array) get_transient( "fair_redirect_notices_$user" );
		$notices[] = $notice;
		set_transient( "fair_redirect_notices_$user", array_slice( array_filter( $notices ), -5 ), HOUR_IN_SECONDS );
	}

	/**
	 * Takes the stored notices of the current user.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function take_notices(): array {
		$user    = get_current_user_id();
		$notices = array_values( array_filter( (array) get_transient( "fair_redirect_notices_$user" ) ) );
		delete_transient( "fair_redirect_notices_$user" );
		return $notices;
	}

	/**
	 * A notice as text and actions, for the classic screens and the block editor.
	 *
	 * @param array<string,mixed> $notice Stored notice.
	 * @return array{message: string, actions: array<int,array{label: string, url: string}>}
	 */
	public static function describe( array $notice ): array {
		if ( 'created' === $notice['type'] ) {
			$count = (int) $notice['count'];
			if ( isset( $notice['from'], $notice['to'] ) ) {
				// Both URLs, so the user sees what happened (#109); pages below a renamed page move along.
				$message = 1 === $count ? sprintf(
					/* translators: 1: old path, 2: new path */
					__( '%1$s now redirects to %2$s.', 'fair-redirect' ),
					$notice['from'],
					$notice['to']
				) : sprintf(
					/* translators: 1: old path, 2: new path, 3: number of pages below it */
					_n( '%1$s now redirects to %2$s, and %3$d page below it too.', '%1$s now redirects to %2$s, and %3$d pages below it too.', $count - 1, 'fair-redirect' ),
					$notice['from'],
					$notice['to'],
					$count - 1
				);
			} else {
				// A notice stored before the URLs were kept.
				$message = sprintf(
					/* translators: %d: number of redirects */
					_n( 'The URL changed, so Fair Redirect created %d redirect from the old URL.', 'The URL changed, so Fair Redirect created %d redirects from the old URLs.', $count, 'fair-redirect' ),
					$count
				);
			}
			return array(
				'message' => $message,
				'actions' => array(
					array(
						// Not "Undo": the URL stays changed, only the redirect goes.
						'label' => _n( 'Remove redirect', 'Remove redirects', $count, 'fair-redirect' ),
						// add_query_arg(), not wp_nonce_url(): its &amp; breaks the link in the block editor.
						'url'   => add_query_arg(
							array(
								'action'   => 'fair_redirect_undo',
								'ids'      => implode( ',', array_map( 'intval', (array) ( $notice['ids'] ?? array() ) ) ),
								'_wpnonce' => wp_create_nonce( 'fair_redirect_undo' ),
							),
							admin_url( 'admin-post.php' )
						),
					),
				),
			);
		}
		return array(
			'message' => sprintf(
				/* translators: 1: post title, 2: path */
				__( '"%1$s" is no longer published, so %2$s will end in a 404 error.', 'fair-redirect' ),
				$notice['title'],
				$notice['path']
			),
			'actions' => array(
				array(
					'label' => __( 'Create redirect', 'fair-redirect' ),
					'url'   => admin_url( 'admin.php?page=fair-redirect-wp-admin&tab=redirects&source=' . rawurlencode( $notice['path'] ) ),
				),
				array(
					'label' => __( 'Mark as gone (410)', 'fair-redirect' ),
					'url'   => add_query_arg(
						array(
							'action'   => 'fair_redirect_gone',
							'path'     => rawurlencode( $notice['path'] ),
							'_wpnonce' => wp_create_nonce( 'fair_redirect_gone' ),
						),
						admin_url( 'admin-post.php' )
					),
				),
			),
		);
	}

	/**
	 * Prints the stored notices on classic admin screens.
	 */
	public static function notices(): void {
		$screen = get_current_screen();
		if ( ! current_user_can( 'fair_redirect_manage' ) || ( $screen && $screen->is_block_editor() ) ) {
			return;
		}
		foreach ( self::take_notices() as $notice ) {
			$text  = self::describe( $notice );
			$links = array_map( static fn( $action ) => sprintf( '<a href="%s">%s</a>', esc_url( $action['url'] ), esc_html( $action['label'] ) ), $text['actions'] );
			wp_admin_notice(
				esc_html( $text['message'] ) . ' ' . implode( ' | ', $links ),
				array(
					'type'        => 'info',
					'dismissible' => true,
				)
			);
		}
	}

	/**
	 * Undo from the notice: deletes the automatic redirects of one change.
	 */
	public static function undo(): void {
		check_admin_referer( 'fair_redirect_undo' );
		if ( ! current_user_can( 'fair_redirect_manage' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage redirects.', 'fair-redirect' ), 403 );
		}
		$ids = isset( $_GET['ids'] ) ? array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_GET['ids'] ) ) ) ) : array();
		self::undo_for( $ids );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Deletes the automatic redirects of one change; other redirects among the IDs stay. WordPress keeps the
	 * old slug of a post in `_wp_old_slug` and redirects from it itself (wp_old_slug_redirect()), so the
	 * old URL would still lead to the post; that slug goes too, and the old URL answers 404 (#109).
	 *
	 * @param int[] $ids Redirect IDs from the notice.
	 * @return int Redirects deleted.
	 */
	public static function undo_for( array $ids ): int {
		$auto = array();
		foreach ( array_filter( array_map( 'intval', $ids ) ) as $id ) {
			$row = Redirect_Store::get( $id );
			if ( $row && 'auto' === $row['origin'] ) {
				$auto[] = $id;
				if ( 'post' === $row['target_type'] ) {
					$slug = basename( untrailingslashit( Path::stored( (string) $row['source'] )['path'] ) );
					delete_post_meta( (int) $row['target_id'], '_wp_old_slug', $slug );
				}
			}
		}
		return Redirect_Store::delete( $auto );
	}

	/**
	 * "Mark as gone" from the notice: a 410 for the path.
	 */
	public static function mark_gone(): void {
		check_admin_referer( 'fair_redirect_gone' );
		if ( ! current_user_can( 'fair_redirect_manage' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage redirects.', 'fair-redirect' ), 403 );
		}
		$path = isset( $_GET['path'] ) ? sanitize_text_field( wp_unslash( $_GET['path'] ) ) : '';
		Redirect_Store::insert(
			array(
				'source'      => $path,
				'status_code' => 410,
				'origin'      => 'auto',
			)
		);
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Route the block editor reads after saving: the current user's notices.
	 */
	public static function routes(): void {
		register_rest_route(
			'fair-redirect/v1',
			'/notices',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => static fn() => rest_ensure_response( array_map( array( self::class, 'describe' ), self::take_notices() ) ),
				'permission_callback' => static fn() => current_user_can( 'fair_redirect_manage' ),
			)
		);
	}

	/**
	 * Script that shows the notices in the block editor after a save.
	 */
	public static function editor_script(): void {
		if ( ! current_user_can( 'fair_redirect_manage' ) ) {
			return;
		}
		wp_enqueue_script(
			'fair-redirect-editor',
			plugins_url( 'assets/editor.js', FAIR_REDIRECT_FILE ),
			array( 'wp-api-fetch', 'wp-data', 'wp-notices', 'wp-editor' ),
			(string) filemtime( dirname( FAIR_REDIRECT_FILE ) . '/assets/editor.js' ),
			true
		);
	}
}
