<?php
/**
 * Stand-in for the part of Elementor that Editor_Links::to_elementor() calls (#163), modelled on
 * Elementor's own code: built with Elementor = `_elementor_edit_mode` is `builder`, its edit URL is
 * `post.php?post=<id>&action=elementor`. Loaded by the tests only.
 *
 * @package Wpfair\Redirect
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile, WordPress.Files.FileName, WordPress.NamingConventions.PrefixAllGlobals -- Elementor's own class names, test stand-in.

namespace Elementor;

if ( ! class_exists( Plugin::class ) ) {
	/**
	 * Stand-in for `\Elementor\Plugin`: `Plugin::$instance->documents->get( $id )`.
	 */
	class Plugin {
		/**
		 * The instance.
		 *
		 * @var Plugin
		 */
		public static $instance;

		/**
		 * The documents manager.
		 *
		 * @var Documents_Manager
		 */
		public $documents;
	}

	/**
	 * Stand-in for Elementor's documents manager.
	 */
	class Documents_Manager {
		/**
		 * The document of a post, false for no post.
		 *
		 * @param int $id Post ID.
		 * @return Document|false
		 */
		public function get( $id ) {
			return get_post( $id ) ? new Document( $id ) : false;
		}
	}

	/**
	 * Stand-in for an Elementor document.
	 */
	class Document {
		/**
		 * Constructor.
		 *
		 * @param int $id Post ID.
		 */
		public function __construct( private int $id ) {}

		/**
		 * Whether the post is built with Elementor.
		 */
		public function is_built_with_elementor(): bool {
			return 'builder' === get_post_meta( $this->id, '_elementor_edit_mode', true );
		}

		/**
		 * Whether the current user may edit the post.
		 */
		public function is_editable_by_current_user(): bool {
			return current_user_can( 'edit_post', $this->id );
		}

		/**
		 * Elementor's editor for the post.
		 */
		public function get_edit_url(): string {
			return add_query_arg(
				array(
					'post'   => $this->id,
					'action' => 'elementor',
				),
				admin_url( 'post.php' )
			);
		}
	}

	Plugin::$instance            = new Plugin();
	Plugin::$instance->documents = new Documents_Manager();
}
