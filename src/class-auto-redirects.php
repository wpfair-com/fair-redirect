<?php
/**
 * Automatic redirects (#9): when the URL of published content changes, the old URL redirects to the
 * content. The redirect targets the post or term, not a URL, so later changes need no new redirect and no
 * chain appears; it carries the condition "only when the page does not exist", so it never hides content
 * that takes over the old URL. Changing the URL back removes it.
 *
 * Trashing or deleting published content leaves a notice with one action each: redirect the URL, or
 * answer 410 Gone. Its old URLs then answer 404 too, not a redirect to the hidden post.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect;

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
	 * Slug of the edited post before the update, as WordPress stores it in `_wp_old_slug` when it changes.
	 *
	 * @var string
	 */
	private static string $old_slug = '';

	/**
	 * Whether the edited post has more published descendants than get a redirect.
	 *
	 * @var bool
	 */
	private static bool $more = false;

	/**
	 * Descendants of a renamed page that get a redirect, at most; the rest gets a notice (#195). Tests lower it.
	 *
	 * @var int
	 */
	public static int $max_children = 500;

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
		add_filter( 'old_slug_redirect_post_id', array( self::class, 'old_slug_target' ) );
		add_action( 'admin_notices', array( self::class, 'notices' ) );
		add_action( 'admin_post_wpfair_redirect_gone', array( self::class, 'mark_gone' ) );
		add_action( 'admin_post_wpfair_redirect_undo', array( self::class, 'undo' ) );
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
		if ( ! wpfair_redirect_get_settings()['auto_posts'] || ! $post || 'publish' !== $post->post_status || ! self::watched( $post->post_type ) || wp_is_post_revision( $post ) ) {
			return;
		}
		self::$old_posts[ $post->ID ] = self::path( (string) get_permalink( $post ) );
		self::$old_slug               = (string) $post->post_name;
		$children                     = self::descendants( $post, self::$max_children + 1 );
		self::$more                   = count( $children ) > self::$max_children;
		foreach ( array_slice( $children, 0, self::$max_children ) as $child ) {
			self::$old_posts[ $child ] = self::path( (string) get_permalink( $child ) );
		}
	}

	/**
	 * Published descendants of a hierarchical post, whose URLs change with it: level by level, 5 levels deep.
	 *
	 * @param \WP_Post $post  Post.
	 * @param int      $limit At most this many, 0 for all.
	 * @return int[]
	 */
	private static function descendants( \WP_Post $post, int $limit ): array {
		$found   = array();
		$parents = is_post_type_hierarchical( $post->post_type ) ? array( $post->ID ) : array();
		$left    = $limit ? $limit : -1;
		for ( $depth = 0; $depth < 5 && $parents && 0 !== $left; $depth++ ) {
			$parents = get_posts(
				array(
					'post_type'       => $post->post_type,
					'post_status'     => 'publish',
					'post_parent__in' => $parents,
					'posts_per_page'  => $left, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- IDs only; all of them only to count the pages left without a redirect.
					'fields'          => 'ids',
					'no_found_rows'   => true,
				)
			);
			$found   = array_merge( $found, $parents );
			$left    = $limit ? $limit - count( $found ) : -1;
		}
		return $found;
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
		$old_slug        = self::$old_slug;
		$more            = self::$more;
		self::$old_posts = array();
		self::$old_slug  = '';
		self::$more      = false;
		if ( 'publish' !== $after->post_status || 'publish' !== $before->post_status ) {
			return;
		}
		$created = array();
		$moved   = array();
		$slugs   = array();
		// A direct child, the first descendant, for the folder of the pages below when the page keeps its URL.
		$child    = array_keys( $old_paths )[1] ?? 0;
		$moved_to = '';
		$child_to = '';
		// One cache rebuild and one pass over the 404 log for a parent with many children (#194).
		Redirect_Store::defer();
		foreach ( $old_paths as $id => $old ) {
			clean_post_cache( $id );
			$path     = self::path( (string) get_permalink( $id ) );
			$redirect = self::create( $old, $path, 'post', (int) $id );
			if ( $redirect ) {
				$created[] = $redirect;
				// The exact old slug of the edited post, for Remove redirect (#109); a date that changed too
				// would make it hard to find again from the old path.
				if ( $id === $post_id && $old_slug !== $after->post_name && '' !== $old_slug ) {
					$slugs[ $redirect ] = $old_slug;
				}
				// The edited post first: the notice names its old and new URL (#109).
				$moved[ $id === $post_id ? 0 : count( $moved ) + 1 ] = array( $old, $path );
			}
			if ( $id === $post_id ) {
				$moved_to = $path;
			} elseif ( $id === $child ) {
				$child_to = $path;
			}
		}
		Redirect_Store::resume();
		if ( $created ) {
			Error_Log::resolve_open();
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
					'slugs' => $slugs,
				)
			);
		}
		// Pages beyond the limit keep their old URLs without a redirect: one wildcard covers them (#195). A
		// static front page stays at / while the paths below it change; then a child's folder says where.
		$from = $old_paths[ $post_id ];
		$to   = $moved_to;
		if ( $child && Path::key( $from, true, true ) === Path::key( $to, true, true ) ) {
			$folder = static fn( string $path ): string => substr( $path, 0, (int) strrpos( rtrim( $path, '/' ), '/' ) + 1 );
			$from   = $folder( $old_paths[ $child ] );
			$to     = $folder( $child_to );
		}
		$skipped = $more && '' !== $to && Path::key( $from, true, true ) !== Path::key( $to, true, true )
			? count( self::descendants( $after, 0 ) ) - ( count( $old_paths ) - 1 ) : 0;
		if ( $skipped > 0 ) {
			self::remember_notice(
				array(
					'type'  => 'skipped',
					'count' => $skipped,
					'from'  => $from,
					'to'    => $to,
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
		if ( ! wpfair_redirect_get_settings()['auto_terms'] || ! $object || ! $object->public ) {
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
		if ( is_wp_error( $link ) ) {
			return;
		}
		$current = self::path( $link );
		self::create( $old, $current, 'term', $term_id );
		// Also when the exact redirect was not inserted (one with that source exists): the wildcards follow
		// every change of the path, or a rename back would leave the one that now loops.
		if ( '' !== $old && '' !== $current && Path::key( $old, true, true ) !== Path::key( $current, true, true ) ) {
			self::create_below( $old, $current );
		}
	}

	/**
	 * Paths below a renamed term (`/category/old/page/2/`, child terms, its feed) follow with one wildcard
	 * redirect to the same place below the new path (#117). It targets that path, not the term, so a later
	 * rename moves the target along instead of adding a hop; a rename back removes the one that would loop.
	 * Like the exact redirect it applies only when the page does not exist.
	 *
	 * @param string $old     Old path of the term.
	 * @param string $current New path of the term.
	 */
	private static function create_below( string $old, string $current ): void {
		$from = trailingslashit( $old ) . '*';
		$to   = trailingslashit( $current ) . '*';
		foreach ( Redirect_Store::find_by_target( 'url', 0, $from ) as $row ) {
			if ( 'auto' !== $row['origin'] || 'wildcard' !== $row['match_type'] ) {
				continue;
			}
			if ( Path::stored( $row['source'] )['path'] === $to ) {
				Redirect_Store::delete( array( $row['id'] ) );
			} else {
				Redirect_Store::update( $row['id'], array( 'target' => $to ) );
			}
		}
		Redirect_Store::insert(
			array(
				'source'      => $from,
				'match_type'  => 'wildcard',
				'target_type' => 'url',
				'target'      => $to,
				'status_code' => 301,
				'query_mode'  => 'pass',
				'origin'      => 'auto',
				'conditions'  => array(
					array(
						'type'  => 'not_found',
						'value' => 'yes',
					),
				),
			)
		);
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
	 * Keeps WordPress from redirecting an old slug to a post nobody can see (#183). WordPress keeps the old slug
	 * of a renamed post in `_wp_old_slug` and redirects from it (wp_old_slug_redirect()) whatever the post's
	 * status; for a post in the trash, or a draft for a visitor, that leads to `/?p=123`, which ends in a 404
	 * itself. The old URL answers 404 at once instead, like the post's last URL. The slug stays, so the
	 * redirect works again when the post is restored or published again.
	 *
	 * @param int $post_id Post WordPress found by the old slug.
	 */
	public static function old_slug_target( $post_id ): int {
		$post_id = (int) $post_id;
		$status  = $post_id ? get_post_status( $post_id ) : false;
		if ( ! $status ) {
			return $post_id;
		}
		// The trash is never shown, not even to its author; a draft or private post only to those who may read it.
		if ( 'trash' === $status || ( ! is_post_status_viewable( $status ) && ! current_user_can( 'read_post', $post_id ) ) ) {
			return 0;
		}
		return $post_id;
	}

	/**
	 * Leaves a notice when published content goes to the trash or is deleted.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function removed_post( int $post_id ): void {
		$post = get_post( $post_id );
		if ( ! wpfair_redirect_get_settings()['trash_notice'] || ! $post || 'publish' !== $post->post_status || ! self::watched( $post->post_type ) || ! current_user_can( 'wpfair_redirect_manage' ) ) {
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
		if ( ! $user || ! user_can( $user, 'wpfair_redirect_manage' ) ) {
			return;
		}
		$notices   = (array) get_transient( "wpfair_redirect_notices_$user" );
		$notices[] = $notice;
		set_transient( "wpfair_redirect_notices_$user", array_slice( array_filter( $notices ), -5 ), HOUR_IN_SECONDS );
	}

	/**
	 * Takes the stored notices of the current user.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function take_notices(): array {
		$user    = get_current_user_id();
		$notices = array_values( array_filter( (array) get_transient( "wpfair_redirect_notices_$user" ) ) );
		delete_transient( "wpfair_redirect_notices_$user" );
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
					__( '%1$s now redirects to %2$s.', 'wpfair-redirect' ),
					$notice['from'],
					$notice['to']
				) : sprintf(
					/* translators: 1: old path, 2: new path, 3: number of pages below it */
					_n( '%1$s now redirects to %2$s, and %3$d page below it too.', '%1$s now redirects to %2$s, and %3$d pages below it too.', $count - 1, 'wpfair-redirect' ),
					$notice['from'],
					$notice['to'],
					$count - 1
				);
			} else {
				// A notice stored before the URLs were kept.
				$message = sprintf(
					/* translators: %d: number of redirects */
					_n( 'The URL changed, so wpfair Redirect created %d redirect from the old URL.', 'The URL changed, so wpfair Redirect created %d redirects from the old URLs.', $count, 'wpfair-redirect' ),
					$count
				);
			}
			return array(
				'message' => $message,
				'actions' => array(
					array(
						// Not "Undo": the URL stays changed, only the redirect goes.
						'label' => _n( 'Remove redirect', 'Remove redirects', $count, 'wpfair-redirect' ),
						// add_query_arg(), not wp_nonce_url(): its &amp; breaks the link in the block editor.
						'url'   => add_query_arg(
							array(
								'action'   => 'wpfair_redirect_undo',
								'ids'      => implode( ',', array_map( 'intval', (array) ( $notice['ids'] ?? array() ) ) ),
								'slugs'    => array_map( 'rawurlencode', (array) ( $notice['slugs'] ?? array() ) ),
								'_wpnonce' => wp_create_nonce( 'wpfair_redirect_undo' ),
							),
							admin_url( 'admin-post.php' )
						),
					),
				),
			);
		}
		if ( 'skipped' === $notice['type'] ) {
			$from = trailingslashit( (string) $notice['from'] ) . '*';
			$to   = trailingslashit( (string) $notice['to'] ) . '*';
			return array(
				'message' => sprintf(
					/* translators: 1: number of pages, 2: old path of their parent, 3: maximum number of redirects, 4: old path ending in a wildcard, 5: new path ending in a wildcard */
					_n(
						'%1$d page below %2$s got no redirect, because wpfair Redirect creates at most %3$d at once. Create one redirect from %4$s to %5$s for it.',
						'%1$d pages below %2$s got no redirect, because wpfair Redirect creates at most %3$d at once. Create one redirect from %4$s to %5$s for them.',
						(int) $notice['count'],
						'wpfair-redirect'
					),
					(int) $notice['count'],
					$notice['from'],
					self::$max_children,
					$from,
					$to
				),
				'actions' => array(
					array(
						'label' => __( 'Create redirect', 'wpfair-redirect' ),
						'url'   => admin_url( 'admin.php?page=wpfair-redirect-wp-admin&tab=redirects&source=' . rawurlencode( $from ) . '&target=' . rawurlencode( $to ) ),
					),
				),
			);
		}
		if ( 'still' === $notice['type'] ) {
			return array(
				'message' => sprintf(
					/* translators: 1: old path, 2: path WordPress sends it to */
					__( 'The redirect is removed, but WordPress itself still sends %1$s to %2$s: for a missing URL it guesses a page with a similar one.', 'wpfair-redirect' ),
					$notice['path'],
					$notice['to']
				),
				'actions' => array( self::gone_action( (string) $notice['path'] ) ),
			);
		}
		return array(
			'message' => sprintf(
				/* translators: 1: post title, 2: path */
				__( '"%1$s" is no longer published, so %2$s will end in a 404 error.', 'wpfair-redirect' ),
				$notice['title'],
				$notice['path']
			),
			'actions' => array(
				array(
					'label' => __( 'Create redirect', 'wpfair-redirect' ),
					'url'   => admin_url( 'admin.php?page=wpfair-redirect-wp-admin&tab=redirects&source=' . rawurlencode( $notice['path'] ) ),
				),
				self::gone_action( (string) $notice['path'] ),
			),
		);
	}

	/**
	 * The action "Mark as gone (410)" for a path: a 410 answers before WordPress redirects or guesses.
	 *
	 * @param string $path Path.
	 * @return array{label: string, url: string}
	 */
	private static function gone_action( string $path ): array {
		return array(
			'label' => __( 'Mark as gone (410)', 'wpfair-redirect' ),
			'url'   => add_query_arg(
				array(
					'action'   => 'wpfair_redirect_gone',
					'path'     => rawurlencode( $path ),
					'_wpnonce' => wp_create_nonce( 'wpfair_redirect_gone' ),
				),
				admin_url( 'admin-post.php' )
			),
		);
	}

	/**
	 * Prints the stored notices on classic admin screens.
	 */
	public static function notices(): void {
		$screen = get_current_screen();
		if ( ! current_user_can( 'wpfair_redirect_manage' ) || ( $screen && $screen->is_block_editor() ) ) {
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
		check_admin_referer( 'wpfair_redirect_undo' );
		if ( ! current_user_can( 'wpfair_redirect_manage' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage redirects.', 'wpfair-redirect' ), 403 );
		}
		$ids = isset( $_GET['ids'] ) ? array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_GET['ids'] ) ) ) ) : array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated by slugs().
		$slugs = self::slugs( isset( $_GET['slugs'] ) && is_array( $_GET['slugs'] ) ? wp_unslash( $_GET['slugs'] ) : array() );
		$paths = array();
		foreach ( $ids as $id ) {
			$row = Redirect_Store::get( $id );
			if ( $row && 'auto' === $row['origin'] ) {
				$paths[] = Path::stored( (string) $row['source'] )['path'];
			}
		}
		self::undo_for( $ids, $slugs );
		self::still_redirected( $paths );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * The old slugs of an undo link, by post ID: only values made of the characters of a stored slug (lower
	 * case letters, digits, hyphens, underscores and percent-encoded bytes), nothing else, not even a
	 * trailing line break (`\z`, not `$`).
	 *
	 * @param array<mixed,mixed> $raw Unslashed request value.
	 * @return array<int,string>
	 */
	public static function slugs( array $raw ): array {
		$slugs = array();
		foreach ( $raw as $id => $slug ) {
			if ( is_string( $slug ) && preg_match( '/^[a-z0-9_%-]{1,200}\z/', $slug ) ) {
				$slugs[ absint( $id ) ] = $slug;
			}
		}
		return $slugs;
	}

	/**
	 * After Remove redirect: an old URL that still leads somewhere gets a notice that says why (#109).
	 * WordPress guesses a post with a similar URL for a missing one (redirect_guess_404_permalink(), so
	 * /issue-new/ can lead to /issue-new-2/); that is WordPress, for every missing URL. Asked like the link
	 * scan does; when the site cannot ask itself, nothing is said.
	 *
	 * @param string[] $paths Old paths whose redirect was removed.
	 * @return int Notices left.
	 */
	public static function still_redirected( array $paths ): int {
		$left = 0;
		foreach ( array_slice( $paths, 0, 5 ) as $path ) {
			$answer = Link_Scan::internal( Path::absolute( Path::encode( $path ) ) );
			if ( $answer['status'] >= 300 && $answer['status'] < 400 && '' !== $answer['location'] ) {
				self::remember_notice(
					array(
						'type' => 'still',
						'path' => $path,
						'to'   => self::path( $answer['location'] ),
					)
				);
				++$left;
			}
		}
		return $left;
	}

	/**
	 * Deletes the automatic redirects of one change; other redirects among the IDs stay. WordPress keeps the
	 * old slug of a post in `_wp_old_slug` and redirects from it itself (wp_old_slug_redirect()), so the
	 * old URL would still lead to the post; that slug goes too, and the old URL answers 404 (#109). That
	 * edits the post, so a redirect to a post the current user may not edit stays (#183).
	 *
	 * @param int[]              $ids   Redirect IDs from the notice.
	 * @param array<int, string> $slugs Old slug per redirect ID, as the notice remembered it.
	 * @return int Redirects deleted.
	 */
	public static function undo_for( array $ids, array $slugs = array() ): int {
		$auto = array();
		foreach ( array_filter( array_map( 'intval', $ids ) ) as $id ) {
			$row = Redirect_Store::get( $id );
			if ( $row && 'auto' === $row['origin'] ) {
				if ( 'post' === $row['target_type'] && ! current_user_can( 'edit_post', (int) $row['target_id'] ) ) {
					continue;
				}
				$auto[] = $id;
				if ( 'post' === $row['target_type'] ) {
					if ( isset( $slugs[ $id ] ) ) {
						delete_post_meta( (int) $row['target_id'], '_wp_old_slug', $slugs[ $id ] );
					}
					// A notice from before the slug was remembered, or a post below a renamed page.
					self::forget_old_slug( (int) $row['target_id'], Path::stored( (string) $row['source'] )['path'] );
				}
			}
		}
		return Redirect_Store::delete( $auto );
	}

	/**
	 * Removes the old slug WordPress keeps for a post when it led to the given old path; the fallback when the
	 * notice did not remember the slug. The slug is not read from the path: it is stored encoded
	 * (`%e6%9d%b1…` for 東京), and a permalink can end in `.html`. Each stored old slug is put into the post's
	 * current permalink instead and compared with the path (a date that changed too is not found this way).
	 *
	 * @param int    $post_id  Post ID.
	 * @param string $old_path Old path, as the automatic redirect stored it.
	 */
	private static function forget_old_slug( int $post_id, string $old_path ): void {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}
		foreach ( array_unique( array_map( 'strval', (array) get_post_meta( $post_id, '_wp_old_slug', false ) ) ) as $slug ) {
			$old            = clone $post;
			$old->post_name = $slug;
			if ( Path::key( self::path( (string) get_permalink( $old ) ), true, true ) === Path::key( $old_path, true, true ) ) {
				delete_post_meta( $post_id, '_wp_old_slug', $slug );
			}
		}
	}

	/**
	 * "Mark as gone" from the notice: a 410 for the path.
	 */
	public static function mark_gone(): void {
		check_admin_referer( 'wpfair_redirect_gone' );
		if ( ! current_user_can( 'wpfair_redirect_manage' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage redirects.', 'wpfair-redirect' ), 403 );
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
			'wpfair-redirect/v1',
			'/notices',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => static fn() => rest_ensure_response( array_map( array( self::class, 'describe' ), self::take_notices() ) ),
				'permission_callback' => static fn() => current_user_can( 'wpfair_redirect_manage' ),
			)
		);
	}

	/**
	 * Script that shows the notices in the block editor after a save.
	 */
	public static function editor_script(): void {
		if ( ! current_user_can( 'wpfair_redirect_manage' ) ) {
			return;
		}
		wp_enqueue_script(
			'wpfair-redirect-editor',
			plugins_url( 'assets/editor.js', WPFAIR_REDIRECT_FILE ),
			array( 'wp-api-fetch', 'wp-data', 'wp-notices', 'wp-editor' ),
			(string) filemtime( dirname( WPFAIR_REDIRECT_FILE ) . '/assets/editor.js' ),
			true
		);
	}
}
