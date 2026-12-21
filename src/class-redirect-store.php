<?php
/**
 * All SQL of the redirects table. REST, WP-CLI, the importers and the front end go through this class,
 * so validation and the pattern cache are the same everywhere.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Redirects and short links.
 */
class Redirect_Store {

	/** Highest hit limit, so the column cannot overflow. */
	const MAX_HITS = 1000000000;

	const MATCH_TYPES = array( 'exact', 'wildcard', 'regex' );
	const QUERY_MODES = array( 'pass', 'ignore', 'exact' );
	const TARGETS     = array( 'url', 'post', 'term', 'none' );
	const CODES       = array( 301, 302, 303, 307, 308, 410, 451 );
	const NO_TARGET   = array( 410, 451 );
	const KINDS       = array( 'redirect', 'short' );

	/** Option with the compiled pattern redirects and the number of exact ones; autoloaded. */
	const CACHE = 'wpfair_redirect_patterns';

	/** Shape of the cache; a cache of another version is rebuilt. */
	const CACHE_VERSION = 3;

	/**
	 * Exact redirects up to which the cache holds the start of their hashes (8 characters each, at most
	 * 80 KB), so a page view without a redirect costs no query. Above it, every page view asks the table.
	 */
	const FILTER_MAX = 10000;

	/**
	 * Option with the time of the last deferred write activity (#220); autoloaded, always there (migration 13).
	 */
	const STALE = 'wpfair_redirect_stale';

	/**
	 * Seconds a deferred run's mark stays active (#220). A run that still writes renews it every half of
	 * this; a mark older than this was left by a run that ended, and the next read rebuilds the cache once.
	 */
	const STALE_AFTER = 60;

	/** Cache size up to which it is autoloaded; a larger cache is read only where the matcher runs. */
	const AUTOLOAD_MAX = 102400;

	/**
	 * While true, writes do not rebuild the pattern cache (imports call rebuild() once at the end).
	 *
	 * @var bool
	 */
	private static bool $deferred = false;

	/**
	 * Whether a write happened while deferred, so resume() has something to rebuild.
	 *
	 * @var bool
	 */
	private static bool $dirty = false;

	/**
	 * When this request last wrote the stale mark (#220); 0 before its first deferred write.
	 *
	 * @var int
	 */
	private static int $marked = 0;

	/**
	 * Whether the shutdown handler that finishes a deferred run is registered.
	 *
	 * @var bool
	 */
	private static bool $shutdown = false;

	/**
	 * Name of the table.
	 */
	public static function table(): string {
		return wpfair_redirect_tables()['redirects'];
	}

	/**
	 * A new redirect with the defaults from the settings.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		$settings = wpfair_redirect_get_settings();
		return array(
			'source'       => '',
			'match_type'   => 'exact',
			'ignore_case'  => $settings['ignore_case'],
			'ignore_slash' => $settings['ignore_slash'],
			'query_mode'   => $settings['query_mode'],
			'target_type'  => 'url',
			'target'       => '',
			'target_id'    => 0,
			'status_code'  => $settings['status_code'],
			'conditions'   => array(),
			'group_name'   => '',
			'note'         => '',
			'enabled'      => true,
			'position'     => 0,
			'starts_at'    => null,
			'ends_at'      => null,
			'max_hits'     => 0,
			'fallback'     => '',
			'rotation'     => null,
			'origin'       => 'manual',
			'kind'         => 'redirect',
			'nofollow'     => false,
		);
	}

	/**
	 * Brings input into the stored form: known keys, cast values, clean source.
	 *
	 * @param array<string,mixed> $data Input; missing keys come from $base.
	 * @param array<string,mixed> $base Current row or the defaults.
	 * @return array<string,mixed>
	 */
	public static function prepare( array $data, array $base ): array {
		$row = array_merge( $base, array_intersect_key( $data, $base ) );

		$row['match_type']   = in_array( $row['match_type'], self::MATCH_TYPES, true ) ? $row['match_type'] : 'exact';
		$row['query_mode']   = in_array( $row['query_mode'], self::QUERY_MODES, true ) ? $row['query_mode'] : 'pass';
		$row['target_type']  = in_array( $row['target_type'], self::TARGETS, true ) ? $row['target_type'] : 'url';
		$row['kind']         = in_array( $row['kind'], self::KINDS, true ) ? $row['kind'] : 'redirect';
		$row['status_code']  = (int) $row['status_code'];
		$row['target_id']    = absint( $row['target_id'] );
		$row['position']     = (int) $row['position'];
		$row['max_hits']     = min( self::MAX_HITS, absint( $row['max_hits'] ) );
		$row['fallback']     = self::clean_target( (string) $row['fallback'] );
		$row['unreadable']   = is_string( $row['rotation'] ) && '' !== $row['rotation'];
		$row['rotation']     = Rotation::sanitize( $row['rotation'] );
		$row['ignore_case']  = (bool) $row['ignore_case'];
		$row['ignore_slash'] = (bool) $row['ignore_slash'];
		$row['enabled']      = (bool) $row['enabled'];
		$row['nofollow']     = (bool) $row['nofollow'];
		$row['group_name']   = sanitize_text_field( (string) $row['group_name'] );
		$row['note']         = sanitize_textarea_field( (string) $row['note'] );
		$row['origin']       = sanitize_text_field( (string) $row['origin'] );
		// Anything that is not a list of conditions counts as one condition that cannot be read, so the
		// redirect is refused instead of applying without conditions.
		$given             = is_array( $row['conditions'] ) ? $row['conditions'] : ( in_array( $row['conditions'], array( null, '' ), true ) ? array() : array( $row['conditions'] ) );
		$row['conditions'] = Conditions::sanitize( $given );
		$row['dropped']    = count( $given ) - count( $row['conditions'] );
		$row['starts_at']  = self::date( $row['starts_at'] );
		$row['ends_at']    = self::date( $row['ends_at'] );

		// A stored source is already clean; cleaning it again on every save would decode it again. A new match
		// type or kind needs the cleaning: a regex "old" that becomes exact is the path /old.
		$unchanged = '' !== (string) $row['source'] && (string) ( $base['source'] ?? '' ) === (string) $row['source']
			&& ( $base['match_type'] ?? '' ) === $row['match_type'] && ( $base['kind'] ?? '' ) === $row['kind'];
		// A stored pattern is not probed again (#195), so editing an old row never fails on a source nobody touched.
		$row['probe'] = ! $unchanged || (bool) $base['ignore_case'] !== $row['ignore_case'] || (bool) $base['ignore_slash'] !== $row['ignore_slash'];
		// Exact and wildcard sources are paths; a regular expression is kept as written.
		$source = trim( (string) $row['source'] );
		if ( 'short' === $row['kind'] && ! $unchanged ) {
			// A short link is always exact. A name lives below the prefix ("partner" becomes /go/partner); a
			// path stays where it is, so imported short links keep their URLs.
			if ( '' !== $source && ! str_starts_with( $source, '/' ) && ! preg_match( '#^https?://#i', $source ) ) {
				$source = '/' . wpfair_redirect_get_settings()['short_prefix'] . '/' . trim( (string) preg_replace( '/\s+/', '-', $source ), '/' );
			}
			$row['match_type'] = 'exact';
		}
		if ( ! $unchanged ) {
			$row['source'] = 'regex' === $row['match_type'] ? $source : self::clean_source( $source );
		}

		if ( in_array( $row['status_code'], self::NO_TARGET, true ) ) {
			$row['target_type'] = 'none';
		} elseif ( 'none' === $row['target_type'] ) {
			// A 410 that becomes a redirect needs a target again; validate() asks for it.
			$row['target_type'] = 'url';
		}
		// A target as entered is checked before cleaning turns it into a path (#104); a stored one stays as it
		// is, so editing an old row never fails on a target nobody touched.
		$row['bad_target'] = null;
		$entered           = array(
			'target'   => 'url' === $row['target_type'] ? ( $data['target'] ?? null ) : null,
			'fallback' => $data['fallback'] ?? null,
		);
		$stored            = array_column( (array) ( $base['rotation']['targets'] ?? array() ), 'url' );
		foreach ( ( is_array( $data['rotation'] ?? null ) ? array_values( (array) ( $data['rotation']['targets'] ?? array() ) ) : array() ) as $index => $target ) {
			$url = is_array( $target ) ? ( $target['url'] ?? null ) : null;
			// A further target sent back as it is stored was not entered now.
			$entered[ 'rotation.' . $index ] = is_string( $url ) && in_array( $url, $stored, true ) ? null : $url;
		}
		foreach ( $entered as $field => $value ) {
			if ( ! is_string( $value ) || ( isset( $base[ $field ] ) && (string) $base[ $field ] === $value ) ) {
				continue;
			}
			$problem = self::target_problem( $value );
			if ( $problem ) {
				$where             = explode( '.', $field );
				$row['bad_target'] = $problem + array(
					'field' => $where[0],
					'index' => (int) ( $where[1] ?? 0 ),
				);
				break;
			}
		}
		if ( 'none' === $row['target_type'] ) {
			$row['target']    = '';
			$row['target_id'] = 0;
		} elseif ( 'url' === $row['target_type'] ) {
			$row['target']    = self::clean_target( (string) $row['target'] );
			$row['target_id'] = 0;
		} else {
			$row['target'] = '';
		}
		return $row;
	}

	/**
	 * Source path with the query kept as typed.
	 *
	 * @param string $source Source as entered.
	 */
	public static function clean_source( string $source ): string {
		if ( '' === $source ) {
			return '';
		}
		$parts = Path::split( $source );
		return $parts['path'] . ( '' !== $parts['query'] ? '?' . $parts['query'] : '' );
	}

	/**
	 * Target URL: a URL of this site becomes a path, so the redirect survives a domain move.
	 *
	 * @param string $target Target as entered.
	 */
	public static function clean_target( string $target ): string {
		$target = trim( $target );
		if ( '' === $target ) {
			return '';
		}
		if ( self::own_host( $target ) ) {
			$target = wp_parse_url( home_url(), PHP_URL_SCHEME ) . '://' . $target;
		}
		if ( Path::is_local( $target ) && ! str_starts_with( $target, '//' ) ) {
			$parts = wp_parse_url( $target );
			$path  = (string) ( $parts['path'] ?? '/' );
			$home  = Path::home_path();
			if ( isset( $parts['host'] ) && '' !== $home && str_starts_with( $path, $home ) ) {
				$path = substr( $path, strlen( $home ) );
			}
			$path = '/' . ltrim( $path, '/' );
			return $path . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' ) . ( isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '' );
		}
		return esc_url_raw( $target );
	}

	/**
	 * What is wrong with a target as entered, before clean_target() turns anything without a host into a
	 * path of this site (#104): another scheme than http and https (`javascript:`, `data:`, `mailto:`), an
	 * address of another site without `https://` (`example.com/x`), or a space. Null when it is fine; a
	 * path that leads nowhere is not wrong here, the REST answer warns about it (target_warning()).
	 *
	 * @param string $target Target as entered.
	 * @return array{message: string, suggestion: string}|null
	 */
	public static function target_problem( string $target ): ?array {
		$target = trim( $target );
		if ( '' === $target ) {
			return null;
		}
		// Anywhere, also in the query or fragment: esc_url_raw() would hide it by encoding it.
		if ( preg_match( '/\s/u', $target ) ) {
			return array(
				'message'    => __( 'The target contains a space, which a URL never has. Use a hyphen, or %20 where the address really has a space.', 'wpfair-redirect' ),
				'suggestion' => '',
			);
		}
		if ( str_starts_with( $target, '//' ) || self::own_host( $target ) ) {
			return null;
		}
		if ( preg_match( '#^([a-z][a-z0-9+.-]*):(.*)$#is', $target, $parts ) ) {
			if ( in_array( strtolower( $parts[1] ), array( 'http', 'https' ), true ) ) {
				return null;
			}
			// A host with a port (example.com:8080/x) is an address without https://, not a scheme;
			// javascript:1+alert(1) is a scheme.
			if ( ! preg_match( '#^\d+(?:[/?\#]|$)#', $parts[2] ) || ! self::looks_like_host( $parts[1] ) ) {
				return array(
					'message'    => __( 'wpfair Redirect can only send visitors to web addresses. Enter a URL that starts with https://, or a path like /new-page.', 'wpfair-redirect' ),
					'suggestion' => '',
				);
			}
		}
		if ( ! str_starts_with( $target, '/' ) && self::looks_like_host( (string) preg_split( '#[/?\#]#', $target, 2 )[0] ) ) {
			$suggestion = 'https://' . $target;
			return array(
				'message'    => sprintf(
					/* translators: %s: the target with https:// in front, such as https://example.com/page */
					__( 'This looks like the address of a site. Did you mean %s? Enter it with https:// in front, or a path of this site that starts with /.', 'wpfair-redirect' ),
					$suggestion
				),
				'suggestion' => $suggestion,
			);
		}
		return null;
	}

	/**
	 * Whether a target without scheme starts with the host of this site, port included (`example.com/shop/`
	 * on example.com): clean_target() keeps only its path, so it is no address of another site (#224).
	 *
	 * @param string $target Target as entered.
	 */
	private static function own_host( string $target ): bool {
		if ( preg_match( '#^[a-z][a-z0-9+.-]*://#i', $target ) || str_starts_with( $target, '/' ) ) {
			return false;
		}
		$home  = wp_parse_url( home_url() );
		$host  = strtolower( (string) ( $home['host'] ?? '' ) ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
		$first = strtolower( (string) preg_split( '#[/?\#]#', $target, 2 )[0] );
		return '' !== $host && $first === $host;
	}

	/**
	 * Whether the start of a target without scheme names a host: `www.` in front, or a dotted name that
	 * ends in letters and is not a file name (`price-list.pdf`, `index.php` are paths of this site).
	 *
	 * @param string $first Text up to the first slash, question mark or hash.
	 */
	private static function looks_like_host( string $first ): bool {
		$first = strtolower( (string) preg_replace( '/:\d+$/', '', $first ) );
		if ( 'localhost' === $first ) {
			return true;
		}
		if ( ! preg_match( '/^(?:[a-z0-9-]+\.)+([a-z]{2,24})$/', $first, $match ) ) {
			return false;
		}
		$files = array( 'html', 'htm', 'php', 'asp', 'aspx', 'jsp', 'cgi', 'pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'avif', 'txt', 'xml', 'json', 'csv', 'zip', 'gz', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'mp3', 'mp4', 'mov', 'css', 'js', 'ico', 'rss', 'atom' );
		return str_starts_with( $first, 'www.' ) || ! in_array( $match[1], $files, true );
	}

	/**
	 * Date in the stored form (UTC, `Y-m-d H:i:s`) or null.
	 *
	 * @param mixed $value ISO date, MySQL date or empty.
	 */
	private static function date( $value ): ?string {
		if ( ! $value ) {
			return null;
		}
		$time = strtotime( (string) $value . ( preg_match( '/Z|[+-]\d\d:?\d\d$/', (string) $value ) ? '' : ' UTC' ) );
		return $time ? gmdate( 'Y-m-d H:i:s', $time ) : null;
	}

	/**
	 * Checks a prepared row. Messages say what is wrong and what to do (voice.md).
	 *
	 * @param array<string,mixed> $row        Prepared row.
	 * @param int                 $exclude_id ID of the row being updated, 0 for a new one.
	 * @return true|WP_Error
	 */
	public static function validate( array $row, int $exclude_id = 0 ) {
		if ( '' === $row['source'] || ( '/' === $row['source'] && 'exact' !== $row['match_type'] ) ) {
			return self::error( 'wpfair_redirect_source_missing', __( 'The source is missing. Enter the path that should redirect, for example /old-page.', 'wpfair-redirect' ) );
		}
		$root = self::protected_root( $row );
		if ( '' !== $root ) {
			return self::error(
				'wpfair_redirect_source_protected',
				sprintf(
					/* translators: %s: a path WordPress uses itself, such as /wp-content */
					__( 'WordPress uses %s itself, so wpfair Redirect cannot redirect it. Choose another source.', 'wpfair-redirect' ),
					$root
				)
			);
		}
		if ( preg_match( '/[\x00-\x1F\x7F]/', $row['source'] . $row['target'] ) ) {
			return self::error( 'wpfair_redirect_control', __( 'The source or the target contains a line break or another control character. Remove it; a URL never contains one.', 'wpfair-redirect' ) );
		}
		if ( 'regex' === $row['match_type'] && ! self::regex_valid( $row['source'], $row['ignore_case'] ) ) {
			return self::error( 'wpfair_redirect_regex_invalid', __( 'The regular expression is not valid. Check brackets and special characters, or use the match type Exact.', 'wpfair-redirect' ) );
		}
		if ( 'exact' !== $row['match_type'] && ! empty( $row['probe'] ) && ! self::pattern_fast( Matcher::compile( $row )['regex'] ) ) {
			return self::error( 'wpfair_redirect_pattern_slow', __( 'This pattern needs too many steps to test a long URL, so it would slow down the site. Make it simpler: use fewer * or avoid a repeat inside a repeat, such as (a+)+.', 'wpfair-redirect' ) );
		}
		if ( ! in_array( $row['status_code'], self::CODES, true ) ) {
			return self::error( 'wpfair_redirect_code_invalid', __( 'This status code is not supported. Choose 301, 302, 303, 307, 308, 410 or 451.', 'wpfair-redirect' ) );
		}
		if ( ! empty( $row['bad_target'] ) ) {
			return new WP_Error(
				'wpfair_redirect_target_invalid',
				$row['bad_target']['message'],
				array(
					'status'     => 400,
					// The field and a corrected value, so the editor can offer the fix with one click.
					'field'      => $row['bad_target']['field'],
					'index'      => $row['bad_target']['index'],
					'suggestion' => $row['bad_target']['suggestion'],
				)
			);
		}
		if ( 'url' === $row['target_type'] && '' === $row['target'] ) {
			return self::error( 'wpfair_redirect_target_missing', __( 'The target is missing. Enter a URL or a path like /new-page.', 'wpfair-redirect' ) );
		}
		// "Post or page" chosen, nothing picked in the list (#181): "does not exist" would point the wrong way.
		if ( 'post' === $row['target_type'] && ! $row['target_id'] ) {
			return self::error( 'wpfair_redirect_target_missing', __( 'No post or page is chosen. Search for one and pick it in the list, or enter a URL.', 'wpfair-redirect' ) );
		}
		if ( 'post' === $row['target_type'] && ( ! get_post( $row['target_id'] ) || ( is_user_logged_in() && ! current_user_can( 'read_post', $row['target_id'] ) ) ) ) {
			return self::error( 'wpfair_redirect_target_missing', __( 'The target post does not exist. Choose another post or enter a URL.', 'wpfair-redirect' ) );
		}
		if ( 'term' === $row['target_type'] && ! get_term( $row['target_id'] ) ) {
			return self::error( 'wpfair_redirect_target_missing', __( 'The target term does not exist. Choose another one or enter a URL.', 'wpfair-redirect' ) );
		}
		if ( 'exact' === $row['match_type'] && 'url' === $row['target_type'] && ! $row['conditions'] && self::is_self( $row ) ) {
			return self::error( 'wpfair_redirect_loop', __( 'The source and the target are the same URL, which would loop. Enter a different target.', 'wpfair-redirect' ) );
		}
		if ( 'short' === $row['kind'] && ! preg_match( '~^/[^\s?#]+$~u', $row['source'] ) ) {
			return self::error( 'wpfair_redirect_short_name', __( 'A short link name cannot contain spaces, ? or #. Use letters, digits and hyphens.', 'wpfair-redirect' ) );
		}
		if ( 'short' === $row['kind'] && self::taken( $row['source'] ) ) {
			return self::error( 'wpfair_redirect_short_taken', __( 'A page of the site already uses this URL. Choose another name for the short link.', 'wpfair-redirect' ), 409 );
		}
		if ( ! empty( $row['dropped'] ) ) {
			return self::error( 'wpfair_redirect_conditions', __( 'A condition is unknown or its value is not valid, and leaving it out would make the redirect apply more widely. Fix or remove the condition.', 'wpfair-redirect' ) );
		}
		if ( count( $row['conditions'] ) > Conditions::MAX ) {
			return self::error(
				'wpfair_redirect_conditions',
				sprintf(
					/* translators: %d: maximum number of conditions */
					__( 'A redirect can have at most %d conditions. Remove some, or split the redirect.', 'wpfair-redirect' ),
					Conditions::MAX
				)
			);
		}
		if ( $row['starts_at'] && $row['ends_at'] && $row['starts_at'] >= $row['ends_at'] ) {
			return self::error( 'wpfair_redirect_dates', __( 'The end date is before the start date. Change one of them.', 'wpfair-redirect' ) );
		}
		if ( ! empty( $row['unreadable'] ) ) {
			return self::error( 'wpfair_redirect_rotation', __( 'The further targets of this short link cannot be read. Check the rotation column of the file.', 'wpfair-redirect' ) );
		}
		if ( $row['rotation'] && ( 'short' !== $row['kind'] || 'url' !== $row['target_type'] || '' === $row['target'] ) ) {
			return self::error( 'wpfair_redirect_rotation', __( 'Only short links with a target URL can rotate between targets.', 'wpfair-redirect' ) );
		}
		if ( $row['rotation'] && in_array( '', array_column( $row['rotation']['targets'], 'url' ), true ) ) {
			return self::error( 'wpfair_redirect_rotation', __( 'A further target has no URL. Enter a URL that starts with https://, or remove the target.', 'wpfair-redirect' ) );
		}
		foreach ( $row['rotation']['targets'] ?? array() as $target ) {
			if ( self::is_self( array( 'target' => $target['url'] ) + $row ) ) {
				return self::error( 'wpfair_redirect_loop', __( 'A further target is the short link itself, which would loop. Enter a different URL.', 'wpfair-redirect' ) );
			}
		}
		if ( '' !== $row['fallback'] && ! $row['ends_at'] && ! $row['max_hits'] ) {
			return self::error( 'wpfair_redirect_fallback', __( 'A URL for after the end needs an end: an end date or a number of hits. Add one, or remove the URL.', 'wpfair-redirect' ) );
		}
		$existing = self::find_duplicate( $row, $exclude_id );
		if ( $existing ) {
			// The ID goes along, so the quick-add row offers to edit that one (#181).
			return new WP_Error(
				'wpfair_redirect_duplicate',
				sprintf(
					/* translators: %d: ID of the existing redirect */
					__( 'A redirect for this source already exists (ID %d). Edit that one or change the source.', 'wpfair-redirect' ),
					$existing
				),
				array(
					'status' => 409,
					'id'     => $existing,
				)
			);
		}
		return true;
	}

	/**
	 * The protected path (`/wp-content`, `/wp-admin`, …) every URL a source matches falls under, '' when
	 * the source can match other paths too. The Redirector never redirects those paths (#105), so such a
	 * redirect would be saved and never apply. Patterns count by their literal start, so a catch-all
	 * like `^/(.*)$` stays possible.
	 *
	 * @param array<string,mixed> $row Prepared row.
	 */
	public static function protected_root( array $row ): string {
		$path = Path::stored( (string) $row['source'] )['path'];
		if ( 'exact' === $row['match_type'] ) {
			return Redirector::protected_root( $path );
		}
		$whole = 'wildcard' === $row['match_type'] && ! str_contains( $path, '*' );
		return Redirector::protected_root( Matcher::compile( $row )['prefix'], ! $whole );
	}

	/**
	 * Whether a regular expression compiles. preg_match() warns on invalid patterns; the warning is
	 * caught here instead of reaching the page.
	 *
	 * @param string $pattern     Pattern without delimiters.
	 * @param bool   $ignore_case Case-insensitive.
	 */
	public static function regex_valid( string $pattern, bool $ignore_case ): bool {
		set_error_handler( static fn() => true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- turns the warning of an invalid pattern into a return value.
		$result = preg_match( self::regex( $pattern, $ignore_case ), '' );
		restore_error_handler();
		return false !== $result;
	}

	/**
	 * Whether a compiled pattern tests a long path within PCRE's backtrack limit (#195). A repeat inside a
	 * repeat (`(a+)+$`) takes exponential steps on a path that almost matches; PCRE then gives up, the
	 * redirect never applies, and every request pays for the steps. The probe runs with PHP's default
	 * limit, whatever the host set, and puts the host's value back. Two paths of about 2,000 characters,
	 * letters and digits; a pattern that only backtracks on other characters passes, as it did before.
	 *
	 * @param string $regex Pattern with delimiters, from Matcher::compile().
	 */
	public static function pattern_fast( string $regex ): bool {
		$limit = (string) ini_get( 'pcre.backtrack_limit' );
		ini_set( 'pcre.backtrack_limit', '1000000' ); // phpcs:ignore WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged -- pcre.backtrack_limit only, the same limit for every host, restored below.
		try {
			foreach ( array( 'a', '1' ) as $char ) {
				if ( false === preg_match( $regex, '/' . str_repeat( $char, 2000 ) . '!/' ) ) {
					return false;
				}
			}
			return true;
		} finally {
			ini_set( 'pcre.backtrack_limit', $limit ); // phpcs:ignore WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged -- restores the host's value.
		}
	}

	/**
	 * Pattern with delimiters and flags.
	 *
	 * @param string $pattern     Pattern as entered.
	 * @param bool   $ignore_case Case-insensitive.
	 */
	public static function regex( string $pattern, bool $ignore_case ): string {
		return '~' . str_replace( '~', '\~', $pattern ) . '~u' . ( $ignore_case ? 'i' : '' );
	}

	/**
	 * Whether a page of the site has this URL. Links of link plugins (ThirstyAffiliates) do not count: they
	 * are what an import replaces.
	 *
	 * @param string $source Path.
	 */
	private static function taken( string $source ): bool {
		$post = url_to_postid( home_url( $source ) );
		/**
		 * Post types whose posts are links, not pages; a short link may take over their URL.
		 *
		 * @param string[] $types Post types.
		 */
		$links = (array) apply_filters( 'wpfair_redirect_link_post_types', array( 'thirstylink', 'pretty-link' ) );
		return $post && ! in_array( get_post_type( $post ), $links, true );
	}

	/**
	 * Whether an exact redirect points to its own source.
	 *
	 * @param array<string,mixed> $row Prepared row.
	 */
	private static function is_self( array $row ): bool {
		if ( ! Path::is_local( $row['target'] ) ) {
			return false;
		}
		$source = Path::stored( $row['source'] );
		$target = Path::split( $row['target'] );
		return Path::key( $source['path'], true, true ) === Path::key( $target['path'], true, true ) && $source['query'] === $target['query'];
	}

	/**
	 * ID of another redirect with the same source and match type, 0 when there is none.
	 *
	 * @param array<string,mixed> $row        Prepared row.
	 * @param int                 $exclude_id Row to leave out.
	 */
	public static function find_duplicate( array $row, int $exclude_id = 0 ): int {
		global $wpdb;
		$hash = self::source_hash( $row );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, source, conditions FROM %i WHERE source_hash = %s AND match_type = %s AND id <> %d', self::table(), $hash, $row['match_type'], $exclude_id ), ARRAY_A );
		foreach ( (array) $rows as $other ) {
			// Same source with different conditions or query arguments is allowed: that is how one path goes to
			// two targets. The hash already says the paths are equal under the flags.
			if ( self::decode( $other['conditions'] ) === $row['conditions'] && Path::args( Path::stored( $other['source'] )['query'] ) == Path::args( Path::stored( $row['source'] )['query'] ) ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- same arguments in any order.
				return (int) $other['id'];
			}
		}
		return 0;
	}

	/**
	 * Hash of the source: for exact sources over the compared form of the path, for patterns over the pattern.
	 *
	 * @param array<string,mixed> $row Prepared row.
	 */
	public static function source_hash( array $row ): string {
		if ( 'exact' !== $row['match_type'] ) {
			return md5( $row['match_type'] . ':' . $row['source'] );
		}
		return Path::hash( Path::stored( $row['source'] )['path'], $row['ignore_case'], $row['ignore_slash'] );
	}

	/**
	 * Whether a redirect has ended: after its end date, or after its hit limit.
	 *
	 * @param array<string,mixed> $row Redirect.
	 * @param string              $now Current UTC time, Y-m-d H:i:s.
	 */
	public static function ended( array $row, string $now ): bool {
		return ( ! empty( $row['ends_at'] ) && $now >= $row['ends_at'] ) || ( ! empty( $row['max_hits'] ) && (int) $row['hits'] >= (int) $row['max_hits'] );
	}

	/**
	 * Adds a redirect.
	 *
	 * @param array<string,mixed> $data Input.
	 * @return int|WP_Error ID of the new row.
	 */
	public static function insert( array $data ) {
		global $wpdb;
		$base = self::defaults();
		if ( 'short' === ( $data['kind'] ?? '' ) ) {
			$settings            = wpfair_redirect_get_settings();
			$base['status_code'] = $settings['short_code'];
			$base['nofollow']    = $settings['short_nofollow'];
		}
		$row   = self::prepare( $data, $base );
		$valid = self::validate( $row );
		if ( true !== $valid ) {
			return $valid;
		}
		$now = current_time( 'mysql', true );
		self::mark_writes();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- own table.
		$ok = $wpdb->insert(
			self::table(),
			self::to_db( $row ) + array(
				'created_by' => get_current_user_id(),
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		if ( ! $ok ) {
			return self::error( 'wpfair_redirect_db', __( 'The redirect was not saved. Try again; if it fails again, check the database connection.', 'wpfair-redirect' ), 500 );
		}
		$id = (int) $wpdb->insert_id;
		self::changed();
		if ( ! self::$deferred ) {
			/**
			 * A redirect was created; the 404 log marks the entries it covers as fixed.
			 *
			 * @param int                 $id  Redirect ID.
			 * @param array<string,mixed> $row Redirect.
			 */
			do_action( 'wpfair_redirect_created', $id, $row + array( 'id' => $id ) );
		}
		return $id;
	}

	/**
	 * Changes a redirect.
	 *
	 * @param int                 $id   Redirect ID.
	 * @param array<string,mixed> $data Changed fields.
	 * @return true|WP_Error
	 */
	public static function update( int $id, array $data ) {
		global $wpdb;
		$current = self::get( $id );
		if ( ! $current ) {
			return self::error( 'wpfair_redirect_not_found', __( 'This redirect does not exist. It may have been deleted already.', 'wpfair-redirect' ), 404 );
		}
		$row   = self::prepare( $data, array_intersect_key( $current, self::defaults() ) );
		$valid = self::validate( $row, $id );
		if ( true !== $valid ) {
			return $valid;
		}
		$columns = self::to_db( $row ) + array( 'updated_at' => current_time( 'mysql', true ) );
		// Hits per target belong to the URLs they were counted for: a changed list starts them again (#64).
		if ( wp_json_encode( Rotation::urls( $row ) ) !== wp_json_encode( Rotation::urls( $current ) ) ) {
			Rotation::forget( $id );
		}
		// A new target has not been checked yet (#60).
		if ( $row['target'] !== $current['target'] || $row['target_type'] !== $current['target_type'] ) {
			$columns['target_status']  = 0;
			$columns['target_checked'] = null;
		}
		self::mark_writes();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		$ok = $wpdb->update( self::table(), $columns, array( 'id' => $id ) );
		if ( false === $ok ) {
			return self::error( 'wpfair_redirect_db', __( 'The redirect was not saved. Try again; if it fails again, check the database connection.', 'wpfair-redirect' ), 500 );
		}
		self::changed();
		return true;
	}

	/**
	 * Sets one column on many rows without validation; for enable, disable and group changes.
	 *
	 * @param int[]  $ids    Redirect IDs.
	 * @param string $column enabled, group_name or status_code.
	 * @param mixed  $value  New value.
	 * @return int Rows changed.
	 */
	public static function set( array $ids, string $column, $value ): int {
		global $wpdb;
		if ( ! $ids || ! in_array( $column, array( 'enabled', 'group_name', 'status_code' ), true ) ) {
			return 0;
		}
		$ids = array_map( 'absint', $ids );
		// A 410 or 451 has no target; giving it a redirect code would send visitors to the front page.
		$only = 'status_code' === $column ? " AND target_type <> 'none'" : '';
		self::mark_writes();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table; the IN list is one %d per ID, $only is a constant.
		$count = (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET %i = %s, updated_at = %s WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')' . $only, array_merge( array( self::table(), $column, $value, current_time( 'mysql', true ) ), $ids ) ) );
		self::changed();
		return $count;
	}

	/**
	 * Deletes redirects and their statistics.
	 *
	 * @param int[] $ids Redirect IDs.
	 * @return int Rows deleted.
	 */
	public static function delete( array $ids ): int {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		if ( ! $ids ) {
			return 0;
		}
		$in     = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$tables = wpfair_redirect_tables();
		self::mark_writes();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own tables; the IN list is one %d per ID.
		$count = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id IN ($in)", array_merge( array( $tables['redirects'] ), $ids ) ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE redirect_id IN ($in)", array_merge( array( $tables['stats'] ), $ids ) ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE redirect_id IN ($in)", array_merge( array( $tables['pages'] ), $ids ) ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE redirect_id IN ($in)", array_merge( array( $tables['rotation'] ), $ids ) ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE redirect_id IN ($in)", array_merge( array( $tables['breakdown'] ), $ids ) ) );
		// phpcs:enable
		self::changed();
		return $count;
	}

	/**
	 * Deletes every redirect with one origin, e.g. to undo an import.
	 *
	 * @param string $origin Origin, e.g. `import:redirection`.
	 * @return int Rows deleted.
	 */
	public static function delete_origin( string $origin ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		$ids     = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE origin = %s', self::table(), $origin ) ) );
		$deleted = 0;
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$deleted += self::delete( $chunk );
		}
		return $deleted;
	}

	/**
	 * The latest file imports that still have rows, newest first (#183): their run and how many redirects and
	 * short links each brought, so Undo import is there after a reload too. The run starts with its UTC time,
	 * so the origins sort by it.
	 *
	 * @param int $limit Runs at most.
	 * @return array<int,array{run: string, redirect: int, short: int}>
	 */
	public static function file_runs( int $limit ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, on the Tools tab only.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT origin, kind, COUNT(*) AS n FROM %i WHERE origin LIKE %s GROUP BY origin, kind ORDER BY origin DESC', self::table(), $wpdb->esc_like( 'import-file:' ) . '%' ), ARRAY_A );
		$runs = array();
		foreach ( $rows as $row ) {
			$run = substr( (string) $row['origin'], 12 );
			if ( ! isset( $runs[ $run ] ) ) {
				if ( count( $runs ) >= $limit ) {
					break;
				}
				$runs[ $run ] = array(
					'run'      => $run,
					'redirect' => 0,
					'short'    => 0,
				);
			}
			$runs[ $run ][ 'short' === $row['kind'] ? 'short' : 'redirect' ] += (int) $row['n'];
		}
		return array_values( $runs );
	}

	/**
	 * Moves every short link to a new prefix after the setting changed.
	 *
	 * @param string $from Previous prefix.
	 * @param string $to   New prefix.
	 * @return int Short links moved.
	 */
	public static function move_short_prefix( string $from, string $to ): int {
		global $wpdb;
		$moved = 0;
		foreach ( self::query( array( 'kind' => 'short' ) ) as $row ) {
			if ( ! str_starts_with( $row['source'], '/' . $from . '/' ) ) {
				continue;
			}
			$source = '/' . $to . '/' . substr( $row['source'], strlen( $from ) + 2 );
			$hash   = Path::hash( $source, $row['ignore_case'], $row['ignore_slash'] );
			self::mark_writes();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
			$moved += (int) $wpdb->update(
				self::table(),
				array(
					'source'      => $source,
					'source_hash' => $hash,
				),
				array( 'id' => $row['id'] )
			);
		}
		self::changed();
		return $moved;
	}

	/**
	 * One redirect.
	 *
	 * @param int $id Redirect ID.
	 * @return array<string,mixed>|null
	 */
	public static function get( int $id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A );
		return $row ? self::from_db( $row ) : null;
	}

	/**
	 * Redirects for a list.
	 *
	 * @param array<string,mixed> $args search, kind, origin, enabled, match_type, status_code, group, ids, after (ID), orderby, order, page, per_page (0 = all).
	 * @return array<int,array<string,mixed>>
	 */
	public static function query( array $args = array() ): array {
		$rows = List_Query::rows( self::table(), self::where( $args ), $args, array( 'id', 'source', 'hits', 'last_hit', 'created_at', 'updated_at', 'position', 'status_code' ), 'id' );
		return array_map( array( self::class, 'from_db' ), $rows );
	}

	/**
	 * Number of redirects for a list.
	 *
	 * @param array<string,mixed> $args As query().
	 */
	public static function count( array $args = array() ): int {
		return List_Query::count( self::table(), self::where( $args ) );
	}

	/**
	 * WHERE clause with placeholders and its values.
	 *
	 * @param array<string,mixed> $args Filters.
	 * @return array{0: string, 1: array<int,mixed>}
	 */
	private static function where( array $args ): array {
		global $wpdb;
		$where  = array( '1=1' );
		$values = array();
		foreach ( array( 'kind', 'origin', 'match_type', 'group_name' ) as $column ) {
			if ( isset( $args[ $column ] ) && '' !== $args[ $column ] ) {
				$where[]  = "$column = %s";
				$values[] = (string) $args[ $column ];
			}
		}
		if ( isset( $args['status_code'] ) && $args['status_code'] ) {
			$where[]  = 'status_code = %d';
			$values[] = (int) $args['status_code'];
		}
		if ( isset( $args['enabled'] ) && null !== $args['enabled'] && '' !== $args['enabled'] ) {
			$where[]  = 'enabled = %d';
			$values[] = (int) rest_sanitize_boolean( $args['enabled'] );
		}
		if ( ! empty( $args['ids'] ) ) {
			$ids     = array_map( 'intval', (array) $args['ids'] );
			$where[] = 'id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
			$values  = array_merge( $values, $ids );
		}
		// Keyset paging for reading a whole table in blocks: rows after this ID.
		if ( ! empty( $args['after'] ) ) {
			$where[]  = 'id > %d';
			$values[] = (int) $args['after'];
		}
		if ( isset( $args['origin_prefix'] ) && '' !== $args['origin_prefix'] ) {
			$where[]  = 'origin LIKE %s';
			$values[] = $wpdb->esc_like( (string) $args['origin_prefix'] ) . '%';
		}
		if ( ! empty( $args['search'] ) ) {
			list( $clause, $like ) = List_Query::search( array( 'source', 'target', 'note', 'group_name' ), (string) $args['search'] );
			$where[]               = $clause;
			$values                = array_merge( $values, $like );
		}
		return array( implode( ' AND ', $where ), $values );
	}

	/**
	 * Enabled exact redirects whose source hash is one of the given; the one query per page view.
	 *
	 * @param string[] $hashes       Candidate hashes from Path::candidates().
	 * @param bool     $enabled_only False also returns redirects that are turned off (the URL tester, #223).
	 * @return array<int,array<string,mixed>>
	 */
	public static function find_exact( array $hashes, bool $enabled_only = true ): array {
		global $wpdb;
		if ( ! $hashes ) {
			return array();
		}
		$in     = implode( ',', array_fill( 0, count( $hashes ), '%s' ) );
		$values = array_merge( array( self::table() ), $hashes );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- own table, read on every page view, the IN list is one %s per hash. Object cache would go stale across requests that change redirects.
		$rows = $enabled_only
			? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE source_hash IN ($in) AND match_type = 'exact' AND enabled = 1 ORDER BY position ASC, id ASC", $values ), ARRAY_A )
			: $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE source_hash IN ($in) AND match_type = 'exact' ORDER BY position ASC, id ASC", $values ), ARRAY_A );
		// phpcs:enable
		return array_map( array( self::class, 'from_db' ), (array) $rows );
	}

	/**
	 * Every wildcard and regex redirect, turned off ones included, in the order the Matcher tries them;
	 * for the URL tester only (#223), the front end reads the cache.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function find_patterns(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, read on request in the admin.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE match_type IN ('wildcard','regex') ORDER BY position ASC, id ASC", self::table() ), ARRAY_A );
		return array_map( array( self::class, 'from_db' ), (array) $rows );
	}

	/**
	 * Every redirect with a given target; used when a post's URL changes and to find chains.
	 *
	 * @param string $type   post, term or url.
	 * @param int    $id     Target ID for post and term.
	 * @param string $target Target for url.
	 * @return array<int,array<string,mixed>>
	 */
	public static function find_by_target( string $type, int $id = 0, string $target = '' ): array {
		global $wpdb;
		if ( 'url' === $type ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE target_type = 'url' AND target = %s", self::table(), $target ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE target_type = %s AND target_id = %d', self::table(), $type, $id ), ARRAY_A );
		}
		return array_map( array( self::class, 'from_db' ), (array) $rows );
	}

	/**
	 * The cache the front end reads instead of the table: number of enabled exact redirects and the enabled
	 * pattern redirects in order. Autoloaded, so a page view without an exact candidate costs no query.
	 *
	 * @return array{exact: int, patterns: array<int,array<string,mixed>>}
	 */
	public static function cache(): array {
		$cache = get_option( self::CACHE, null );
		$mark  = self::mark();
		// An expired mark no rebuild has covered yet: a run ended, maybe before its resume() (#220).
		if ( ! is_array( $cache ) || self::CACHE_VERSION !== ( $cache['v'] ?? 0 ) || ( $mark > (int) ( $cache['stale_seen'] ?? 0 ) && $mark < time() - self::STALE_AFTER ) ) {
			$cache = self::rebuild();
		}
		return $cache;
	}

	/**
	 * Rebuilds the cache from the table: the number of exact redirects with a filter of their hashes, and
	 * the wildcard and regex redirects compiled for Matcher::find(), indexed by the first path segment
	 * their source requires (`any` for sources that require none). Per pattern only what the match needs,
	 * as a list `[id, regex, prefix, with_query, ignore_case]`: WordPress unserializes the option on every
	 * page view, and full rows made that the largest cost; the row of a match is read by its ID.
	 *
	 * `stale_seen` is the last stale mark a rebuild has covered (#220): the mark is read before the table, and
	 * taken only when it has already expired, so every write of the runs that set it is in the table by then.
	 *
	 * @return array{v: int, exact: int, filter: string|null, patterns: array<int,array{0: int, 1: string, 2: string, 3: bool, 4: bool}>, index: array<string,int[]>, any: int[], stale_seen: int}
	 */
	public static function rebuild(): array {
		$mark     = self::mark();
		$previous = get_option( self::CACHE, null );
		$seen     = is_array( $previous ) ? (int) ( $previous['stale_seen'] ?? 0 ) : 0;
		if ( $mark < time() - self::STALE_AFTER ) {
			$seen = max( $seen, $mark );
		}
		global $wpdb;
		$table = self::table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, builds the cache.
		$exact  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE match_type = 'exact' AND enabled = 1", $table ) );
		$filter = null;
		if ( $exact <= self::FILTER_MAX ) {
			$starts = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT LEFT(source_hash, 8) FROM %i WHERE match_type = 'exact' AND enabled = 1", $table ) );
			sort( $starts, SORT_STRING );
			$filter = implode( '', $starts );
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE match_type IN ('wildcard','regex') AND enabled = 1 ORDER BY position ASC, id ASC", $table ), ARRAY_A );
		// phpcs:enable
		$patterns = array();
		$index    = array();
		$any      = array();
		foreach ( (array) $rows as $i => $row ) {
			$row        = self::from_db( $row );
			$compiled   = Matcher::compile( $row );
			$patterns[] = array( $row['id'], $compiled['regex'], $compiled['prefix'], $compiled['with_query'], $row['ignore_case'] );
			$segment    = Matcher::segment( $compiled['prefix'], false );
			if ( '' === $segment ) {
				$any[] = $i;
			} else {
				$index[ $segment ][] = $i;
			}
		}
		$cache = array(
			'v'          => self::CACHE_VERSION,
			'exact'      => $exact,
			'filter'     => $filter,
			'patterns'   => $patterns,
			'index'      => $index,
			'any'        => $any,
			'stale_seen' => $seen,
		);
		// A large cache would be loaded on every request, also in the admin, REST and cron.
		update_option( self::CACHE, $cache, strlen( maybe_serialize( $cache ) ) <= self::AUTOLOAD_MAX );
		return $cache;
	}

	/**
	 * Defers cache rebuilds until resume(); for imports that write thousands of rows.
	 */
	public static function defer(): void {
		self::$deferred = true;
		self::$dirty    = false;
		self::$marked   = 0;
	}

	/**
	 * Ends defer() and rebuilds the cache once, if anything was written meanwhile or a run left a mark no
	 * rebuild has covered (a retry that finds only existing items, #220). The mark stays: another run may
	 * still write. Once it expires, the next read rebuilds once more.
	 */
	public static function resume(): void {
		self::$deferred = false;
		$cache          = get_option( self::CACHE, null );
		if ( self::$dirty || self::mark() > ( is_array( $cache ) ? (int) ( $cache['stale_seen'] ?? 0 ) : 0 ) ) {
			self::$dirty = false;
			self::rebuild();
			/** This action is documented in src/class-redirect-store.php */
			do_action( 'wpfair_redirect_redirects_changed' );
		}
	}

	/**
	 * Finishes a deferred run when the request ends before resume(): a fatal error or the time limit (#220).
	 * A killed process runs no shutdown handler; for it the stale mark expires.
	 */
	public static function shutdown(): void {
		if ( self::$deferred && self::$dirty ) {
			self::resume();
		}
	}

	/**
	 * Sets the stale mark before a deferred write (#220): on the run's first write and again every 30 seconds
	 * while it writes, so a run killed at any point leaves no redirect outside an active or uncovered mark.
	 * Every writer stores "now" without reading first: of two at the same time, either value is current.
	 * Outside defer() it does nothing. A caller that wraps writes in a transaction calls it before START
	 * TRANSACTION, so a rollback cannot take the mark along (Importer::items()).
	 */
	public static function mark_writes(): void {
		if ( ! self::$deferred || time() - self::$marked < self::STALE_AFTER / 2 ) {
			return;
		}
		self::$marked = time();
		update_option( self::STALE, self::$marked, true );
		if ( ! self::$shutdown ) {
			self::$shutdown = true;
			register_shutdown_function( array( self::class, 'shutdown' ) );
		}
	}

	/**
	 * Time of the last deferred write activity on this site, 0 for none (#220).
	 */
	public static function mark(): int {
		return (int) get_option( self::STALE, 0 );
	}

	/**
	 * Whether a deferred run may be writing now or ended less than STALE_AFTER ago, so the cache can miss
	 * redirects it wrote (#220). Matcher::find() then asks the table for exact redirects.
	 */
	public static function stale(): bool {
		return self::mark() >= time() - self::STALE_AFTER;
	}

	/**
	 * Called after every write.
	 */
	private static function changed(): void {
		if ( self::$deferred ) {
			// mark_writes() set the stale mark before the write.
			self::$dirty = true;
			return;
		}
		self::rebuild();
		/**
		 * Redirects changed: a page cache can purge here.
		 */
		do_action( 'wpfair_redirect_redirects_changed' );
	}

	/**
	 * Counts a hit on the redirect's own counter.
	 *
	 * @param int $id Redirect ID.
	 */
	public static function count_hit( int $id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, one write per redirect.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = hits + 1, last_hit = %s WHERE id = %d', self::table(), current_time( 'mysql', true ), $id ) );
	}

	/**
	 * Stored row → typed array.
	 *
	 * @param array<string,mixed> $row Database row.
	 * @return array<string,mixed>
	 */
	public static function from_db( array $row ): array {
		foreach ( array( 'id', 'target_id', 'status_code', 'position', 'hits', 'max_hits', 'target_status', 'created_by' ) as $key ) {
			$row[ $key ] = (int) ( $row[ $key ] ?? 0 );
		}
		foreach ( array( 'ignore_case', 'ignore_slash', 'enabled', 'nofollow' ) as $key ) {
			$row[ $key ] = (bool) (int) ( $row[ $key ] ?? 0 );
		}
		$row['conditions'] = self::decode( $row['conditions'] ?? '' );
		$row['rotation']   = Rotation::sanitize( self::decode( $row['rotation'] ?? '' ) );
		unset( $row['source_hash'] );
		return $row;
	}

	/**
	 * Prepared row → columns.
	 *
	 * @param array<string,mixed> $row Prepared row.
	 * @return array<string,mixed>
	 */
	private static function to_db( array $row ): array {
		$columns                = array_intersect_key( $row, self::defaults() );
		$columns['source_hash'] = self::source_hash( $row );
		$columns['conditions']  = $row['conditions'] ? wp_json_encode( $row['conditions'] ) : null;
		$columns['rotation']    = $row['rotation'] ? wp_json_encode( $row['rotation'] ) : null;
		foreach ( array( 'ignore_case', 'ignore_slash', 'enabled', 'nofollow' ) as $key ) {
			$columns[ $key ] = (int) $row[ $key ];
		}
		return $columns;
	}

	/**
	 * Conditions column → array.
	 *
	 * @param mixed $json Stored JSON.
	 * @return array<int,array<string,string>>
	 */
	private static function decode( $json ): array {
		$value = $json ? json_decode( (string) $json, true ) : array();
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Error with a status for REST.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message for the user.
	 * @param int    $status  HTTP status.
	 */
	private static function error( string $code, string $message, int $status = 400 ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
