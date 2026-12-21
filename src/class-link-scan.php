<?php
/**
 * Broken links (#89): finds the links and images in published content and custom menu links, and checks
 * where they lead. Internal links are checked on the site itself; external links only while the setting
 * check_external is on, by every scan, with the same polite request as the target check (#60).
 *
 * A scan runs in steps, so neither a REST request nor a cron run hits its time limit: posts, menus, prune,
 * check. The state lives in one option that is not autoloaded; the admin page and the weekly event both
 * advance it.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect;

defined( 'ABSPATH' ) || exit;

/**
 * Scan, check and store of the links in the content.
 */
class Link_Scan {

	/** Weekly event while the setting is on. */
	const EVENT = 'wpfair_redirect_link_scan';

	/** Option with the state of the current or last scan. */
	const STATE = 'wpfair_redirect_link_scan';

	/** Posts or menu items read per step. */
	const OBJECTS = 100;

	/** Links stored per post at most; a page with more is a link list, not content to repair. */
	const MAX_LINKS = 500;

	/** URLs checked per step at most; the deadline usually ends a step with external links first. */
	const BATCH = 25;

	/** Header that marks the site's own check request, so it counts no hit and logs no 404. */
	const HEADER = 'X-Wpfair-Redirect-Check';

	/** Option with the secret of the check request and until when it is valid. */
	const TOKEN = 'wpfair_redirect_link_check';

	/**
	 * Failed checks, each at least RETRY_GAP after the one before, before an external link is listed (#143):
	 * hosts throttle or block a site that checks them, then answer with errors although the page works.
	 */
	const RETRIES = 3;

	/** The same for an external link that answers not found or gone (404, 410, 451): a clearer answer. */
	const RETRIES_GONE = 2;

	/** Seconds between two failed checks that both count, and between two scans that ask an external URL. */
	const RETRY_GAP = DAY_IN_SECONDS;

	/** Seconds between two requests to the same external host. */
	const HOST_GAP = 10;

	/** Transient with the time of the last request per external host, so steps and cron runs share it. */
	const HOSTS = 'wpfair_redirect_link_hosts';

	/** Lock of the check: one request at a time asks URLs, so two steps (REST and cron) never ask one host together. */
	const LOCK = 'wpfair_redirect_link_check_lock';

	/**
	 * Registers the hooks: the weekly event, and keeping the found links current when content changes.
	 */
	public static function init(): void {
		add_action( self::EVENT, array( self::class, 'cron' ) );
		add_action( self::EVENT . '_more', array( self::class, 'cron_more' ) );
		add_action(
			'init',
			static function (): void {
				$on        = ! empty( wpfair_redirect_get_settings()['check_links'] );
				$scheduled = wp_next_scheduled( self::EVENT );
				if ( $on && ! $scheduled ) {
					wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', self::EVENT );
				} elseif ( ! $on && ( $scheduled || wp_next_scheduled( self::EVENT . '_more' ) ) ) {
					wp_clear_scheduled_hook( self::EVENT );
					wp_clear_scheduled_hook( self::EVENT . '_more' );
				}
			}
		);
		add_action( 'save_post', array( self::class, 'post_saved' ), 20, 2 );
		add_action( 'deleted_post', array( self::class, 'post_deleted' ), 10, 2 );
		add_action( 'wp_update_nav_menu_item', array( self::class, 'menu_item_saved' ), 10, 2 );
		// ACF saves its fields during save_post, before post_saved() at 20; options pages only fire this.
		add_action(
			'acf/save_post',
			static function ( $post_id ): void {
				if ( 'idle' === self::state()['phase'] ) {
					return;
				}
				// A form that saves only fields (acf_form()) fires no save_post afterwards.
				if ( is_numeric( $post_id ) ) {
					if ( ! wp_is_post_revision( (int) $post_id ) && ! wp_is_post_autosave( (int) $post_id ) ) {
						self::scan_post( (int) $post_id );
					}
				} elseif ( in_array( $post_id, self::option_prefixes(), true ) ) {
					self::scan_options();
				}
			},
			20
		);
		// A new or changed redirect can fix a broken internal link or make a working one redirect.
		add_action( 'wpfair_redirect_redirects_changed', array( self::class, 'redirects_changed' ) );
	}

	/**
	 * Name of the table.
	 */
	public static function table(): string {
		return wpfair_redirect_tables()['links'];
	}

	/**
	 * The weekly run: a new scan, as far as 25 seconds go; the rest in five minutes.
	 */
	public static function cron(): void {
		if ( empty( wpfair_redirect_get_settings()['check_links'] ) ) {
			return;
		}
		if ( ! self::running() ) {
			self::start( ! empty( wpfair_redirect_get_settings()['check_external'] ) );
		}
		self::cron_more();
	}

	/**
	 * Continues the weekly run.
	 */
	public static function cron_more(): void {
		// Turned off after the event was queued: send nothing more.
		if ( empty( wpfair_redirect_get_settings()['check_links'] ) || ! self::running() ) {
			return;
		}
		self::step( microtime( true ) + 25 );
		if ( self::running() && ! wp_next_scheduled( self::EVENT . '_more' ) ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, self::EVENT . '_more' );
		}
	}

	/**
	 * State of the current or last scan.
	 *
	 * @return array{phase: string, started: string, finished: string, cursor: int, external: bool, local: bool, scanned: int, checked: int}
	 *         phase: idle (never ran), posts, menus, options, prune, check, done.
	 */
	public static function state(): array {
		$stored = get_option( self::STATE );
		$state  = array_merge(
			array(
				'phase'    => 'idle',
				'started'  => '',
				'finished' => '',
				'cursor'   => 0,
				'external' => false,
				'local'    => false,
				'scanned'  => 0,
				'checked'  => 0,
			),
			is_array( $stored ) ? $stored : array()
		);
		return array(
			'phase'    => (string) $state['phase'],
			'started'  => (string) $state['started'],
			'finished' => (string) $state['finished'],
			'cursor'   => (int) $state['cursor'],
			'external' => (bool) $state['external'],
			'local'    => (bool) $state['local'],
			'scanned'  => (int) $state['scanned'],
			'checked'  => (int) $state['checked'],
		);
	}

	/**
	 * Whether a scan is under way.
	 */
	public static function running(): bool {
		return ! in_array( self::state()['phase'], array( 'idle', 'done' ), true );
	}

	/**
	 * Starts a new scan; a running one is replaced.
	 *
	 * @param bool $external Check external links too.
	 * @return array<string,mixed> State.
	 */
	public static function start( bool $external ): array {
		$state = array(
			'phase'    => 'posts',
			'started'  => current_time( 'mysql', true ),
			'finished' => '',
			'cursor'   => 0,
			'external' => $external,
			'local'    => false,
			'scanned'  => 0,
			'checked'  => 0,
		);
		update_option( self::STATE, $state, false );
		return $state;
	}

	/**
	 * Advances the scan until it is done or the deadline has passed. Each part is small enough to finish
	 * after the deadline without hitting the request's time limit.
	 *
	 * @param float $deadline microtime( true ) after which no new part starts.
	 * @return array<string,mixed> State.
	 */
	public static function step( float $deadline ): array {
		$state = self::state();
		while ( ! in_array( $state['phase'], array( 'idle', 'done' ), true ) ) {
			switch ( $state['phase'] ) {
				case 'posts':
				case 'menus':
					$ids = 'posts' === $state['phase'] ? self::post_ids( $state['cursor'] ) : self::menu_item_ids( $state['cursor'] );
					foreach ( $ids as $id ) {
						if ( 'posts' === $state['phase'] ) {
							self::scan_post( $id );
						} else {
							self::scan_menu_item( $id );
						}
						$state['cursor'] = $id;
						++$state['scanned'];
					}
					if ( count( $ids ) < self::OBJECTS ) {
						$state['phase']  = 'posts' === $state['phase'] ? 'menus' : 'options';
						$state['cursor'] = 0;
					}
					break;
				case 'options':
					self::scan_options();
					$state['phase'] = 'prune';
					break;
				case 'prune':
					// Posts that were unpublished or deleted while no hook ran (an import, a direct query).
					self::prune( $state['started'] );
					$state['phase'] = 'check';
					break;
				default:
					$result            = self::check( $state['started'], $state['external'], $deadline );
					$state['checked'] += $result['checked'];
					$state['local']    = $state['local'] || $result['local'];
					if ( ! $result['checked'] && $result['waiting'] && $result['remaining'] ) {
						// Only waited (a host, or another request's check): the next step goes on, this one ends.
						update_option( self::STATE, $state, false );
						return $state;
					}
					// Nothing checked while URLs wait for their host (#143) is not the end of the scan.
					if ( ( ! $result['checked'] && ! $result['waiting'] ) || ! $result['remaining'] ) {
						$state['phase']    = 'done';
						$state['finished'] = current_time( 'mysql', true );
					}
			}
			update_option( self::STATE, $state, false );
			if ( microtime( true ) >= $deadline ) {
				break;
			}
		}
		return $state;
	}

	/**
	 * IDs of published posts of public types after an ID, in order.
	 *
	 * @param int $after Last ID done.
	 * @return int[]
	 */
	private static function post_ids( int $after ): array {
		global $wpdb;
		$types = self::post_types();
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- IDs after a cursor, which WP_Query cannot express; $in holds placeholders only.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE ID > %d AND post_status = 'publish' AND post_type IN ($in) ORDER BY ID LIMIT %d", array_merge( array( $wpdb->posts, $after ), $types, array( self::OBJECTS ) ) ) ) );
	}

	/**
	 * IDs of custom menu links after an ID. Menu items that point to a post or term follow it by themselves.
	 *
	 * @param int $after Last ID done.
	 * @return int[]
	 */
	private static function menu_item_ids( int $after ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- IDs after a cursor, joined with one meta key.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM %i p INNER JOIN %i m ON m.post_id = p.ID AND m.meta_key = '_menu_item_type' AND m.meta_value = 'custom' WHERE p.ID > %d AND p.post_type = 'nav_menu_item' AND p.post_status = 'publish' ORDER BY p.ID LIMIT %d", $wpdb->posts, $wpdb->postmeta, $after, self::OBJECTS ) ) );
	}

	/**
	 * Post types whose content is scanned: the public ones, without attachments.
	 *
	 * @return string[]
	 */
	private static function post_types(): array {
		return array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
	}

	/**
	 * Reads the links of one post and stores them; a post that is not published loses its links.
	 *
	 * @param int $id Post ID.
	 */
	public static function scan_post( int $id ): void {
		$post = get_post( $id );
		if ( ! $post || 'publish' !== $post->post_status || ! in_array( $post->post_type, self::post_types(), true ) ) {
			self::forget( 'post', $id );
			return;
		}
		$base = (string) get_permalink( $post );
		$base = '' !== $base ? $base : home_url( '/' );
		self::store(
			'post',
			$id,
			array_merge(
				self::extract( (string) $post->post_content, $base ),
				self::acf_blocks( (string) $post->post_content, $base ),
				self::acf_fields( (array) get_post_meta( $id ), $base )
			)
		);
	}

	/**
	 * Reads the ACF options pages (header and footer links, for example) and stores their links (#93).
	 */
	public static function scan_options(): void {
		global $wpdb;
		$meta = array();
		foreach ( self::option_prefixes() as $prefix ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- every option of one options page at once; the options API cannot select by prefix.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like( $prefix . '_' ) . '%', $wpdb->esc_like( '_' . $prefix . '_' ) . '%' ), ARRAY_A );
			foreach ( $rows as $row ) {
				// The same shape as post meta: options_K is the value, _options_K the field key. The full option
				// name is the place, so the label finds its field again.
				$meta[ (string) $row['option_name'] ] = array( $row['option_value'] );
			}
		}
		self::store( 'option', 0, self::acf_fields( $meta, home_url( '/' ) ) );
	}

	/**
	 * Where ACF options pages store their values: `options`, and the storage ID of every options page
	 * registered with its own (`post_id` => `options2`). Numeric IDs and `user_1`, `term_5` and the like
	 * belong to posts, users and terms.
	 *
	 * @return string[]
	 */
	private static function option_prefixes(): array {
		$prefixes = array( 'options' );
		if ( function_exists( 'acf_get_options_pages' ) ) {
			foreach ( (array) acf_get_options_pages() as $page ) {
				$id = is_array( $page ) ? (string) ( $page['post_id'] ?? '' ) : '';
				// ACF reads `user_1`, `term_5` and the like as a user, term or comment; any other ID is
				// options storage, also `user_settings` (acf_decode_post_id()).
				if ( '' !== $id && ! is_numeric( $id ) && ! preg_match( '/^(post|user|term|comment|widget|block)_\d+$/', $id ) && preg_match( '/^[a-z0-9_-]+$/i', $id ) ) {
					$prefixes[] = $id;
				}
			}
		}
		return array_values( array_unique( $prefixes ) );
	}

	/**
	 * The links in ACF fields: a meta key K counts when _K holds an ACF field key, so Flexible Content,
	 * Repeater and Group sub fields count at any depth, and other plugins' meta does not. HTML (WYSIWYG,
	 * text area) goes through extract(), a URL field is taken as it is, a Link field by its `url`.
	 *
	 * @param array<string,array<int,mixed>> $meta Meta as get_post_meta( $id ) returns it.
	 * @param string                         $base URL that relative links are relative to.
	 * @return array<int,array{url: string, kind: string, place: string}>
	 */
	public static function acf_fields( array $meta, string $base ): array {
		$links = array();
		foreach ( $meta as $key => $values ) {
			$key = (string) $key;
			if ( str_starts_with( $key, '_' ) || ! str_starts_with( (string) ( $meta[ '_' . $key ][0] ?? '' ), 'field_' ) ) {
				continue;
			}
			foreach ( self::values( maybe_unserialize( $values[0] ?? '' ), $base ) as $link ) {
				$links[] = $link + array( 'place' => $key );
			}
		}
		return $links;
	}

	/**
	 * The links in the data of ACF blocks (`acf/…`), which ACF keeps as block attributes, not as HTML.
	 *
	 * @param string $content Post content.
	 * @param string $base    URL that relative links are relative to.
	 * @return array<int,array{url: string, kind: string, place: string}>
	 */
	public static function acf_blocks( string $content, string $base ): array {
		if ( ! str_contains( $content, '<!-- wp:acf/' ) ) {
			return array();
		}
		$links = array();
		$walk  = static function ( array $blocks ) use ( &$walk, &$links, $base ): void {
			foreach ( $blocks as $block ) {
				$name = (string) ( $block['blockName'] ?? '' );
				if ( str_starts_with( $name, 'acf/' ) && is_array( $block['attrs']['data'] ?? null ) ) {
					$data = $block['attrs']['data'];
					foreach ( $data as $key => $value ) {
						if ( str_starts_with( (string) $key, '_' ) ) {
							continue;
						}
						foreach ( self::values( $value, $base ) as $link ) {
							// Block name, field name and, when ACF stored it, the field key for the label.
							$links[] = $link + array( 'place' => trim( $name . ' ' . $key . ' ' . ( is_string( $data[ '_' . $key ] ?? null ) ? $data[ '_' . $key ] : '' ) ) );
						}
					}
				}
				$walk( (array) ( $block['innerBlocks'] ?? array() ) );
			}
		};
		$walk( parse_blocks( $content ) );
		return $links;
	}

	/**
	 * The links in one field value: HTML, a URL or path on its own, or a Link field array with `url`.
	 *
	 * @param mixed  $value Field value.
	 * @param string $base  URL that relative links are relative to.
	 * @return array<int,array{url: string, kind: string}>
	 */
	private static function values( $value, string $base ): array {
		if ( is_array( $value ) ) {
			$url = isset( $value['url'] ) && is_string( $value['url'] ) ? self::normalize( $value['url'], $base ) : '';
			return '' !== $url ? array(
				array(
					'url'  => $url,
					'kind' => 'link',
					'text' => self::text( is_string( $value['title'] ?? null ) ? $value['title'] : '' ),
				),
			) : array();
		}
		if ( ! is_string( $value ) ) {
			return array();
		}
		$value = trim( $value );
		if ( str_contains( $value, '<' ) ) {
			return self::extract( $value, $base );
		}
		// A URL field, or a text field that holds nothing but a URL or a path.
		if ( preg_match( '#^(https?:)?//|^/[^/\s]#i', $value ) ) {
			$url = self::normalize( $value, $base );
			return '' !== $url ? array(
				array(
					'url'  => $url,
					'kind' => 'link',
				),
			) : array();
		}
		return array();
	}

	/**
	 * Reads the URL of one custom menu link and stores it.
	 *
	 * @param int $id Menu item ID.
	 */
	public static function scan_menu_item( int $id ): void {
		$post = get_post( $id );
		if ( ! $post || 'nav_menu_item' !== $post->post_type || 'publish' !== $post->post_status || 'custom' !== get_post_meta( $id, '_menu_item_type', true ) ) {
			self::forget( 'menu', $id );
			return;
		}
		$url   = self::normalize( (string) get_post_meta( $id, '_menu_item_url', true ), home_url( '/' ) );
		$links = '' === $url ? array() : array(
			array(
				'url'  => $url,
				'kind' => 'link',
			),
		);
		self::store( 'menu', $id, $links );
	}

	/**
	 * Keeps the links of a post current when it is saved, unpublished or trashed.
	 *
	 * @param int      $id   Post ID.
	 * @param \WP_Post $post Post.
	 */
	public static function post_saved( int $id, $post ): void {
		if ( ! $post instanceof \WP_Post || 'nav_menu_item' === $post->post_type || wp_is_post_revision( $id ) || wp_is_post_autosave( $id ) ) {
			return;
		}
		// Only a site that was scanned keeps its list current; the first scan finds every post anyway.
		if ( 'idle' === self::state()['phase'] ) {
			return;
		}
		self::scan_post( $id );
	}

	/**
	 * Removes the links of a deleted post or menu item.
	 *
	 * @param int           $id   Post ID.
	 * @param \WP_Post|null $post Post.
	 */
	public static function post_deleted( int $id, $post = null ): void {
		self::forget( $post instanceof \WP_Post && 'nav_menu_item' === $post->post_type ? 'menu' : 'post', $id );
	}

	/**
	 * Keeps a custom menu link current when the menu is saved.
	 *
	 * @param int $menu_id Menu ID.
	 * @param int $item_id Menu item ID.
	 */
	public static function menu_item_saved( int $menu_id, int $item_id ): void {
		unset( $menu_id );
		if ( 'idle' !== self::state()['phase'] ) {
			self::scan_menu_item( $item_id );
		}
	}

	/**
	 * After a redirect changed, internal links that did not work are checked again by the next scan.
	 */
	public static function redirects_changed(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET checked = NULL WHERE internal = 1 AND status <> 200 AND checked IS NOT NULL', self::table() ) );
	}

	/**
	 * The links and images of HTML, as absolute URLs without fragment; each URL and kind once, with the text
	 * the visitor sees (#166): a link's text, or the `alt` of an image in it; an image's own `alt`.
	 *
	 * @param string $html HTML, such as post content.
	 * @param string $base URL that relative links are relative to.
	 * @return array<int,array{url: string, kind: string, text: string}>
	 */
	public static function extract( string $html, string $base ): array {
		$links = array();
		if ( ! str_contains( $html, '<' ) ) {
			return $links;
		}
		$tags = new \WP_HTML_Tag_Processor( $html );
		$open = null;
		$text = '';
		while ( $tags->next_token() ) {
			$name = $tags->get_token_name();
			if ( '#text' === $name ) {
				$text .= null !== $open ? $tags->get_modifiable_text() : '';
				continue;
			}
			if ( 'A' === $name && $tags->is_tag_closer() ) {
				// The first occurrence of a URL with text keeps it.
				if ( null !== $open && '' === $links[ $open ]['text'] ) {
					$links[ $open ]['text'] = self::text( $text );
				}
				$open = null;
				continue;
			}
			if ( 'A' === $name ) {
				$value = $tags->get_attribute( 'href' );
				$kind  = 'link';
				$open  = null;
				$text  = '';
			} elseif ( 'IMG' === $name ) {
				$value = $tags->get_attribute( 'src' );
				$kind  = 'image';
				$alt   = $tags->get_attribute( 'alt' );
				$alt   = is_string( $alt ) ? $alt : '';
				$text .= null !== $open ? ' ' . $alt : '';
			} else {
				// A line break or a block inside a link separates words ("Our<br>team", a linked card).
				if ( null !== $open && in_array( $name, self::TEXT_BREAKS, true ) ) {
					$text .= ' ';
				}
				continue;
			}
			$url = is_string( $value ) ? self::normalize( $value, $base ) : '';
			if ( '' === $url ) {
				continue;
			}
			$key             = $kind . ' ' . $url;
			$links[ $key ] ??= array(
				'url'  => $url,
				'kind' => $kind,
				'text' => 'image' === $kind ? self::text( $alt ) : '',
			);
			if ( 'link' === $kind ) {
				$open = $key;
			}
		}
		return array_values( $links );
	}

	/**
	 * Tags that separate words in the link text, as a browser shows them (line breaks and blocks).
	 */
	private const TEXT_BREAKS = array( 'BR', 'P', 'DIV', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'LI', 'UL', 'OL', 'DL', 'DT', 'DD', 'SECTION', 'ARTICLE', 'HEADER', 'FOOTER', 'FIGURE', 'FIGCAPTION', 'BLOCKQUOTE', 'TABLE', 'TR', 'TD', 'TH', 'HR' );

	/**
	 * Link text as the list shows it: whitespace collapsed, the first 100 characters.
	 *
	 * @param string $text Text.
	 */
	private static function text( string $text ): string {
		return mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', $text ) ), 0, 100 );
	}

	/**
	 * A link as the check reads it: absolute, without fragment; '' for what is not checked (mail, phone,
	 * anchors on the same page, scripts, data, placeholders, the admin and the login).
	 *
	 * @param string $url  Value of href or src.
	 * @param string $base URL that relative links are relative to.
	 */
	public static function normalize( string $url, string $base ): string {
		$url = trim( (string) preg_replace( '/#.*$/s', '', trim( $url ) ) );
		if ( '' === $url || strlen( $url ) > 2000 || preg_match( '/[\s<>"{}\[\]]/', $url ) ) {
			return '';
		}
		if ( str_starts_with( $url, '//' ) ) {
			$url = ( Path::is_local( 'https:' . $url ) ? (string) wp_parse_url( home_url(), PHP_URL_SCHEME ) : 'https' ) . ':' . $url;
		} elseif ( preg_match( '#^([a-z][a-z0-9+.-]*):#i', $url, $scheme ) ) {
			if ( ! in_array( strtolower( $scheme[1] ), array( 'http', 'https' ), true ) ) {
				return '';
			}
		} else {
			$url = \WP_Http::make_absolute_url( $url, $base );
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return '';
		}
		if ( Path::is_local( $url ) ) {
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			if ( str_contains( $path, '/wp-admin' ) || str_contains( $path, 'wp-login.php' ) ) {
				return '';
			}
		}
		return $url;
	}

	/**
	 * Stores the links of one post or menu item: new ones are added and take the answer another post's
	 * link to the same URL already has, gone ones are removed, the others keep their answer.
	 *
	 * @param string                                                                     $type  post or menu.
	 * @param int                                                                        $id    Post or menu item ID.
	 * @param array<int,array{url: string, kind: string, text?: string, place?: string}> $links Links; place is the ACF field or block.
	 */
	private static function store( string $type, int $id, array $links ): void {
		global $wpdb;
		$table = self::table();
		// Each URL and kind once; the content comes first, then the fields.
		$unique = array();
		foreach ( $links as $link ) {
			$unique[ $link['kind'] . ' ' . $link['url'] ] ??= $link;
		}
		$links = array_slice( array_values( $unique ), 0, self::MAX_LINKS );
		if ( ! $links ) {
			self::forget( $type, $id );
			return;
		}
		$hashes = array_values( array_unique( array_map( static fn( $link ) => md5( $link['url'] ), $links ) ) );
		$in     = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- own table; $in holds placeholders only.
		$known   = (array) $wpdb->get_results( $wpdb->prepare( "SELECT url_hash, status, location, checked, ignored, failures, failed FROM %i WHERE url_hash IN ($in) ORDER BY checked IS NULL, checked DESC", array_merge( array( $table ), $hashes ) ), ARRAY_A );
		$answers = array();
		foreach ( $known as $row ) {
			if ( ! isset( $answers[ $row['url_hash'] ] ) ) {
				$answers[ $row['url_hash'] ] = $row;
			}
			// One ignored link to a URL ignores the URL.
			$answers[ $row['url_hash'] ]['ignored'] = max( (int) $answers[ $row['url_hash'] ]['ignored'], (int) $row['ignored'] );
		}
		$now    = current_time( 'mysql', true );
		$values = array();
		$args   = array( $table );
		$keys   = array();
		foreach ( $links as $link ) {
			$hash     = md5( $link['url'] );
			$answer   = $answers[ $hash ] ?? null;
			$values[] = '(%s, %d, %s, %s, %d, %s, %s, %s, %d, %s, ' . ( $answer && null !== $answer['checked'] ? '%s' : 'NULL' ) . ', %s, %d, %d, ' . ( $answer && null !== $answer['failed'] ? '%s' : 'NULL' ) . ')';
			array_push( $args, $type, $id, $link['url'], $hash, Path::is_local( $link['url'] ) ? 1 : 0, $link['kind'], substr( (string) ( $link['place'] ?? '' ), 0, 255 ), (string) ( $link['text'] ?? '' ), $answer ? (int) $answer['status'] : 0, $answer ? (string) $answer['location'] : '' );
			if ( $answer && null !== $answer['checked'] ) {
				$args[] = $answer['checked'];
			}
			array_push( $args, $now, $answer ? (int) $answer['ignored'] : 0, $answer ? (int) $answer['failures'] : 0 );
			if ( $answer && null !== $answer['failed'] ) {
				$args[] = $answer['failed'];
			}
			$keys[] = $hash . $link['kind'];
		}
		$sql = 'INSERT INTO %i (object_type, object_id, url, url_hash, internal, kind, place, text, status, location, checked, seen, ignored, failures, failed) VALUES ' . implode( ', ', $values ) . ' ON DUPLICATE KEY UPDATE seen = VALUES(seen), place = VALUES(place), text = VALUES(text)';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table, one statement per post; $sql holds placeholders only.
		$wpdb->query( $wpdb->prepare( $sql, $args ) );
		$in = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- own table; $in holds placeholders only.
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE object_type = %s AND object_id = %d AND CONCAT(url_hash, kind) NOT IN ($in)", array_merge( array( $table, $type, $id ), $keys ) ) );
	}

	/**
	 * Removes the links of one post or menu item.
	 *
	 * @param string $type post or menu.
	 * @param int    $id   ID.
	 */
	private static function forget( string $type, int $id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		$wpdb->delete(
			self::table(),
			array(
				'object_type' => $type,
				'object_id'   => $id,
			),
			array( '%s', '%d' )
		);
	}

	/**
	 * Removes the links of posts and menu items the scan did not see.
	 *
	 * @param string $started Start of the scan, UTC.
	 */
	private static function prune( string $started ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE seen < %s', self::table(), $started ) );
	}

	/**
	 * Checks URLs not checked since a time, internal ones first, each URL once however many posts link it.
	 *
	 * @param string $since    UTC time; URLs checked before it, or never, are due.
	 * @param bool   $external Check external URLs too.
	 * @param float  $deadline microtime( true ) after which no new URL starts.
	 * @return array{checked: int, remaining: int, local: bool, waiting: bool} waiting: URLs of this batch were left for their host (HOST_GAP).
	 */
	public static function check( string $since, bool $external, float $deadline ): array {
		global $wpdb;
		$table = self::table();
		$lock  = wpfair_redirect_migration_lock( self::LOCK );
		if ( '' === $lock ) {
			// Another request checks right now; this step waits for the next one.
			return array(
				'checked'   => 0,
				'remaining' => self::due( $since, $external ),
				'local'     => self::state()['local'],
				'waiting'   => true,
			);
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, one batch.
		$rows    = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT url_hash, MAX(url) AS url, MAX(internal) AS internal FROM %i WHERE ignored = 0 AND (checked IS NULL OR checked < %s) AND (internal = 1 OR (%d = 1 AND (checked IS NULL OR checked < %s))) GROUP BY url_hash ORDER BY internal DESC LIMIT %d', $table, $since, $external ? 1 : 0, self::day_ago(), self::BATCH ), ARRAY_A );
		$checked = 0;
		$local   = self::state()['local'];
		while ( $rows ) {
			$row = self::next( $rows, $deadline, 0 === $checked );
			if ( ! $row ) {
				break;
			}
			if ( (int) $row['internal'] ) {
				$answer = self::internal( (string) $row['url'], $local );
				$local  = $local || $answer['local'];
				self::answer( (string) $row['url_hash'], (int) $answer['status'], (string) $answer['location'] );
			} else {
				self::external( (string) $row['url_hash'], (string) $row['url'] );
			}
			++$checked;
		}
		wpfair_redirect_migration_unlock( self::LOCK, $lock );
		return array(
			'checked'   => $checked,
			'remaining' => self::due( $since, $external ),
			'local'     => $local,
			'waiting'   => (bool) $rows,
		);
	}

	/**
	 * Checks the URLs of some links again right away, for "Check again" and after a redirect was created.
	 * After 15 seconds no new URL starts; the links not done come back, so the caller can continue.
	 *
	 * @param int[]      $ids      Link IDs.
	 * @param float|null $deadline microtime( true ) after which no new URL starts; default 15 seconds from now.
	 * @return array{checked: int, remaining: int[]} URLs checked, IDs of links still to check.
	 */
	public static function recheck( array $ids, ?float $deadline = null ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array(
				'checked'   => 0,
				'remaining' => array(),
			);
		}
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- own table; $in holds placeholders only.
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, url_hash, url, internal FROM %i WHERE id IN ($in) ORDER BY id", array_merge( array( self::table() ), $ids ) ), ARRAY_A );
		$by_url = array();
		foreach ( $rows as $row ) {
			$by_url[ $row['url_hash'] ]['url']      = (string) $row['url'];
			$by_url[ $row['url_hash'] ]['internal'] = (int) $row['internal'];
			$by_url[ $row['url_hash'] ]['ids'][]    = (int) $row['id'];
		}
		$deadline  = $deadline ?? microtime( true ) + 15;
		$checked   = 0;
		$remaining = array();
		$lock      = wpfair_redirect_migration_lock( self::LOCK );
		if ( '' === $lock ) {
			// Another request checks right now: every link comes back for the next call.
			return array(
				'checked'   => 0,
				'remaining' => $ids,
			);
		}
		$queue = array();
		foreach ( $by_url as $hash => $link ) {
			$queue[] = $link + array( 'url_hash' => (string) $hash );
		}
		while ( $queue ) {
			$link = self::next( $queue, $deadline, 0 === $checked );
			if ( ! $link ) {
				break;
			}
			if ( $link['internal'] ) {
				$answer = self::internal( $link['url'], self::state()['local'] );
				self::answer( $link['url_hash'], (int) $answer['status'], (string) $answer['location'] );
			} else {
				self::external( $link['url_hash'], $link['url'] );
			}
			++$checked;
		}
		wpfair_redirect_migration_unlock( self::LOCK, $lock );
		foreach ( $queue as $link ) {
			$remaining = array_merge( $remaining, $link['ids'] );
		}
		return array(
			'checked'   => $checked,
			'remaining' => $remaining,
		);
	}

	/**
	 * Number of URLs not checked since a time.
	 *
	 * @param string $since    UTC time.
	 * @param bool   $external Count external URLs too.
	 */
	public static function due( string $since, bool $external ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, a count.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT url_hash) FROM %i WHERE ignored = 0 AND (checked IS NULL OR checked < %s) AND (internal = 1 OR (%d = 1 AND (checked IS NULL OR checked < %s)))', self::table(), $since, $external ? 1 : 0, self::day_ago() ) );
	}

	/**
	 * A day ago, UTC: a scan asks an external URL at most once a day (#143), however often it runs.
	 */
	private static function day_ago(): string {
		return gmdate( 'Y-m-d H:i:s', time() - self::RETRY_GAP );
	}

	/**
	 * The next link to check from a queue, taken out of it: an internal one, or an external one whose host
	 * was not asked in the last HOST_GAP seconds. When every host left waits, it waits for the first that is
	 * free, as long as the deadline allows. Null when the deadline is reached; the queue keeps the rest.
	 *
	 * @param array<int,array<string,mixed>> $queue    Rows with url and internal.
	 * @param float                          $deadline microtime( true ) after which no new URL starts.
	 * @param bool                           $first    The first of this step: it starts even after the deadline.
	 * @return array<string,mixed>|null
	 */
	private static function next( array &$queue, float $deadline, bool $first ): ?array {
		if ( ! $first && microtime( true ) >= $deadline ) {
			return null;
		}
		while ( true ) {
			$hosts = self::hosts();
			$wait  = null;
			foreach ( $queue as $key => $row ) {
				$host = (int) $row['internal'] ? '' : strtolower( (string) wp_parse_url( (string) $row['url'], PHP_URL_HOST ) );
				$left = '' === $host ? 0.0 : ( $hosts[ $host ] ?? 0 ) + self::HOST_GAP - microtime( true );
				if ( $left <= 0 ) {
					unset( $queue[ $key ] );
					return $row;
				}
				$wait = null === $wait ? $left : min( $wait, $left );
			}
			if ( null === $wait || microtime( true ) + $wait >= $deadline ) {
				return null;
			}
			usleep( (int) ceil( $wait * 1000000 ) );
		}
	}

	/**
	 * Time of the last request per external host, for HOST_GAP.
	 *
	 * @return array<string,float>
	 */
	private static function hosts(): array {
		// Read again from the database: without an object cache WordPress keeps the value of this request,
		// and another request may have asked a host since (it held LOCK then, this one holds it now).
		if ( ! wp_using_ext_object_cache() ) {
			wp_cache_delete( '_transient_' . self::HOSTS, 'options' );
			wp_cache_delete( '_transient_timeout_' . self::HOSTS, 'options' );
		}
		$hosts = get_transient( self::HOSTS );
		return is_array( $hosts ) ? $hosts : array();
	}

	/**
	 * Asks an external URL and stores what counts (#143). A working answer clears the failed checks. A failed
	 * one counts when it comes at least RETRY_GAP after the last one that counted; the link is listed with
	 * that answer only from the RETRIES-th (RETRIES_GONE-th for 404, 410, 451). Until then it keeps its last
	 * answer and only counts as checked.
	 *
	 * @param string $hash URL hash.
	 * @param string $url  Absolute URL.
	 */
	private static function external( string $hash, string $url ): void {
		global $wpdb;
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		// The host is taken before the request goes out (the check holds LOCK, so no other request reads it
		// meanwhile). Only hosts still within their gap stay; the rest would only grow the transient.
		$hosts          = self::hosts();
		$hosts[ $host ] = microtime( true );
		$hosts          = array_filter( $hosts, static fn( $time ) => $time > microtime( true ) - self::HOST_GAP );
		set_transient( self::HOSTS, $hosts, MINUTE_IN_SECONDS );
		// One GET with a small body limit, not HEAD and then GET: one request per check (#143).
		$status = Target_Check::status( $url, true );
		$now    = current_time( 'mysql', true );
		if ( ! self::failing( $status ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = %d, location = '', checked = %s, failures = 0, failed = NULL WHERE url_hash = %s", self::table(), $status, $now, $hash ) );
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		$last     = (array) $wpdb->get_row( $wpdb->prepare( 'SELECT MAX(failures) AS failures, MAX(failed) AS failed FROM %i WHERE url_hash = %s', self::table(), $hash ), ARRAY_A );
		$failures = (int) ( $last['failures'] ?? 0 );
		$failed   = (string) ( $last['failed'] ?? '' );
		if ( '' === $failed || strtotime( $failed . ' UTC' ) <= time() - self::RETRY_GAP ) {
			$failures = min( 255, $failures + 1 );
			$failed   = $now;
		}
		$needed = in_array( $status, array( 404, 410, 451 ), true ) ? self::RETRIES_GONE : self::RETRIES;
		if ( $failures >= $needed ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = %d, location = '', checked = %s, failures = %d, failed = %s WHERE url_hash = %s", self::table(), $status, $now, $failures, $failed, $hash ) );
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET checked = %s, failures = %d, failed = %s WHERE url_hash = %s', self::table(), $now, $failures, $failed, $hash ) );
	}

	/**
	 * Whether an external answer is a failed check (#143): no answer, not found, gone, unavailable for legal
	 * reasons, too many requests, or a server error. 401 and 403 are not: shops answer bots that way (#60).
	 *
	 * @param int $status Answer.
	 */
	private static function failing( int $status ): bool {
		return Target_Check::NO_ANSWER === $status || in_array( $status, array( 404, 410, 429, 451 ), true ) || $status >= 500;
	}

	/**
	 * Stores the answer for every link to a URL.
	 *
	 * @param string $hash     URL hash.
	 * @param int    $status   HTTP status, Target_Check::NO_ANSWER or Target_Check::SKIPPED.
	 * @param string $location Where a redirect leads.
	 */
	private static function answer( string $hash, int $status, string $location ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		$wpdb->update(
			self::table(),
			array(
				'status'   => $status,
				'location' => substr( $location, 0, 2000 ),
				'checked'  => current_time( 'mysql', true ),
			),
			array( 'url_hash' => $hash ),
			array( '%d', '%s', '%s' ),
			array( '%s' )
		);
	}

	/**
	 * Where an internal URL leads. What the site answers for sure is decided on the site: a redirect of
	 * wpfair Redirect, a file, a post or term at its own permalink. Everything else (another plugin's
	 * redirect, WordPress's canonical redirects, archives) is asked from the site itself, like Site Health
	 * does. When the site cannot reach itself, the local answer stands and the result says so.
	 *
	 * @param string $url       Absolute URL of this site.
	 * @param bool   $no_remote Skip the request to the site itself: it failed before in this scan.
	 * @return array{status: int, location: string, local: bool}
	 */
	public static function internal( string $url, bool $no_remote = false ): array {
		// Another port of the same host, or a URL with a user, is a different service: never asked.
		$port = wp_parse_url( $url, PHP_URL_PORT );
		if ( ( null !== $port && self::port( home_url() ) !== (int) $port ) || wp_parse_url( $url, PHP_URL_USER ) ) {
			return array(
				'status'   => Target_Check::SKIPPED,
				'location' => '',
				'local'    => false,
			);
		}
		$trace = Health::trace( $url );
		if ( $trace['steps'] ) {
			$first = $trace['steps'][0];
			return array(
				'status'   => (int) $first['code'],
				'location' => 'gone' === $trace['result'] ? '' : $trace['final'],
				'local'    => false,
			);
		}
		$file = self::file( $url );
		if ( null !== $file ) {
			return array(
				'status'   => $file ? 200 : 404,
				'location' => '',
				'local'    => false,
			);
		}
		if ( self::resolves( $url ) ) {
			return array(
				'status'   => 200,
				'location' => '',
				'local'    => false,
			);
		}
		$path   = Path::split( $url )['path'];
		$remote = $no_remote ? null : self::ask( $url );
		if ( null !== $remote ) {
			return $remote + array( 'local' => false );
		}
		return array(
			'status'   => Health::exists( $path ) ? 200 : 404,
			'location' => '',
			'local'    => true,
		);
	}

	/**
	 * Whether a URL of this site lies in the WordPress or content folder: true when the file exists,
	 * false when it does not, null when the URL is not a file there. Only names with an extension count;
	 * a missing file in the content folder is a 404 for sure, elsewhere WordPress may still answer.
	 *
	 * @param string $url URL of this site.
	 */
	private static function file( string $url ): ?bool {
		$path = rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		if ( ! preg_match( '/\.[a-z0-9]{1,5}$/i', $path ) || str_contains( $path, '..' ) || str_ends_with( $path, '.php' ) ) {
			return null;
		}
		$origin = self::origin( $url );
		foreach ( self::folders() as list( $base, $dir, $sure, $same_host ) ) {
			$base_path = trailingslashit( (string) wp_parse_url( $base, PHP_URL_PATH ) );
			if ( str_starts_with( $path, $base_path ) && ( ! $same_host || self::origin( $base ) === $origin ) ) {
				$file = trailingslashit( $dir ) . substr( $path, strlen( $base_path ) );
				if ( is_file( $file ) ) {
					return true;
				}
				if ( $sure ) {
					return false;
				}
			}
		}
		return null;
	}

	/**
	 * The folders a URL of this site can be a file in, most specific first: uploads, plugins, must-use
	 * plugins and themes where the site configured them (they may lie outside the content folder, #236),
	 * then the content folder, then the WordPress folder. Each entry: base URL, folder, whether a missing
	 * file there is a 404 for sure, and whether the URL must be on the base URL's host and port: those
	 * folders can have their own domain (a media domain with the path "/" would match every URL); the
	 * content and WordPress folders are compared by path, as before.
	 *
	 * @return array<int,array{0:string,1:string,2:bool,3:bool}>
	 */
	private static function folders(): array {
		// Without creating the uploads folder: this only reads. WordPress caches it per site.
		$uploads = wp_upload_dir( null, false );
		return array_values(
			array_filter(
				array(
					empty( $uploads['error'] ) ? array( (string) $uploads['baseurl'], (string) $uploads['basedir'], true, true ) : null,
					array( plugins_url( '/' ), WP_PLUGIN_DIR, true, true ),
					array( WPMU_PLUGIN_URL, WPMU_PLUGIN_DIR, true, true ),
					array( get_theme_root_uri(), get_theme_root(), true, true ),
					array( content_url( '/' ), WP_CONTENT_DIR, true, false ),
					array( site_url( '/' ), ABSPATH, false, false ),
				)
			)
		);
	}

	/**
	 * Host and port of a URL, lower case, for comparing two URLs of possibly different domains.
	 *
	 * @param string $url URL.
	 */
	private static function origin( string $url ): string {
		$parts = wp_parse_url( $url );
		return strtolower( (string) ( $parts['host'] ?? '' ) ) . ':' . (string) ( $parts['port'] ?? '' );
	}

	/**
	 * Whether a URL is for sure a page visitors see: the front page, or a published, public post or a term
	 * archive at exactly its permalink (scheme, host, trailing slash, no query). Anything else, such as a
	 * page number the post does not have, a private post or another spelling, is asked from the site.
	 *
	 * @param string $url URL of this site.
	 */
	private static function resolves( string $url ): bool {
		if ( untrailingslashit( $url ) === untrailingslashit( home_url() ) ) {
			return true;
		}
		if ( str_contains( $url, '?' ) || ! str_starts_with( $url, home_url( '/' ) ) ) {
			return false;
		}
		$post = get_post( url_to_postid( $url ) );
		if ( $post ) {
			return 'publish' === $post->post_status && is_post_type_viewable( $post->post_type ) && get_permalink( $post ) === $url;
		}
		$slug = basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		foreach ( get_taxonomies( array( 'public' => true ) ) as $taxonomy ) {
			$term = get_term_by( 'slug', $slug, $taxonomy );
			if ( $term && get_term_link( $term ) === $url ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Port of a URL, the default of its scheme when none is given.
	 *
	 * @param string $url URL.
	 */
	private static function port( string $url ): int {
		$port = wp_parse_url( $url, PHP_URL_PORT );
		return null !== $port ? (int) $port : ( 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) ? 443 : 80 );
	}

	/**
	 * Asks the site for a URL of its own: HEAD without following redirects, marked so it counts no hit and
	 * logs no 404. Null when the site does not answer itself (no loopback, password protection).
	 *
	 * @param string $url URL of this site.
	 * @return array{status: int, location: string}|null
	 */
	private static function ask( string $url ): ?array {
		$home = home_url();
		if ( strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) !== strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) ) ) {
			return null;
		}
		// Only the site's own origin gets the secret. An http link on an https site (or the other way round)
		// is asked as it is, without it: the answer may then count as a visit, but it is the true one.
		$own  = wp_parse_url( $url, PHP_URL_SCHEME ) === wp_parse_url( $home, PHP_URL_SCHEME ) && self::port( $url ) === self::port( $home );
		$args = array(
			'timeout'             => 10,
			'redirection'         => 0,
			'limit_response_size' => 1024,
			/** This filter is documented in wp-includes/class-wp-http-streams.php */
			'sslverify'           => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter for requests to the site itself.
			'headers'             => $own ? array( self::HEADER => self::token() ) : array(),
			'user-agent'          => 'Mozilla/5.0 (compatible; wpfair Redirect link check; +' . home_url( '/' ) . ')',
		);
		// The safe API allows the site's own host, also on a private address, and refuses other ports.
		$response = wp_safe_remote_head( $url, $args );
		$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( in_array( $code, array( 405, 501 ), true ) ) {
			$response = wp_safe_remote_get( $url, $args );
			$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		}
		if ( ! $code || 401 === $code ) {
			return null;
		}
		$location = '';
		if ( $code >= 300 && $code < 400 ) {
			$location = (string) wp_remote_retrieve_header( $response, 'location' );
			$location = '' !== $location ? \WP_Http::make_absolute_url( $location, $url ) : '';
		}
		return array(
			'status'   => $code,
			'location' => $location,
		);
	}

	/**
	 * Secret of the check request: random, and valid for 10 minutes after its last use, so a value seen in a
	 * log stops working soon after the check.
	 */
	private static function token(): string {
		$stored = get_option( self::TOKEN );
		$token  = is_array( $stored ) && ( $stored['until'] ?? 0 ) > time() ? (string) $stored['token'] : wp_generate_password( 32, false );
		update_option(
			self::TOKEN,
			array(
				'token' => $token,
				'until' => time() + 10 * MINUTE_IN_SECONDS,
			),
			false
		);
		return $token;
	}

	/**
	 * Whether the current request is the site's own link check. The option is read only when the header is
	 * there, so a page view costs no query.
	 */
	public static function is_check(): bool {
		$key   = 'HTTP_' . strtoupper( str_replace( '-', '_', self::HEADER ) );
		$value = isset( $_SERVER[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER[ $key ] ) ) : '';
		if ( '' === $value ) {
			return false;
		}
		$stored = get_option( self::TOKEN );
		return is_array( $stored ) && ( $stored['until'] ?? 0 ) > time() && hash_equals( (string) $stored['token'], $value );
	}

	/**
	 * What a link's answer means: broken (no answer, not found, gone, unavailable, server error), redirect
	 * (an internal link that redirects), or '' when it works or was not checked. External redirects work,
	 * and so do the site's own short links: they redirect by design, to count clicks (#110).
	 *
	 * @param int    $status   Stored answer.
	 * @param bool   $internal Internal link.
	 * @param string $url      The link's URL; without it a short link counts as a redirect.
	 */
	public static function problem( int $status, bool $internal, string $url = '' ): string {
		// An external 429 is stored only after its failed checks (#143), so it is broken by then.
		if ( Target_Check::broken( $status ) || 451 === $status || ( 429 === $status && ! $internal ) ) {
			return 'broken';
		}
		if ( ! $internal || $status < 300 || $status >= 400 ) {
			return '';
		}
		$prefix = '/' . wpfair_redirect_get_settings()['short_prefix'] . '/';
		return '' !== $url && str_starts_with( strtolower( Path::split( $url )['path'] ), $prefix ) ? '' : 'redirect';
	}

	/**
	 * Links with a problem, ignored ones included, newest check first. A link that waits for its next check
	 * (after a redirect changed) keeps its last answer here.
	 *
	 * @param int $limit Rows at most.
	 * @return array<int,array<string,mixed>>
	 */
	public static function problems( int $limit = 5000 ): array {
		global $wpdb;
		// The same rule as problem(), in SQL; the REST list then drops the plugin's own short links.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE (status = %d OR status IN (404, 410, 451) OR status >= 500 OR (internal = 0 AND status = 429) OR (internal = 1 AND status BETWEEN 300 AND 399)) ORDER BY checked IS NULL, checked DESC, id LIMIT %d', self::table(), Target_Check::NO_ANSWER, $limit ), ARRAY_A );
	}

	/**
	 * Broken links that are not ignored: the number on the Overview, the same links the Broken links tab
	 * opens on. Internal links that pass a redirect sit under their own filter there and are not counted (#110).
	 */
	public static function open_count(): int {
		global $wpdb;
		// The broken half of the rule of problems(), without the ignored links.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, count.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ignored = 0 AND (status = %d OR status IN (404, 410, 451) OR status >= 500 OR (internal = 0 AND status = 429))', self::table(), Target_Check::NO_ANSWER ) );
	}

	/**
	 * Numbers for the list: links found, distinct URLs, URLs not checked yet, and external URLs that failed
	 * a check but are not listed yet (#143).
	 *
	 * @return array{links: int, urls: int, unchecked: int, external_unchecked: int, external_pending: int}
	 */
	public static function summary(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, counts.
		$row = (array) $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS links, COUNT(DISTINCT url_hash) AS urls, COUNT(DISTINCT CASE WHEN checked IS NULL AND ignored = 0 THEN url_hash END) AS unchecked, COUNT(DISTINCT CASE WHEN checked IS NULL AND ignored = 0 AND internal = 0 THEN url_hash END) AS external_unchecked, COUNT(DISTINCT CASE WHEN failures > 0 AND ignored = 0 AND internal = 0 AND NOT (status = %d OR status IN (404, 410, 429, 451) OR status >= 500) THEN url_hash END) AS external_pending FROM %i', Target_Check::NO_ANSWER, self::table() ), ARRAY_A );
		return array(
			'links'              => (int) ( $row['links'] ?? 0 ),
			'urls'               => (int) ( $row['urls'] ?? 0 ),
			'unchecked'          => (int) ( $row['unchecked'] ?? 0 ),
			'external_unchecked' => (int) ( $row['external_unchecked'] ?? 0 ),
			'external_pending'   => (int) ( $row['external_pending'] ?? 0 ),
		);
	}

	/**
	 * Links by ID.
	 *
	 * @param int[] $ids IDs.
	 * @return array<int,array<string,mixed>>
	 */
	public static function get_many( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- own table; $in holds placeholders only.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE id IN ($in)", array_merge( array( self::table() ), $ids ) ), ARRAY_A );
	}

	/**
	 * Ignores the URLs of some links, or opens them again; every link to the same URL follows.
	 *
	 * @param int[] $ids     Link IDs.
	 * @param bool  $ignored Ignore.
	 * @return int Links changed.
	 */
	public static function set_ignored( array $ids, bool $ignored ): int {
		global $wpdb;
		$hashes = array_values( array_unique( array_column( self::get_many( $ids ), 'url_hash' ) ) );
		if ( ! $hashes ) {
			return 0;
		}
		$in = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- own table; $in holds placeholders only.
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET ignored = %d WHERE url_hash IN ($in)", array_merge( array( self::table(), $ignored ? 1 : 0 ), $hashes ) ) );
	}

	/**
	 * Where a link was found: title and the screens to edit and view it.
	 *
	 * @param string $type post, menu or option.
	 * @param int    $id   Post or menu item ID; 0 for the options pages.
	 * @return array{type: string, id: int, title: string, edit_url: string, view_url: string}
	 */
	public static function found_in( string $type, int $id ): array {
		if ( 'option' === $type ) {
			// ACF options pages have their own slugs; the field name below says which value it is.
			return array(
				'type'     => 'option',
				'id'       => 0,
				'title'    => __( 'ACF options', 'wpfair-redirect' ),
				'edit_url' => '',
				'view_url' => '',
			);
		}
		if ( 'menu' === $type ) {
			$menus = wp_get_object_terms( $id, 'nav_menu', array( 'fields' => 'all' ) );
			$menu  = is_array( $menus ) && $menus ? $menus[0] : null;
			$item  = get_post( $id );
			return array(
				'type'     => 'menu',
				'id'       => $id,
				/* translators: 1: menu item label, 2: menu name */
				'title'    => sprintf( __( '%1$s (menu %2$s)', 'wpfair-redirect' ), $item ? $item->post_title : '', $menu ? $menu->name : '' ),
				'edit_url' => $menu ? admin_url( 'nav-menus.php?action=edit&menu=' . (int) $menu->term_id ) : admin_url( 'nav-menus.php' ),
				'view_url' => '',
			);
		}
		return array(
			'type'     => 'post',
			'id'       => $id,
			'title'    => get_the_title( $id ),
			'edit_url' => (string) get_edit_post_link( $id, 'raw' ),
			'view_url' => (string) get_permalink( $id ),
		);
	}

	/**
	 * The ACF field or block a link sits in, as the list shows it: the field's label when ACF is active,
	 * with its stored name (which holds the row numbers of Flexible Content and Repeater); '' for content.
	 *
	 * @param string $type  post or option.
	 * @param int    $id    Post ID.
	 * @param string $place Stored place: meta key, or block name and field.
	 */
	public static function place_label( string $type, int $id, string $place ): string {
		if ( '' === $place ) {
			return '';
		}
		if ( str_starts_with( $place, 'acf/' ) ) {
			list( $block, $field, $key ) = array_pad( explode( ' ', $place, 3 ), 3, '' );
			$acf                         = function_exists( 'acf_get_field' ) && str_starts_with( $key, 'field_' ) ? acf_get_field( $key ) : null;
			$field                       = is_array( $acf ) && ! empty( $acf['label'] ) ? $acf['label'] : $field;
			/* translators: 1: block name, such as acf/hero, 2: field name */
			return sprintf( __( 'Block %1$s, field %2$s', 'wpfair-redirect' ), $block, $field );
		}
		$key   = 'option' === $type ? (string) get_option( '_' . $place ) : (string) get_post_meta( $id, '_' . $place, true );
		$field = function_exists( 'acf_get_field' ) && '' !== $key ? acf_get_field( $key ) : null;
		// "Field" and the name in quotes: "Custom field cta" read like one technical term (#224).
		if ( is_array( $field ) && ! empty( $field['label'] ) && $field['label'] !== $place ) {
			/* translators: 1: label of an ACF field, such as Body text, 2: its stored name, such as sections_0_body */
			return sprintf( __( 'Field "%1$s" (%2$s)', 'wpfair-redirect' ), $field['label'], $place );
		}
		/* translators: %s: name of an ACF field, such as cta */
		return sprintf( __( 'Field "%s"', 'wpfair-redirect' ), $place );
	}
}
