<?php
/**
 * Import from SEO Redirection (#31): table `WP_SEO_Redirection`, 404 log in `WP_SEO_404_links`, both
 * with the base prefix of the network. See docs/IMPORT-SOURCES.md, section seo-redirection.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import\Sources;

use Wpfair\Redirect\Import\Source;
use Wpfair\Redirect\Redirect_Store;

defined( 'ABSPATH' ) || exit;

/**
 * SEO Redirection by Clogica.
 */
class Seo_Redirection extends Source {

	/**
	 * ID.
	 */
	public function id(): string {
		return 'seo-redirection';
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'SEO Redirection';
	}

	/**
	 * Number of redirects.
	 */
	public function detect(): int {
		return $this->count_rows( $this->seo_table( 'WP_SEO_Redirection' ) );
	}

	/**
	 * Number of URLs in the 404 log; the plugin keeps one row per URL.
	 */
	public function detect_404(): int {
		return $this->count_rows( $this->seo_table( 'WP_SEO_404_links' ) );
	}

	/**
	 * Redirects in the order of the table.
	 *
	 * @param int $offset Rows to skip.
	 * @param int $limit  Rows at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read( int $offset, int $limit ): array {
		return array_map( array( $this, 'map' ), $this->rows( $this->seo_table( 'WP_SEO_Redirection' ), $offset, $limit, '1=1', array(), 'ID' ) );
	}

	/**
	 * One row in our form. The plugin compares with MySQL, so case never counts; plain rows match with
	 * and without trailing slash and only when the query is the same.
	 *
	 * @param array<string,mixed> $row Row of `WP_SEO_Redirection`.
	 * @return array<string,mixed>
	 */
	public function map( array $row ): array {
		$from   = $this->text( $row['redirect_from'] ?? '' );
		$to     = $this->text( $row['redirect_to'] ?? '' );
		$code   = (int) $row['redirect_type'];
		$append = 'Folder' === $row['redirect_to_type'] && 2 === (int) $row['redirect_to_folder_settings'];
		if ( ! in_array( $code, array( 301, 302, 307 ), true ) ) {
			return $this->skip( $from, __( 'SEO Redirection sends only 301, 302 and 307; with this code it never redirected. Create the redirect by hand if you need it.', 'wpfair-redirect' ) );
		}
		$item = array(
			'source'       => $from,
			'target'       => $to,
			'status_code'  => $code,
			'ignore_case'  => true,
			'ignore_slash' => true,
			'query_mode'   => 'exact',
			'enabled'      => 1 === (int) $row['enabled'],
		);

		if ( 'Regex' === $row['redirect_from_type'] ) {
			if ( $append ) {
				return $this->skip( $from, __( 'This regex redirect adds the last part of the URL to the target folder, which has no equivalent. Create it again with a capture group and $1 in the target.', 'wpfair-redirect' ) );
			}
			// A MySQL REGEXP: most patterns read the same in PCRE; those that do not compile are skipped.
			$pattern = '' !== (string) $row['regex'] ? $this->text( $row['regex'] ) : $from;
			if ( ! $this->regex_ok( $pattern ) ) {
				return $this->skip( $from, __( 'The regular expression uses MySQL syntax that has no equivalent here. Create the redirect again with a PCRE pattern.', 'wpfair-redirect' ) );
			}
			return array(
				'source'     => $pattern,
				'match_type' => 'regex',
			) + $item;
		}

		if ( 'Folder' === $row['redirect_from_type'] && in_array( (int) $row['redirect_from_folder_settings'], array( 2, 3 ), true ) ) {
			// 2: the folder and what is in it, 3: only what is in it; subfolders 1 excludes deeper paths. The
			// plugin also tries the request with the trailing slash toggled.
			$content = 3 === (int) $row['redirect_from_folder_settings'];
			$rest    = $content ? '+' : '*';
			$pattern = '^' . preg_quote( untrailingslashit( $from ), '#' ) . ( $content ? '/' : '(?:/|$)' );
			$pattern = 1 === (int) $row['redirect_from_subfolders'] ? $pattern . '([^/]' . $rest . ')/?$' : $pattern . '(.' . $rest . ')';
			return array(
				'source'     => $pattern,
				'match_type' => 'regex',
				'target'     => $append ? trailingslashit( $to ) . '$1' : $to,
			) + $item;
		}

		// A page, or a folder with "only the folder": one plain path.
		return $item;
	}

	/**
	 * 404 log, one entry per URL with the time of its first hit; the plugin counts no hits.
	 *
	 * @param int $offset Entries to skip.
	 * @param int $limit  Entries at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read_404( int $offset, int $limit ): array {
		return array_map(
			fn( $row ) => array(
				'url'        => Redirect_Store::clean_source( $this->text( $row['link'] ) ),
				'hits'       => 1,
				'first_seen' => $this->date( $row['ctime'] ),
				'last_seen'  => $this->date( $row['ctime'] ),
				'referrer'   => (string) $row['referrer'],
			),
			$this->rows( $this->seo_table( 'WP_SEO_404_links' ), $offset, $limit, '1=1', array(), 'ID' )
		);
	}

	/**
	 * Table name: the plugin uses the global `$table_prefix`, the base prefix on a network, and the name
	 * is case-sensitive on Linux.
	 *
	 * @param string $name Table name without prefix.
	 */
	private function seo_table( string $name ): string {
		global $wpdb;
		return $wpdb->base_prefix . $name;
	}
}
