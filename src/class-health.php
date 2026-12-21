<?php
/**
 * URL tester and health check (#14). Both run the matcher locally; no request leaves the site.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect;

defined( 'ABSPATH' ) || exit;

/**
 * Traces and problem detection.
 */
class Health {

	/** Hops after which a trace stops. */
	const MAX_HOPS = 10;

	/** Redirects checked at most per run. */
	const MAX_CHECKED = 5000;

	/**
	 * A visitor without login, cookies, referrer or known country on a desktop browser, now; the tester can
	 * override parts.
	 *
	 * @param array<string,mixed> $overrides Context values.
	 * @return array<string,mixed>
	 */
	public static function visitor( array $overrides = array() ): array {
		return array_merge(
			array(
				'logged_in' => false,
				'roles'     => array(),
				'mobile'    => false,
				'language'  => '',
				'referrer'  => '',
				'agent'     => 'Mozilla/5.0',
				'cookies'   => array(),
				'not_found' => false,
				'country'   => '',
				'weekday'   => (int) wp_date( 'N' ),
				'minute'    => (int) wp_date( 'G' ) * 60 + (int) wp_date( 'i' ),
			),
			$overrides
		);
	}

	/**
	 * Whether a path of this site shows content (front page, a post, a term archive, or a feed, search,
	 * author or date archive of WordPress) rather than a 404.
	 *
	 * @param string $path Clean path.
	 */
	public static function exists( string $path ): bool {
		if ( '/' === $path ) {
			return true;
		}
		$url = home_url( $path );
		if ( url_to_postid( $url ) ) {
			return true;
		}
		// Term archives: the last segment as a slug of a public taxonomy whose base matches.
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
			$term = get_term_by( 'slug', basename( $path ), $taxonomy->name );
			if ( $term && untrailingslashit( Path::split( (string) get_term_link( $term ) )['path'] ) === untrailingslashit( $path ) ) {
				return true;
			}
		}
		return self::archive( $path );
	}

	/**
	 * Whether a path is a feed, search, author or date archive by WordPress' rewrite rules (#183). Like
	 * WordPress, an author archive needs the author, a date archive a published post on that date, and a
	 * page beyond the first posts on that page.
	 *
	 * @param string $path Clean path.
	 */
	private static function archive( string $path ): bool {
		global $wp_rewrite;
		$request = trim( $path, '/' );
		foreach ( (array) $wp_rewrite->wp_rewrite_rules() as $match => $query ) {
			if ( ! preg_match( "#^$match#", $request, $matches ) ) {
				continue;
			}
			// The first rule that matches decides, as in WP::parse_request().
			parse_str( \WP_MatchesMapRegex::apply( (string) preg_replace( '!^.+\?!', '', $query ), $matches ), $vars );
			// A post or page that url_to_postid() did not find, such as /2026/11/missing-post/.
			if ( array_intersect_key( $vars, array_flip( array( 'name', 'pagename', 'p', 'page_id', 'attachment' ) ) ) ) {
				return false;
			}
			if ( isset( $vars['feed'] ) ) {
				return true;
			}
			if ( isset( $vars['author_name'] ) && ! get_user_by( 'slug', $vars['author_name'] ) ) {
				return false;
			}
			// Page 1 of a search or of an author shows without posts; a later page or a date archive needs
			// posts on that page, as in WP::handle_404().
			$paged = (int) ( $vars['paged'] ?? 1 );
			if ( $paged < 2 && ( isset( $vars['s'] ) || isset( $vars['author_name'] ) ) ) {
				return true;
			}
			if ( isset( $vars['s'] ) || isset( $vars['author_name'] ) || isset( $vars['year'] ) ) {
				$keys = array( 's', 'author_name', 'year', 'monthnum', 'day', 'paged' );
				return (bool) get_posts(
					array_intersect_key( $vars, array_flip( $keys ) ) + array(
						'post_type'      => isset( $vars['s'] ) ? 'any' : 'post',
						'fields'         => 'ids',
						'posts_per_page' => (int) get_option( 'posts_per_page' ),
					)
				);
			}
			return false;
		}
		return false;
	}

	/**
	 * The path of a target of this site that does not exist (#104), '' otherwise. Asked like the link scan
	 * does (Link_Scan::internal()); external targets, patterns with placeholders and protocol-relative URLs
	 * are left alone.
	 *
	 * @param string $target Stored target.
	 */
	public static function missing_path( string $target ): string {
		if ( '' === $target || ! Path::is_local( $target ) || str_starts_with( $target, '//' ) || preg_match( '/[$*]/', $target ) ) {
			return '';
		}
		$answer = Link_Scan::internal( Path::absolute( $target ) );
		return in_array( $answer['status'], array( 404, 410 ), true ) ? Path::split( $target )['path'] : '';
	}

	/**
	 * A warning for a target that is a path of this site that does not exist (#104), '' otherwise. The
	 * redirect is saved anyway, because the page may come later; the warning points to the target type
	 * "Post or page" of the editor.
	 *
	 * @param string $target Stored target.
	 */
	public static function target_warning( string $target ): string {
		$path = self::missing_path( $target );
		return '' === $path ? '' : sprintf(
			/* translators: %s: path of this site, such as /new-page */
			__( 'Saved, but %s does not exist on this site, so visitors land on an error page. To send them to a post or page, choose Post or page as the target.', 'wpfair-redirect' ),
			$path
		);
	}

	/**
	 * Follows a URL through the redirects of this site.
	 *
	 * @param string              $url     URL or path.
	 * @param array<string,mixed> $context Context overrides for conditions.
	 * @param bool                $explain Whether to name redirects that fit but did not answer (`skipped`, #223):
	 *                                     the URL tester and WP-CLI only, since it reads every pattern redirect;
	 *                                     the link scan and the Check trace many URLs and leave it off.
	 * @return array{steps: array<int,array<string,mixed>>, final: string, result: string, exists: bool, skipped: array<int,array<string,mixed>>}
	 *         result: none (no redirect), protected (a path the Redirector never redirects, #105), ok,
	 *         gone, loop, external, too_long. skipped: with none and $explain, the redirects whose source fits but that
	 *         did not answer, see Matcher::unanswered().
	 */
	public static function trace( string $url, array $context = array(), bool $explain = false ): array {
		$steps   = array();
		$skipped = array();
		$current = $url;
		$seen    = array();
		$result  = 'none';
		for ( $hop = 0; $hop < self::MAX_HOPS; $hop++ ) {
			$path = Path::split( $current )['path'];
			if ( ! Path::is_local( $current ) ) {
				$result = $steps ? 'external' : 'none';
				break;
			}
			$key = Path::key( $path, true, true ) . '?' . Path::split( $current )['query'];
			if ( isset( $seen[ $key ] ) ) {
				$result = 'loop';
				break;
			}
			$seen[ $key ] = true;
			// The Redirector leaves these paths to WordPress, whatever is stored; the trace agrees with it.
			if ( Redirector::is_protected( $path ) ) {
				$result = $steps ? 'ok' : 'protected';
				break;
			}
			// The web server sends an existing upload itself; only a missing one reaches the Redirector.
			if ( Redirector::is_upload_file( $path ) ) {
				$result = $steps ? 'ok' : 'none';
				break;
			}
			$visitor = self::visitor( $context + array( 'not_found' => ! self::exists( $path ) ) );
			$match   = Matcher::find( $current, $visitor );
			if ( ! $match ) {
				$result = $steps ? 'ok' : 'none';
				// A redirect that exists but did not answer is named with its reason, not "no redirect" (#223).
				$skipped = $steps || ! $explain ? array() : Matcher::unanswered( $current, $visitor );
				break;
			}
			$steps[] = array(
				'url'      => Path::absolute( $current ),
				'id'       => (int) $match['redirect']['id'],
				'source'   => $match['redirect']['source'],
				'code'     => $match['code'],
				'target'   => $match['url'],
				'external' => '' !== $match['url'] && ! Path::is_local( $match['url'] ),
				// A rotating short link sends each visitor to one of several targets; the trace follows the first.
				'rotates'  => ! empty( $match['redirect']['rotation'] ),
			);
			if ( '' === $match['url'] ) {
				$result = 'gone';
				break;
			}
			$current = $match['url'];
			if ( self::MAX_HOPS - 1 === $hop ) {
				$result = 'too_long';
			}
		}
		$final = Path::absolute( $current );
		return array(
			'steps'   => $steps,
			'final'   => $final,
			'result'  => $result,
			'exists'  => Path::is_local( $final ) ? self::exists( Path::split( $final )['path'] ) : true,
			'skipped' => $skipped,
		);
	}

	/** Transient with the last result of problems(); cleared when redirects or content change. */
	const CACHE = 'wpfair_redirect_health';

	/**
	 * Registers the hooks that make the stored result stale.
	 */
	public static function init(): void {
		$clear = static fn() => delete_transient( self::CACHE );
		add_action( 'wpfair_redirect_redirects_changed', $clear );
		add_action( 'save_post', $clear );
		add_action( 'deleted_post', $clear );
		add_action( 'edited_term', $clear );
		add_action( 'created_term', $clear );
		add_action( 'delete_term', $clear );
		add_action( 'transition_post_status', $clear );
	}

	/**
	 * Problems from the stored result, or a new check when there is none. A check of thousands of
	 * redirects takes seconds, so the Overview does not run it on every visit.
	 *
	 * @param bool $fresh Run the check even when a result is stored.
	 * @return array{problems: array<int,array<string,mixed>>, checked_at: string}
	 */
	public static function cached( bool $fresh = false ): array {
		$stored = $fresh ? false : get_transient( self::CACHE );
		if ( is_array( $stored ) && isset( $stored['problems'], $stored['checked_at'] ) ) {
			return $stored;
		}
		$result = array(
			'problems'   => self::problems(),
			'checked_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
		);
		set_transient( self::CACHE, $result, DAY_IN_SECONDS );
		return $result;
	}

	/**
	 * Problems of the stored redirects.
	 *
	 * @return array<int,array{type: string, id: int, source: string, message: string, fixable: bool}>
	 */
	public static function problems(): array {
		$problems = array();
		$now      = gmdate( 'Y-m-d H:i:s' );
		$add      = static function ( string $type, array $row, string $message, bool $fixable = false ) use ( &$problems ) {
			$problems[] = array(
				'type'    => $type,
				'id'      => (int) $row['id'],
				'source'  => $row['source'],
				'message' => $message,
				'fixable' => $fixable,
			);
		};
		$rows     = Redirect_Store::query(
			array(
				'enabled'  => true,
				'per_page' => self::MAX_CHECKED,
				'orderby'  => 'id',
				'order'    => 'asc',
			)
		);
		foreach ( $rows as $row ) {
			// Saved before such sources were refused (#105), or through a filter that protects more paths now.
			$root = Redirect_Store::protected_root( $row );
			if ( '' !== $root ) {
				$add(
					'protected',
					$row,
					sprintf(
						/* translators: %s: a path WordPress uses itself, such as /wp-content */
						__( 'WordPress uses %s itself, so this redirect never applies. Delete it or change its source.', 'wpfair-redirect' ),
						$root
					)
				);
				continue;
			}
			// After the end a fallback URL keeps the redirect running; without one it is dead weight.
			if ( '' === $row['fallback'] && Redirect_Store::ended( $row, $now ) ) {
				$hit_limit = $row['max_hits'] && $row['hits'] >= $row['max_hits'];
				$add(
					'expired',
					$row,
					$hit_limit
						? __( 'The hit limit is reached, so this redirect no longer runs. Delete it, raise the limit or add a URL for after the end.', 'wpfair-redirect' )
						: __( 'The schedule has ended, so this redirect no longer runs. Delete it or change the end date.', 'wpfair-redirect' )
				);
				continue;
			}
			// An ended redirect with a fallback sends visitors there, not to its target: the target checks do not
			// apply, and a chain through the fallback cannot be shortened by changing the target. Loops still count.
			$ended = Redirect_Store::ended( $row, $now );
			if ( ! $ended && 'url' === $row['target_type'] && Target_Check::broken( (int) $row['target_status'] ) ) {
				$add(
					'target_failing',
					$row,
					Target_Check::NO_ANSWER === (int) $row['target_status']
						? __( 'The target did not answer when wpfair Redirect checked it. Check the URL, or change the target.', 'wpfair-redirect' )
						: sprintf(
							/* translators: %d: HTTP status code, such as 404 */
							__( 'The target answered with %d when wpfair Redirect checked it, so visitors end on an error page. Change the target.', 'wpfair-redirect' ),
							(int) $row['target_status']
						)
				);
				continue;
			}
			if ( ! $ended && in_array( $row['target_type'], array( 'post', 'term' ), true ) && '' === Matcher::target( $row ) ) {
				$add( 'target_missing', $row, __( 'The target was deleted or is not published. Choose a new target.', 'wpfair-redirect' ) );
				continue;
			}
			if ( 'regex' === $row['match_type'] ) {
				// A target without placeholders that the pattern matches again loops.
				if ( ! $ended && 'url' === $row['target_type'] && ! str_contains( $row['target'], '$' ) && Path::is_local( $row['target'] ) && null !== Matcher::captures( $row, Path::split( $row['target'] ) ) ) {
					$add( 'loop', $row, __( 'The target matches the pattern again, which loops. Change the pattern or the target.', 'wpfair-redirect' ) );
				}
				continue;
			}
			$sample = 'wildcard' === $row['match_type'] ? str_replace( '*', 'sample', $row['source'] ) : $row['source'];
			if ( 'exact' === $row['match_type'] && ! $row['conditions'] && 'short' !== $row['kind'] && self::exists( Path::stored( $sample )['path'] ) ) {
				$add( 'hides_page', $row, __( 'A published page has this URL, and the redirect hides it. Delete the redirect or add the condition "Only when the page does not exist".', 'wpfair-redirect' ) );
			}
			if ( $row['conditions'] ) {
				continue;
			}
			$trace = self::trace( Path::encode( $sample ) );
			if ( 'loop' === $trace['result'] || 'too_long' === $trace['result'] ) {
				$add( 'loop', $row, __( 'The redirects lead back to where they started, so browsers stop with an error. Change one of the targets.', 'wpfair-redirect' ) );
			} elseif ( ! $ended && count( $trace['steps'] ) > 1 && 'exact' === $row['match_type'] && ! in_array( true, array_column( $trace['steps'], 'rotates' ), true ) ) {
				// A chain through a rotating short link is not one: shortening it would drop the rotation.
				$add(
					'chain',
					$row,
					sprintf(
						/* translators: %d: number of redirects in a row */
						__( 'Visitors pass %d redirects in a row. Point this redirect straight to the final URL.', 'wpfair-redirect' ),
						count( $trace['steps'] )
					),
					true
				);
			}
		}
		return $problems;
	}

	/**
	 * Points a redirect at the end of its chain; the other redirects of the chain stay as they are.
	 *
	 * @param int $id Redirect ID.
	 * @return true|\WP_Error
	 */
	public static function shorten( int $id ) {
		$row = Redirect_Store::get( $id );
		if ( ! $row ) {
			return new \WP_Error( 'wpfair_redirect_not_found', __( 'This redirect does not exist. It may have been deleted already.', 'wpfair-redirect' ), array( 'status' => 404 ) );
		}
		$trace = self::trace( Path::encode( $row['source'] ) );
		// After its end the redirect sends visitors to its fallback; changing the target would not shorten that.
		if ( Redirect_Store::ended( $row, current_time( 'mysql', true ) ) || in_array( true, array_column( $trace['steps'], 'rotates' ), true ) || count( $trace['steps'] ) < 2 || ! in_array( $trace['result'], array( 'ok', 'external', 'gone' ), true ) ) {
			return new \WP_Error( 'wpfair_redirect_no_chain', __( 'This redirect is not part of a chain any more. Run the check again.', 'wpfair-redirect' ), array( 'status' => 409 ) );
		}
		$last = end( $trace['steps'] );
		if ( 'gone' === $trace['result'] ) {
			return Redirect_Store::update( $id, array( 'status_code' => $last['code'] ) );
		}
		return Redirect_Store::update(
			$id,
			array(
				'target_type' => 'url',
				'target'      => $trace['final'],
			)
		);
	}
}
