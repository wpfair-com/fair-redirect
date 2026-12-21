<?php
/**
 * Base class of an import source (#17): one subclass per plugin in src/import/sources/. A source only
 * reads; it never changes or deletes the other plugin's data, and it works while that plugin is inactive.
 * docs/IMPORT-SOURCES.md says where each plugin keeps its data.
 *
 * A subclass implements id(), label(), detect() and read(); sources with a 404 log also detect_404()
 * and read_404(). read() returns one item per row of the other plugin: the form Redirect_Store::insert()
 * takes, a skip() item with a reason (the dry run says what will not be imported and why), or
 * `array( 'many' => array( … ) )` when one row becomes several redirects.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect\Import;

use Wpfair\Redirect\Redirect_Store;

defined( 'ABSPATH' ) || exit;

/**
 * One plugin whose redirects can be imported.
 */
abstract class Source {

	/**
	 * Tables known to exist, per request.
	 *
	 * @var array<string,bool>
	 */
	private static array $tables = array();

	/**
	 * ID used in REST routes and in the origin `import:<id>`; lowercase letters, digits and hyphens.
	 */
	abstract public function id(): string;

	/**
	 * Name of the plugin as users know it.
	 */
	abstract public function label(): string;

	/**
	 * Number of redirects to import, found cheaply (one COUNT or one option read). 0 when there is no data.
	 */
	abstract public function detect(): int;

	/**
	 * A batch of redirects in the stored form of Redirect_Store, or skip() items.
	 *
	 * @param int $offset Items to skip.
	 * @param int $limit  Items at most.
	 * @return array<int,array<string,mixed>>
	 */
	abstract public function read( int $offset, int $limit ): array;

	/**
	 * Number of 404 log entries to import.
	 */
	public function detect_404(): int {
		return 0;
	}

	/**
	 * A batch of 404 log entries: url (path with query), hits, first_seen, last_seen (UTC), referrer.
	 *
	 * @param int $offset Entries to skip.
	 * @param int $limit  Entries at most.
	 * @return array<int,array<string,mixed>>
	 */
	public function read_404( int $offset, int $limit ): array {
		unset( $offset, $limit );
		return array();
	}

	/**
	 * Hits of the other plugin's statistics that items bring along (#207), for the dry run: item key =>
	 * hits, only for items with any. Sources without statistics return nothing.
	 *
	 * @param array<int,array<string,mixed>> $items Items as read() returned them.
	 * @return array<int,int>|\WP_Error A failed read.
	 */
	public function hits( array $items ) {
		unset( $items );
		return array();
	}

	/**
	 * Whether the other plugin's click log comes along with an import now (#207): the source has one and the
	 * statistics are on. The import then creates each redirect and writes its history in one transaction.
	 *
	 * @return bool|\WP_Error A failed check of the other plugin's tables.
	 */
	public function keeps_history() {
		return false;
	}

	/**
	 * The links of the other plugin whose click log comes along with the redirects an import creates.
	 *
	 * @param array<int,array<string,mixed>> $created Redirect ID => the item it was created from.
	 * @return array<int,int>|\WP_Error Redirect ID => the other plugin's ID of the link; a failed read.
	 */
	public function history_links( array $created ) {
		unset( $created );
		return array();
	}

	/**
	 * The click log of one link as bounded, grouped counts for Stats::import(), only the days the statistics
	 * keep: `days` (day => hits, robots, referred), `agents` (the busiest user agents per day), `countries`,
	 * `referrers` (the busiest per day), and `total` and `last` over every day.
	 *
	 * @param int $link The other plugin's ID of the link.
	 * @return array<string,mixed>|\WP_Error A failed read.
	 */
	public function history( int $link ) {
		unset( $link );
		return array(
			'days'      => array(),
			'agents'    => array(),
			'countries' => array(),
			'referrers' => array(),
			'total'     => 0,
			'last'      => '',
		);
	}

	/**
	 * Whether the plugin deletes its data when it is deleted; users then have to import first.
	 */
	public function drops_data(): bool {
		return false;
	}

	/**
	 * Plugin folders of a source whose folder is not its ID, Pro versions and add-ons included.
	 */
	const FOLDERS = array(
		'aioseo'                  => array( 'all-in-one-seo-pack', 'all-in-one-seo-pack-pro', 'aioseo-redirects' ),
		'betterlinks'             => array( 'betterlinks', 'betterlinks-pro' ),
		'permalink-manager'       => array( 'permalink-manager', 'permalink-manager-pro' ),
		'quick-pagepost-redirect' => array( 'quick-pagepost-redirect-plugin' ),
		'rank-math'               => array( 'seo-by-rank-math' ),
		'seopress'                => array( 'wp-seopress', 'wp-seopress-pro' ),
		'smartcrawl'              => array( 'smartcrawl-seo', 'wpmu-dev-seo' ),
		'the-seo-framework'       => array( 'autodescription' ),
		'yoast-seo-premium'       => array( 'wordpress-seo-premium' ),
	);

	/**
	 * Plugins that do much more than redirects; users keep them and turn off only their redirects.
	 */
	const SUITES = array( 'aioseo', 'permalink-manager', 'rank-math', 'seopress', 'siteseo', 'slim-seo', 'smartcrawl', 'squirrly-seo', 'the-seo-framework', 'yoast-seo-premium' );

	/**
	 * Folders the plugin may be installed in.
	 *
	 * @return string[]
	 */
	public function folders(): array {
		return self::FOLDERS[ $this->id() ] ?? array( $this->id() );
	}

	/**
	 * Whether the plugin is active on this site or the network. While it is, it keeps redirecting what was
	 * imported, often before wpfair Redirect (Rank Math on `wp`, wpfair Redirect on `template_redirect`).
	 */
	public function active(): bool {
		$active = array_merge( (array) get_option( 'active_plugins', array() ), array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		foreach ( $active as $file ) {
			if ( in_array( strtok( (string) $file, '/' ), $this->folders(), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * How to turn off the redirects of the plugin after an import, one or two sentences.
	 */
	public function turn_off(): string {
		if ( in_array( $this->id(), self::SUITES, true ) ) {
			return sprintf(
				/* translators: %s: plugin name */
				__( 'Turn off the redirects in the settings of %s, or delete them there once you have checked the import.', 'wpfair-redirect' ),
				$this->label()
			);
		}
		return sprintf(
			/* translators: %s: plugin name */
			__( 'Deactivate %s on the Plugins screen once you have checked the import.', 'wpfair-redirect' ),
			$this->label()
		);
	}

	/**
	 * The admin page where its redirects are turned off.
	 */
	public function turn_off_url(): string {
		return admin_url( 'plugins.php' );
	}

	/**
	 * Something users should know before importing, or ''. One or two sentences.
	 */
	public function notes(): string {
		return '';
	}

	/**
	 * An item that is not imported, with the reason shown in the dry run.
	 *
	 * @param string $source Source as the other plugin stores it.
	 * @param string $reason Why it is skipped; a sentence for users.
	 * @return array{skip: string, source: string}
	 */
	protected function skip( string $source, string $reason ): array {
		return array(
			'skip'   => $reason,
			'source' => $source,
		);
	}

	/**
	 * Table name with the site's prefix.
	 *
	 * @param string $name Table name without prefix.
	 */
	protected function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . $name;
	}

	/**
	 * Whether a table exists; false also when the check fails.
	 *
	 * @param string $table Full table name.
	 */
	protected function table_exists( string $table ): bool {
		return true === $this->table_check( $table );
	}

	/**
	 * Whether a table exists, cached per request; a failed check is an error and not cached (#207).
	 *
	 * @param string $table Full table name.
	 * @return bool|\WP_Error
	 */
	protected function table_check( string $table ) {
		global $wpdb;
		if ( ! isset( self::$tables[ $table ] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads another plugin's schema, once per request.
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
			if ( '' !== $wpdb->last_error ) {
				return new \WP_Error( 'wpfair_redirect_source_read', __( 'The data of the other plugin could not be read. Try again in a moment.', 'wpfair-redirect' ), array( 'status' => 500 ) );
			}
			self::$tables[ $table ] = $table === $found;
		}
		return self::$tables[ $table ];
	}

	/**
	 * Rows of another plugin's table in a stable order.
	 *
	 * @param string           $table  Full table name.
	 * @param int              $offset Rows to skip.
	 * @param int              $limit  Rows at most.
	 * @param string           $where  WHERE clause with placeholders, '1=1' for all.
	 * @param array<int,mixed> $values Values of the placeholders.
	 * @param string           $order  Column to order by.
	 * @return array<int,array<string,mixed>>
	 */
	protected function rows( string $table, int $offset, int $limit, string $where = '1=1', array $values = array(), string $order = 'id' ): array {
		global $wpdb;
		if ( ! $this->table_exists( $table ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- reads another plugin's table in batches; $where holds placeholders only.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE $where ORDER BY %i ASC LIMIT %d OFFSET %d", array_merge( array( $table ), $values, array( $order, $limit, $offset ) ) ), ARRAY_A );
	}

	/**
	 * Number of rows of another plugin's table; 0 when it does not exist.
	 *
	 * @param string           $table  Full table name.
	 * @param string           $where  WHERE clause with placeholders.
	 * @param array<int,mixed> $values Values of the placeholders.
	 */
	protected function count_rows( string $table, string $where = '1=1', array $values = array() ): int {
		global $wpdb;
		if ( ! $this->table_exists( $table ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- counts another plugin's rows; $where holds placeholders only.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE $where", array_merge( array( $table ), $values ) ) );
	}

	/**
	 * Posts of a type with their meta, read with SQL because the post type is registered only while the
	 * other plugin is active.
	 *
	 * @param string   $type     Post type.
	 * @param string[] $statuses Post statuses.
	 * @param int      $offset   Posts to skip.
	 * @param int      $limit    Posts at most.
	 * @return array<int,array{post: array<string,mixed>, meta: array<string,string>}>
	 */
	protected function posts( string $type, array $statuses, int $offset, int $limit ): array {
		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the post type is not registered while the other plugin is inactive; $in holds placeholders only.
		$posts = (array) $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title, post_name, post_status, post_date_gmt, menu_order, post_content FROM %i WHERE post_type = %s AND post_status IN ($in) ORDER BY menu_order ASC, ID ASC LIMIT %d OFFSET %d", array_merge( array( $wpdb->posts, $type ), $statuses, array( $limit, $offset ) ) ), ARRAY_A );
		$items = array();
		foreach ( $posts as $post ) {
			$meta = array();
			foreach ( (array) get_post_meta( (int) $post['ID'] ) as $key => $values ) {
				$meta[ $key ] = (string) ( $values[0] ?? '' );
			}
			$items[] = array(
				'post' => $post,
				'meta' => $meta,
			);
		}
		return $items;
	}

	/**
	 * Number of posts of a type.
	 *
	 * @param string   $type     Post type.
	 * @param string[] $statuses Post statuses.
	 */
	protected function count_posts( string $type, array $statuses ): int {
		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- see posts().
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE post_type = %s AND post_status IN ($in)", array_merge( array( $wpdb->posts, $type ), $statuses ) ) );
	}

	/**
	 * Posts that carry a meta key with a non-empty value, with that value: for plugins that store one
	 * redirect per post.
	 *
	 * @param string $key    Meta key.
	 * @param int    $offset Rows to skip.
	 * @param int    $limit  Rows at most.
	 * @return array<int,array{post_id: int, value: string}>
	 */
	protected function meta_rows( string $key, int $offset, int $limit ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one indexed lookup by meta key, in batches.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM %i WHERE meta_key = %s AND meta_value <> '' ORDER BY meta_id ASC LIMIT %d OFFSET %d", $wpdb->postmeta, $key, $limit, $offset ), ARRAY_A );
		return array_map(
			static fn( $row ) => array(
				'post_id' => (int) $row['post_id'],
				'value'   => (string) $row['meta_value'],
			),
			$rows
		);
	}

	/**
	 * Number of posts with a non-empty meta value.
	 *
	 * @param string $key Meta key.
	 */
	protected function count_meta( string $key ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one indexed count by meta key.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE meta_key = %s AND meta_value <> ''", $wpdb->postmeta, $key ) );
	}

	/**
	 * An option as an array; WordPress unserializes it like every option it loads.
	 *
	 * @param string $name Option name.
	 * @return array<mixed>
	 */
	protected function option_array( string $name ): array {
		$value = get_option( $name, array() );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * A serialized value from another plugin's table, without objects: classes are never instantiated, so
	 * a crafted value cannot run code.
	 *
	 * @param mixed $value Stored value.
	 * @return mixed
	 */
	protected function unserialize_plain( $value ) {
		if ( ! is_string( $value ) || ! is_serialized( $value ) ) {
			return $value;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- allowed_classes false: arrays and scalars only, see above.
		return unserialize( trim( $value ), array( 'allowed_classes' => false ) );
	}

	/**
	 * Text as stored by plugins that run values through esc_url() or esc_html(): entities decoded, trimmed.
	 *
	 * @param mixed $value Stored value.
	 */
	protected function text( $value ): string {
		return trim( html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * A PCRE pattern with delimiters and flags split into pattern and case flag; patterns without
	 * delimiters come back as they are.
	 *
	 * @param string $pattern Stored pattern.
	 * @return array{0: string, 1: bool} Pattern without delimiters, whether it ignores case.
	 */
	protected function split_regex( string $pattern ): array {
		if ( preg_match( '/^([@#~\/!%|])(.*)\1([imsxuUD]*)$/s', $pattern, $m ) ) {
			return array( str_replace( '\\' . $m[1], $m[1], $m[2] ), str_contains( $m[3], 'i' ) );
		}
		return array( $pattern, false );
	}

	/**
	 * Regex item for "contains", "starts with" or "ends with" rules, which are plain text.
	 *
	 * @param string $text Text to look for.
	 * @param string $mode contains, starts or ends.
	 */
	protected function text_rule( string $text, string $mode ): string {
		// Not ~: Redirect_Store::regex() escapes the ~ delimiter itself.
		$quoted = preg_quote( $text, '#' );
		if ( 'starts' === $mode ) {
			return '^' . ( str_starts_with( $text, '/' ) ? '' : '/' ) . $quoted;
		}
		return 'ends' === $mode ? $quoted . '$' : $quoted;
	}

	/**
	 * Whether a pattern compiles in our matcher.
	 *
	 * @param string $pattern     Pattern without delimiters.
	 * @param bool   $ignore_case Case-insensitive.
	 */
	protected function regex_ok( string $pattern, bool $ignore_case = true ): bool {
		return Redirect_Store::regex_valid( $pattern, $ignore_case );
	}

	/**
	 * Date of another plugin in UTC `Y-m-d H:i:s`, or null for empty and zero dates.
	 *
	 * @param mixed $value Date string or Unix time.
	 * @param bool  $local Whether a date string is in the site's time zone.
	 */
	protected function date( $value, bool $local = false ): ?string {
		if ( ! $value || str_starts_with( (string) $value, '0000' ) || str_starts_with( (string) $value, '1970' ) ) {
			return null;
		}
		if ( is_numeric( $value ) ) {
			return gmdate( 'Y-m-d H:i:s', (int) $value );
		}
		return $local ? get_gmt_from_date( (string) $value ) : gmdate( 'Y-m-d H:i:s', (int) strtotime( (string) $value . ' UTC' ) );
	}
}
