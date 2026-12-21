<?php
/**
 * Shared mapping for plugins that store one redirect per post or term (#34, #36): the source is the
 * object's own address at import time, the target the stored URL. See docs/IMPORT-SOURCES.md, "What every
 * importer handles". Not a source itself; the registry only loads `class-*.php`.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Path;

defined( 'ABSPATH' ) || exit;

/**
 * Redirects from a post's or term's own address.
 */
trait Post_Redirect {

	/**
	 * The redirect of one post. Only a published post redirected in the other plugin, so other posts come in
	 * turned off, with the address the post will have once it is published.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $target  Target as stored.
	 * @param int    $code    Status code.
	 * @return array<string,mixed>
	 */
	protected function post_redirect( int $post_id, string $target, int $code = 301 ): array {
		$post = get_post( $post_id );
		if ( ! $post || 'revision' === $post->post_type || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return $this->skip( '?p=' . $post_id, __( 'The post of this redirect is in the trash or was deleted, so the redirect never ran. Restore the post and import again.', 'wpfair-redirect' ) );
		}
		$live = 'publish' === $post->post_status || ( 'attachment' === $post->post_type && 'inherit' === $post->post_status );
		if ( ! $live ) {
			// The address the post gets on publishing, as the editor shows it; a draft's own link is ?p=<id>.
			$post              = clone $post;
			$post->post_status = 'publish';
			$post->post_name   = '' !== $post->post_name ? $post->post_name : sanitize_title( '' !== $post->post_title ? $post->post_title : (string) $post->ID );
		}
		return array(
			'enabled' => $live,
			'note'    => sprintf(
				/* translators: 1: post title, 2: post ID */
				__( 'Post "%1$s" (ID %2$d)', 'wpfair-redirect' ),
				$post->post_title,
				$post->ID
			),
		) + $this->own_address( (string) get_permalink( $post ), $target, $code );
	}

	/**
	 * The redirect of one term.
	 *
	 * @param int    $term_id Term ID.
	 * @param string $target  Target as stored.
	 * @param int    $code    Status code.
	 * @return array<string,mixed>
	 */
	protected function term_redirect( int $term_id, string $target, int $code = 301 ): array {
		$term = get_term( $term_id );
		$link = $term instanceof \WP_Term ? get_term_link( $term ) : null;
		if ( ! is_string( $link ) ) {
			return $this->skip( '?term_id=' . $term_id, __( 'The term of this redirect was deleted or its taxonomy is not registered. Activate the plugin that adds the taxonomy and import again.', 'wpfair-redirect' ) );
		}
		return array(
			'note' => sprintf(
				/* translators: 1: term name, 2: term ID */
				__( 'Term "%1$s" (ID %2$d)', 'wpfair-redirect' ),
				$term->name,
				$term->term_id
			),
		) + $this->own_address( $link, $target, $code );
	}

	/**
	 * A redirect from an address of this site. The other plugins redirect the object wherever it is
	 * reached and drop the query, like WordPress resolves the address.
	 *
	 * @param string $link   Address of the object.
	 * @param string $target Target as stored.
	 * @param int    $code   Status code.
	 * @return array<string,mixed>
	 */
	protected function own_address( string $link, string $target, int $code ): array {
		$parts = Path::split( $link );
		return array(
			'source'       => $parts['path'] . ( '' !== $parts['query'] ? '?' . $parts['query'] : '' ),
			'target'       => $this->text( $target ),
			'status_code'  => $code,
			'ignore_case'  => true,
			'ignore_slash' => true,
			'query_mode'   => 'ignore',
		);
	}
}
