<?php
/**
 * Short links where people write (#59): the "Short link" button of the block editor (assets/short-links.js)
 * and "New › Short link" in the admin bar. Both only for users who may manage redirects.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect;

defined( 'ABSPATH' ) || exit;

/**
 * Editor button, admin bar entry and the jump to a broken link.
 */
class Editor_Links {

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_action( 'enqueue_block_editor_assets', array( self::class, 'script' ) );
		add_action( 'enqueue_block_editor_assets', array( self::class, 'link_jump' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'link_jump_classic' ) );
		add_action( 'load-post.php', array( self::class, 'to_elementor' ) );
		add_action( 'elementor/editor/after_enqueue_scripts', array( self::class, 'link_jump_elementor' ) );
		add_action( 'admin_bar_menu', array( self::class, 'admin_bar' ), 80 );
	}

	/**
	 * Broken links (#120, #163): the post opened from the list with `wpfair-redirect-link` gets a script that
	 * shows where that URL sits: in the block editor, the Classic Editor (`link_jump_classic()`) and
	 * Elementor (`to_elementor()`, `link_jump_elementor()`). ACF fields and other page builders just open.
	 * Reading a URL from the request changes nothing, so there is no nonce; the script compares it, it never
	 * prints it as HTML.
	 *
	 * @param string $editor `block`, `classic` or `elementor`.
	 */
	public static function link_jump( string $editor = 'block' ): void {
		$url = self::jump_url();
		if ( '' === $url || ! current_user_can( 'wpfair_redirect_manage' ) ) {
			return;
		}
		$post = self::jump_post();
		wp_enqueue_script(
			'wpfair-redirect-link-jump',
			plugins_url( 'assets/link-jump.js', WPFAIR_REDIRECT_FILE ),
			'block' === $editor ? array( 'wp-data', 'wp-blocks', 'wp-block-editor', 'wp-editor', 'wp-notices' ) : array(),
			(string) filemtime( dirname( WPFAIR_REDIRECT_FILE ) . '/assets/link-jump.js' ),
			true
		);
		wp_localize_script(
			'wpfair-redirect-link-jump',
			'wpfairRedirectLinkJump',
			array(
				'url'     => $url,
				'editor'  => $editor,
				'post'    => $post,
				'base'    => $post ? (string) get_permalink( $post ) : '',
				'found'   => __( 'The broken link is in the selected block.', 'wpfair-redirect' ),
				/* translators: %s: the text of the broken link, as it reads in the post. */
				'named'   => __( 'The broken link "%s" is in the selected block.', 'wpfair-redirect' ),
				'missing' => 'block' === $editor
					? __( 'The broken link is not in the blocks of this post. It may sit in a field, a reusable block or a block that loads its content itself.', 'wpfair-redirect' )
					: __( 'The broken link is not in the content of this post. It may sit in a field, a template or a shortcode that loads its content itself.', 'wpfair-redirect' ),
			)
		);
	}

	/**
	 * The Classic Editor: the edit screen of a post that does not use the block editor.
	 */
	public static function link_jump_classic(): void {
		$screen = get_current_screen();
		if ( $screen && 'post' === $screen->base && ! $screen->is_block_editor() ) {
			self::link_jump( 'classic' );
		}
	}

	/**
	 * Elementor's editor, which `to_elementor()` opened.
	 */
	public static function link_jump_elementor(): void {
		self::link_jump( 'elementor' );
	}

	/**
	 * A post built with Elementor shows only "Edit with Elementor" in the WordPress editor, so the link
	 * from the list goes on to Elementor's editor, with the URL.
	 */
	public static function to_elementor(): void {
		$url = self::jump_url();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only opens the editor, see link_jump().
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		if ( '' === $url || 'edit' !== $action || ! current_user_can( 'wpfair_redirect_manage' ) || ! class_exists( '\Elementor\Plugin' ) ) {
			return;
		}
		$document = \Elementor\Plugin::$instance->documents->get( self::jump_post() );
		if ( ! $document || ! $document->is_built_with_elementor() || ! $document->is_editable_by_current_user() ) {
			return;
		}
		wp_safe_redirect( add_query_arg( 'wpfair-redirect-link', rawurlencode( $url ), $document->get_edit_url() ) );
		exit;
	}

	/**
	 * The URL of the broken link from the request, or '' (also for a URL that is not one).
	 */
	private static function jump_url(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only marks a link in the editor, see link_jump().
		return isset( $_GET['wpfair-redirect-link'] ) ? esc_url_raw( wp_unslash( (string) $_GET['wpfair-redirect-link'] ) ) : '';
	}

	/**
	 * The ID of the post being edited, from the request.
	 */
	private static function jump_post(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only reads which post is open.
		return isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
	}

	/**
	 * The format button, with its texts translated here: a plain script has no JSON translations.
	 */
	public static function script(): void {
		if ( ! current_user_can( 'wpfair_redirect_manage' ) ) {
			return;
		}
		$settings = wpfair_redirect_get_settings();
		$base     = dirname( WPFAIR_REDIRECT_FILE );
		wp_enqueue_style( 'wpfair-redirect-short-links', plugins_url( 'assets/short-links.css', WPFAIR_REDIRECT_FILE ), array( 'wp-components' ), (string) filemtime( $base . '/assets/short-links.css' ) );
		wp_enqueue_script(
			'wpfair-redirect-short-links',
			plugins_url( 'assets/short-links.js', WPFAIR_REDIRECT_FILE ),
			array( 'wp-rich-text', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-api-fetch', 'wp-url' ),
			(string) filemtime( $base . '/assets/short-links.js' ),
			true
		);
		wp_localize_script(
			'wpfair-redirect-short-links',
			'wpfairRedirectShortLinks',
			array(
				'path'      => '/wpfair-redirect/v1/redirects',
				'base'      => home_url( '/' . trim( (string) $settings['short_prefix'], '/' ) . '/' ),
				'sponsored' => (bool) $settings['short_sponsored'],
				'texts'     => array(
					'button'          => __( 'Short link', 'wpfair-redirect' ),
					'title'           => __( 'Insert a short link', 'wpfair-redirect' ),
					'search'          => __( 'Search short links', 'wpfair-redirect' ),
					'none'            => __( 'No short link found. Create one below.', 'wpfair-redirect' ),
					'create'          => __( 'New short link', 'wpfair-redirect' ),
					'name'            => __( 'Name', 'wpfair-redirect' ),
					'namePlaceholder' => __( 'name', 'wpfair-redirect' ),
					'target'          => __( 'Target URL', 'wpfair-redirect' ),
					'sponsored'       => __( 'Sponsored link', 'wpfair-redirect' ),
					'sponsoredHelp'   => __( 'Adds rel="sponsored", as search engines ask for paid and affiliate links.', 'wpfair-redirect' ),
					'newTab'          => __( 'Open in a new tab', 'wpfair-redirect' ),
					'cancel'          => __( 'Cancel', 'wpfair-redirect' ),
					'createAndInsert' => __( 'Create and insert', 'wpfair-redirect' ),
					'failed'          => __( 'The server did not answer.', 'wpfair-redirect' ),
				),
			)
		);
	}

	/**
	 * "New › Short link" in the admin bar; it opens the drawer of the Short links tab.
	 *
	 * @param \WP_Admin_Bar $bar Admin bar.
	 */
	public static function admin_bar( $bar ): void {
		if ( ! current_user_can( 'wpfair_redirect_manage' ) || ! $bar->get_node( 'new-content' ) ) {
			return;
		}
		$bar->add_node(
			array(
				'parent' => 'new-content',
				'id'     => 'wpfair-redirect-short-link',
				'title'  => __( 'Short link', 'wpfair-redirect' ),
				'href'   => admin_url( 'admin.php?page=wpfair-redirect-wp-admin&tab=links&create=1' ),
			)
		);
	}
}
