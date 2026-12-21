<?php
/**
 * Import from SEOPress (#22): redirects of single posts and terms in `_seopress_redirections_*` meta
 * (free), the redirect manager as posts of type `seopress_404` with the same meta (Pro), and the 404 log
 * as `seopress_404` posts without a redirect type. See docs/IMPORT-SOURCES.md, section SEOPress.
 * SiteSEO, a fork with the prefix `siteseo`, extends this class.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;
use Wpfair\Redirect\Path;
use Wpfair\Redirect\Redirect_Store;

defined( 'ABSPATH' ) || exit;

/**
 * SEOPress, free and Pro.
 */
class Seopress extends Source {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'seopress';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'SEOPress';
	}

	/**
	 * Prefix of the meta keys and the post type.
	 */
	protected function prefix(): string {
		return 'seopress';
	}

	/**
	 * Values of `_<prefix>_redirections_enabled` that mean on.
	 *
	 * @return string[]
	 */
	protected function enabled_values(): array {
		return array( 'yes' );
	}

	/**
	 * Whether the post type also holds the 404 log.
	 */
	protected function has_log(): bool {
		return true;
	}

	/**
	 * Regex delimiters and the defaults of Pro are not documented.
	 */
	public function notes(): string {
		return __( 'Redirects of single posts and terms use their current URL as the source. The redirect manager of the Pro version is not documented, so check regular expressions in the dry run.', 'wpfair-redirect' );
	}

	/**
	 * Meta key of a redirect field.
	 *
	 * @param string $field enabled, type, value, param, logged_status or enabled_regex.
	 */
	protected function key( string $field ): string {
		return '_' . $this->prefix() . '_redirections_' . $field;
	}

	/**
	 * Post type of the redirect manager.
	 */
	protected function post_type(): string {
		return $this->prefix() . '_404';
	}

	/**
	 * Query listing every redirect as kind (manager, post, term) and object ID, with its values.
	 *
	 * @return array{0: string, 1: array<int,mixed>}
	 */
	private function union(): array {
		global $wpdb;
		$on  = $this->enabled_values();
		$in  = implode( ',', array_fill( 0, count( $on ), '%s' ) );
		$sql = "SELECT 'manager' AS kind, p.ID AS id FROM %i p WHERE p.post_type = %s AND p.post_status <> 'trash' AND EXISTS (SELECT 1 FROM %i m WHERE m.post_id = p.ID AND m.meta_key = %s AND m.meta_value <> '')
			UNION ALL SELECT DISTINCT 'post', m.post_id FROM %i m JOIN %i p ON p.ID = m.post_id WHERE m.meta_key = %s AND m.meta_value IN ($in) AND p.post_type <> %s
			UNION ALL SELECT DISTINCT 'term', t.term_id FROM %i t WHERE t.meta_key = %s AND t.meta_value IN ($in)";
		return array(
			$sql,
			array_merge(
				array( $wpdb->posts, $this->post_type(), $wpdb->postmeta, $this->key( 'type' ) ),
				array( $wpdb->postmeta, $wpdb->posts, $this->key( 'enabled' ) ),
				$on,
				array( $this->post_type(), $wpdb->termmeta, $this->key( 'enabled' ) ),
				$on
			),
		);
	}

	/**
	 * Number of redirects: manager entries with a type, plus posts and terms with an enabled redirect.
	 */
	public function detect(): int {
		global $wpdb;
		list( $sql, $values ) = $this->union();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the post type is not registered while the plugin is inactive; $sql holds placeholders only.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM ($sql) AS r", $values ) );
	}

	/**
	 * Redirects: the manager first, then posts, then terms.
	 *
	 * @param int $offset Rows to skip.
	 * @param int $limit  Rows at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read( int $offset, int $limit ): array {
		global $wpdb;
		list( $sql, $values ) = $this->union();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- see detect().
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT kind, id FROM ($sql) AS r ORDER BY kind ASC, id ASC LIMIT %d OFFSET %d", array_merge( $values, array( $limit, $offset ) ) ), ARRAY_A );
		$items = array();
		foreach ( $rows as $row ) {
			$id = (int) $row['id'];
			if ( 'manager' === $row['kind'] ) {
				$items[] = $this->manager( $id );
			} elseif ( 'post' === $row['kind'] ) {
				$items[] = $this->post( $id );
			} else {
				$items[] = $this->term( $id );
			}
		}
		return $items;
	}

	/**
	 * Fields both kinds share: target, code, login condition.
	 *
	 * @param callable $meta   Returns one meta value by key.
	 * @param string   $source Source for skip reasons.
	 * @return array<string,mixed> Fields, or a skip item.
	 */
	private function common( callable $meta, string $source ): array {
		$code = (int) $meta( $this->key( 'type' ) );
		if ( ! in_array( $code, Redirect_Store::CODES, true ) ) {
			return $this->skip(
				$source,
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'Status code %d is not supported. Create the redirect by hand with another code.', 'wpfair-redirect' ),
					$code
				)
			);
		}
		$item  = array(
			'target'      => $this->text( $meta( $this->key( 'value' ) ) ),
			'status_code' => $code,
		);
		$login = array(
			'only_logged_in'     => 'in',
			'only_not_logged_in' => 'out',
		)[ (string) $meta( $this->key( 'logged_status' ) ) ] ?? '';
		if ( $login ) {
			$item['conditions'] = array(
				array(
					'type'  => 'login',
					'value' => $login,
				),
			);
		}
		return $item;
	}

	/**
	 * One entry of the redirect manager: source in the title, published means active.
	 *
	 * @param int $id Post ID.
	 * @return array<string,mixed>
	 */
	private function manager( int $id ): array {
		$post   = get_post( $id );
		$source = $post ? $this->text( $post->post_title ) : '';
		$meta   = static fn( string $key ) => (string) get_post_meta( $id, $key, true );
		$item   = $this->common( $meta, $source );
		if ( isset( $item['skip'] ) || ! $post ) {
			return $item;
		}
		$item += array(
			'source'       => $source,
			'enabled'      => 'publish' === $post->post_status && in_array( $meta( $this->key( 'enabled' ) ), $this->enabled_values(), true ),
			'ignore_slash' => true,
			// exact_match is assumed when the field is missing.
			'query_mode'   => array(
				'without_param'      => 'ignore',
				'with_ignored_param' => 'pass',
			)[ $meta( $this->key( 'param' ) ) ] ?? 'exact',
		);
		if ( in_array( $meta( $this->key( 'enabled_regex' ) ), $this->enabled_values(), true ) ) {
			list( $regex, $case ) = $this->split_regex( $source );
			$regex                = (string) preg_replace( '#^\^(?!/)#', '^/', $regex );
			if ( ! $this->regex_ok( $regex, $case ) ) {
				return $this->skip( $source, __( 'This regular expression does not work in wpfair Redirect. Rewrite it and create the redirect by hand.', 'wpfair-redirect' ) );
			}
			$item['source']      = $regex;
			$item['match_type']  = 'regex';
			$item['ignore_case'] = $case;
			$item['query_mode']  = 'ignore' === $item['query_mode'] ? 'ignore' : 'pass';
		}
		return $item;
	}

	/**
	 * Redirect of a single post: its current URL is the source.
	 *
	 * @param int $id Post ID.
	 * @return array<string,mixed>
	 */
	private function post( int $id ): array {
		$post = get_post( $id );
		$link = $post ? (string) get_permalink( $post ) : '';
		if ( ! $post || 'publish' !== $post->post_status || '' === $link ) {
			return $this->skip(
				$link ? $link : '#' . $id,
				__( 'The post is not published, so it has no URL to redirect from. Publish it and import again, or create the redirect by hand.', 'wpfair-redirect' )
			);
		}
		$item = $this->common( static fn( string $key ) => (string) get_post_meta( $id, $key, true ), $link );
		if ( isset( $item['skip'] ) ) {
			return $item;
		}
		return $item + array(
			'source'       => $this->path( $link ),
			'ignore_slash' => true,
			'query_mode'   => 'ignore',
			/* translators: %s: post title */
			'note'         => sprintf( __( 'Redirect of the post "%s"', 'wpfair-redirect' ), $post->post_title ),
		);
	}

	/**
	 * Redirect of a term archive: its current URL is the source.
	 *
	 * @param int $id Term ID.
	 * @return array<string,mixed>
	 */
	private function term( int $id ): array {
		$term = get_term( $id );
		$link = $term instanceof \WP_Term ? get_term_link( $term ) : '';
		if ( ! $term instanceof \WP_Term || ! is_string( $link ) ) {
			return $this->skip( '#' . $id, __( 'The term no longer exists or its taxonomy is not active, so it has no URL to redirect from. Create the redirect by hand.', 'wpfair-redirect' ) );
		}
		$item = $this->common( static fn( string $key ) => (string) get_term_meta( $id, $key, true ), $link );
		if ( isset( $item['skip'] ) ) {
			return $item;
		}
		return $item + array(
			'source'       => $this->path( $link ),
			'ignore_slash' => true,
			'query_mode'   => 'ignore',
			/* translators: %s: term name */
			'note'         => sprintf( __( 'Redirect of the term "%s"', 'wpfair-redirect' ), $term->name ),
		);
	}

	/**
	 * Path with query of a URL of this site.
	 *
	 * @param string $url URL.
	 */
	private function path( string $url ): string {
		$parts = Path::split( $url );
		return $parts['path'] . ( '' !== $parts['query'] ? '?' . $parts['query'] : '' );
	}

	/**
	 * Number of 404 log entries: manager posts without a redirect type.
	 */
	public function detect_404(): int {
		global $wpdb;
		if ( ! $this->has_log() ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the post type is not registered while the plugin is inactive.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i p WHERE p.post_type = %s AND p.post_status <> 'trash' AND NOT EXISTS (SELECT 1 FROM %i m WHERE m.post_id = p.ID AND m.meta_key = %s AND m.meta_value <> '')", $wpdb->posts, $this->post_type(), $wpdb->postmeta, $this->key( 'type' ) ) );
	}

	/**
	 * 404 log. SEOPress keeps no counter or referrer that is known, so each URL counts once.
	 *
	 * @param int $offset Entries to skip.
	 * @param int $limit  Entries at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read_404( int $offset, int $limit ): array {
		global $wpdb;
		if ( ! $this->has_log() ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the post type is not registered while the plugin is inactive.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT p.post_title, p.post_date_gmt, p.post_modified_gmt FROM %i p WHERE p.post_type = %s AND p.post_status <> 'trash' AND NOT EXISTS (SELECT 1 FROM %i m WHERE m.post_id = p.ID AND m.meta_key = %s AND m.meta_value <> '') ORDER BY p.ID ASC LIMIT %d OFFSET %d", $wpdb->posts, $this->post_type(), $wpdb->postmeta, $this->key( 'type' ), $limit, $offset ), ARRAY_A );
		return array_map(
			fn( $row ) => array(
				'url'        => $this->path( $this->text( $row['post_title'] ) ),
				'hits'       => 1,
				'first_seen' => $this->date( $row['post_date_gmt'] ),
				'last_seen'  => $this->date( $row['post_modified_gmt'] ),
				'referrer'   => '',
			),
			$rows
		);
	}
}
