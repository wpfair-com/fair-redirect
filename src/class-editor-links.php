<?php
/**
 * Short links where people write (#59): the "Short link" button of the block editor (assets/short-links.js)
 * and "New › Short link" in the admin bar. Both only for users who may manage redirects.
 *
 * @package Fair\Redirect
 */

namespace Fair\Redirect;

defined( 'ABSPATH' ) || exit;

/**
 * Editor button and admin bar entry.
 */
class Editor_Links {

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_action( 'enqueue_block_editor_assets', array( self::class, 'script' ) );
		add_action( 'enqueue_block_editor_assets', array( self::class, 'link_jump' ) );
		add_action( 'admin_bar_menu', array( self::class, 'admin_bar' ), 80 );
	}

	/**
	 * Broken links (#120): the post opened from the list with `fair-redirect-link` gets a script that
	 * selects the block holding that URL and marks the link for a moment. The block editor only: in the
	 * classic editor, ACF fields and page builders the editor just opens. Reading a URL from the request
	 * changes nothing, so there is no nonce; the script compares it, it never prints it as HTML.
	 */
	public static function link_jump(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only marks a link in the editor, see above.
		$url = isset( $_GET['fair-redirect-link'] ) ? esc_url_raw( wp_unslash( (string) $_GET['fair-redirect-link'] ) ) : '';
		if ( '' === $url || ! current_user_can( 'fair_redirect_manage' ) ) {
			return;
		}
		wp_enqueue_script(
			'fair-redirect-link-jump',
			plugins_url( 'assets/link-jump.js', FAIR_REDIRECT_FILE ),
			array( 'wp-data', 'wp-blocks', 'wp-block-editor', 'wp-editor', 'wp-notices' ),
			(string) filemtime( dirname( FAIR_REDIRECT_FILE ) . '/assets/link-jump.js' ),
			true
		);
		wp_localize_script(
			'fair-redirect-link-jump',
			'fairRedirectLinkJump',
			array(
				'url'     => $url,
				'found'   => __( 'The broken link is in the selected block.', 'fair-redirect' ),
				'missing' => __( 'The broken link is not in the blocks of this post. It may sit in a field, a reusable block or a block that loads its content itself.', 'fair-redirect' ),
			)
		);
	}

	/**
	 * The format button, with its texts translated here: a plain script has no JSON translations.
	 */
	public static function script(): void {
		if ( ! current_user_can( 'fair_redirect_manage' ) ) {
			return;
		}
		$settings = fair_redirect_get_settings();
		$base     = dirname( FAIR_REDIRECT_FILE );
		wp_enqueue_style( 'fair-redirect-short-links', plugins_url( 'assets/short-links.css', FAIR_REDIRECT_FILE ), array( 'wp-components' ), (string) filemtime( $base . '/assets/short-links.css' ) );
		wp_enqueue_script(
			'fair-redirect-short-links',
			plugins_url( 'assets/short-links.js', FAIR_REDIRECT_FILE ),
			array( 'wp-rich-text', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-api-fetch', 'wp-url' ),
			(string) filemtime( $base . '/assets/short-links.js' ),
			true
		);
		wp_localize_script(
			'fair-redirect-short-links',
			'fairRedirectShortLinks',
			array(
				'path'      => '/fair-redirect/v1/redirects',
				'base'      => home_url( '/' . trim( (string) $settings['short_prefix'], '/' ) . '/' ),
				'sponsored' => (bool) $settings['short_sponsored'],
				'texts'     => array(
					'button'          => __( 'Short link', 'fair-redirect' ),
					'title'           => __( 'Insert a short link', 'fair-redirect' ),
					'search'          => __( 'Search short links', 'fair-redirect' ),
					'none'            => __( 'No short link found. Create one below.', 'fair-redirect' ),
					'create'          => __( 'New short link', 'fair-redirect' ),
					'name'            => __( 'Name', 'fair-redirect' ),
					'namePlaceholder' => __( 'name', 'fair-redirect' ),
					'target'          => __( 'Target URL', 'fair-redirect' ),
					'sponsored'       => __( 'Sponsored link', 'fair-redirect' ),
					'sponsoredHelp'   => __( 'Adds rel="sponsored", as search engines ask for paid and affiliate links.', 'fair-redirect' ),
					'newTab'          => __( 'Open in a new tab', 'fair-redirect' ),
					'cancel'          => __( 'Cancel', 'fair-redirect' ),
					'createAndInsert' => __( 'Create and insert', 'fair-redirect' ),
					'failed'          => __( 'The server did not answer.', 'fair-redirect' ),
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
		if ( ! current_user_can( 'fair_redirect_manage' ) || ! $bar->get_node( 'new-content' ) ) {
			return;
		}
		$bar->add_node(
			array(
				'parent' => 'new-content',
				'id'     => 'fair-redirect-short-link',
				'title'  => __( 'Short link', 'fair-redirect' ),
				'href'   => admin_url( 'admin.php?page=fair-redirect-wp-admin&tab=links&create=1' ),
			)
		);
	}
}
