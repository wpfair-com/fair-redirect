<?php
/**
 * Conditions of a redirect (#8): all must pass. They read only what the request already carries, so a
 * redirect with conditions costs no extra query.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect;

defined( 'ABSPATH' ) || exit;

/**
 * Condition types, sanitizing and checks.
 */
class Conditions {

	/** At most this many conditions per redirect. */
	const MAX = 5;

	/**
	 * Types and the operators they allow. `value` is free text unless the type lists values; `help` explains a
	 * free-text format, `warning` says why a condition cannot apply on this site.
	 *
	 * @return array<string,array{label: string, operators: string[], values?: array<string,string>, help?: string, warning?: string}>
	 */
	public static function types(): array {
		$roles = array();
		foreach ( wp_roles()->get_names() as $role => $name ) {
			$roles[ $role ] = translate_user_role( $name );
		}
		return array(
			'login'     => array(
				'label'     => __( 'Login status', 'wpfair-redirect' ),
				'operators' => array( 'is' ),
				'values'    => array(
					'in'  => __( 'Logged in', 'wpfair-redirect' ),
					'out' => __( 'Logged out', 'wpfair-redirect' ),
				),
			),
			'role'      => array(
				'label'     => __( 'User role', 'wpfair-redirect' ),
				'operators' => array( 'is', 'not' ),
				'values'    => $roles,
			),
			'device'    => array(
				'label'     => __( 'Device', 'wpfair-redirect' ),
				'operators' => array( 'is' ),
				'values'    => array(
					'mobile'  => __( 'Mobile', 'wpfair-redirect' ),
					'desktop' => __( 'Desktop', 'wpfair-redirect' ),
				),
			),
			'language'  => array(
				'label'     => __( 'Browser language', 'wpfair-redirect' ),
				'operators' => array( 'is', 'not' ),
			),
			'referrer'  => array(
				'label'     => __( 'Referrer', 'wpfair-redirect' ),
				'operators' => array( 'contains', 'not_contains' ),
				'help'      => __( 'The address of the page the visitor came from. Enter a part of it, for example facebook.com.', 'wpfair-redirect' ),
			),
			'cookie'    => array(
				'label'     => __( 'Cookie', 'wpfair-redirect' ),
				'operators' => array( 'exists', 'not_exists' ),
			),
			'agent'     => array(
				'label'     => __( 'User agent', 'wpfair-redirect' ),
				'operators' => array( 'contains', 'not_contains' ),
				'help'      => __( 'The name the browser or bot sends with each visit. Enter a part of it, for example Firefox or Googlebot.', 'wpfair-redirect' ),
			),
			'country'   => array_filter(
				array(
					'label'     => __( 'Country', 'wpfair-redirect' ),
					'operators' => array( 'is', 'not' ),
					'help'      => __( 'Two-letter country codes, separated by commas, for example DE, AT, CH. The country comes from your host or CDN, as chosen in the settings; wpfair Redirect looks up no IP address.', 'wpfair-redirect' ),
					'warning'   => '' === self::country_header() ? __( 'Choose where the country comes from under Settings, Conditions. Until then this condition never applies.', 'wpfair-redirect' ) : '',
					'detected'  => self::detected_sources(),
				)
			),
			'time'      => array(
				'label'     => __( 'Time of day', 'wpfair-redirect' ),
				'operators' => array( 'is', 'not' ),
				'help'      => __( 'From and to in the time zone of the site, for example 09:00-17:00 or 22:00-06:00.', 'wpfair-redirect' ),
			),
			'weekday'   => array(
				'label'     => __( 'Weekday', 'wpfair-redirect' ),
				'operators' => array( 'is', 'not' ),
				'values'    => array(
					'1-5' => __( 'Monday to Friday', 'wpfair-redirect' ),
					'6-7' => __( 'Saturday and Sunday', 'wpfair-redirect' ),
					'1'   => __( 'Monday', 'wpfair-redirect' ),
					'2'   => __( 'Tuesday', 'wpfair-redirect' ),
					'3'   => __( 'Wednesday', 'wpfair-redirect' ),
					'4'   => __( 'Thursday', 'wpfair-redirect' ),
					'5'   => __( 'Friday', 'wpfair-redirect' ),
					'6'   => __( 'Saturday', 'wpfair-redirect' ),
					'7'   => __( 'Sunday', 'wpfair-redirect' ),
				),
			),
			'not_found' => array(
				'label'     => __( 'Only when the page does not exist', 'wpfair-redirect' ),
				'operators' => array( 'is' ),
				'values'    => array( 'yes' => __( 'Yes', 'wpfair-redirect' ) ),
			),
		);
	}

	/**
	 * Known types and operators only, values as text. Unknown or empty conditions are left out; the caller
	 * compares the counts, because a missing condition makes a redirect apply more widely.
	 *
	 * @param array<int,mixed> $conditions Input.
	 * @return array<int,array{type: string, operator: string, value: string}>
	 */
	public static function sanitize( array $conditions ): array {
		$types = self::types();
		$clean = array();
		foreach ( $conditions as $condition ) {
			if ( ! is_array( $condition ) || ! isset( $types[ $condition['type'] ?? '' ] ) ) {
				continue;
			}
			$type     = $types[ $condition['type'] ];
			$operator = in_array( $condition['operator'] ?? '', $type['operators'], true ) ? $condition['operator'] : $type['operators'][0];
			$value    = self::value( $condition['type'], sanitize_text_field( (string) ( $condition['value'] ?? '' ) ) );
			// A value outside the type's list (a role that is gone) is left out, never replaced by the first one:
			// that would turn a role condition into an administrator-only redirect. Redirect_Store::validate()
			// then refuses the redirect.
			if ( '' === $value || ( isset( $type['values'] ) && ! isset( $type['values'][ $value ] ) ) ) {
				continue;
			}
			$clean[] = array(
				'type'     => $condition['type'],
				'operator' => $operator,
				'value'    => $value,
			);
		}
		// Not cut to MAX here: dropping a condition would widen the redirect. Redirect_Store::validate() refuses it.
		return $clean;
	}

	/**
	 * A free-text value in its stored form, or an empty string when it is not valid (the condition is then
	 * left out and the redirect refused). Country: upper-case codes joined by commas. Time: HH:MM-HH:MM.
	 *
	 * @param string $type  Condition type.
	 * @param string $value Sanitized text.
	 */
	private static function value( string $type, string $value ): string {
		switch ( $type ) {
			case 'country':
				$codes = array_filter( array_map( 'trim', explode( ',', strtoupper( $value ) ) ) );
				foreach ( $codes as $code ) {
					if ( ! preg_match( '/^[A-Z]{2}$/', $code ) ) {
						return '';
					}
				}
				return implode( ',', array_unique( $codes ) );
			case 'time':
				$value = preg_replace( '/\s+/', '', $value );
				if ( ! preg_match( '/^([01]\d|2[0-3]):([0-5]\d)-([01]\d|2[0-3]):([0-5]\d)$/', $value, $m ) || $m[1] . $m[2] === $m[3] . $m[4] ) {
					return '';
				}
				return $value;
			default:
				return $value;
		}
	}

	/**
	 * Where a host or CDN puts the visitor's country, by the setting `country_source`. Every one is a value a
	 * visitor could also send; it is trusted only when the site owner chose it, because their host or CDN
	 * overwrites it on every request.
	 */
	const COUNTRY_SOURCES = array(
		'cloudflare' => 'HTTP_CF_IPCOUNTRY',
		'cloudfront' => 'HTTP_CLOUDFRONT_VIEWER_COUNTRY',
		'vercel'     => 'HTTP_X_VERCEL_IP_COUNTRY',
		'appengine'  => 'HTTP_X_APPENGINE_COUNTRY',
		'geoip'      => 'GEOIP_COUNTRY_CODE',
	);

	/**
	 * The visitor's country as a two-letter code from the source chosen in the settings, or an empty
	 * string. Unknown (`XX`) and Tor (`T1`) count as none. No IP lookup and no external service.
	 */
	public static function country(): string {
		$key = self::country_header();
		return '' === $key ? '' : self::country_code( $key );
	}

	/**
	 * The key of $_SERVER the country is read from, or an empty string when no source is chosen.
	 */
	private static function country_header(): string {
		$source = (string) ( wpfair_redirect_get_settings()['country_source'] ?? 'none' );
		/**
		 * The server variable that holds the visitor's country, for a host with its own header. Return a key
		 * of $_SERVER only when the host sets it on every request, or an empty string for none.
		 *
		 * @param string $key    Key of $_SERVER from the setting, or an empty string.
		 * @param string $source The setting `country_source`.
		 */
		return (string) apply_filters( 'wpfair_redirect_country_header', self::COUNTRY_SOURCES[ $source ] ?? '', $source );
	}

	/**
	 * The request headers a condition type reads, for the Vary header of an answer that depends on it
	 * (#103). Time and weekday read none; the country only when its source is a request header.
	 *
	 * @param string $type Condition type.
	 * @return string[]
	 */
	public static function headers( string $type ): array {
		switch ( $type ) {
			case 'login':
			case 'role':
			case 'cookie':
				return array( 'Cookie' );
			case 'device':
				// wp_is_mobile() reads the client hint first, then the user agent.
				return array( 'User-Agent', 'Sec-CH-UA-Mobile' );
			case 'agent':
				return array( 'User-Agent' );
			case 'language':
				return array( 'Accept-Language' );
			case 'referrer':
				return array( 'Referer' );
			case 'country':
				$key = self::country_header();
				// HTTP_CF_IPCOUNTRY is the header CF-IPCountry (names are case-insensitive); a server variable such as GEOIP_COUNTRY_CODE is none.
				return str_starts_with( $key, 'HTTP_' ) ? array( str_replace( '_', '-', substr( $key, 5 ) ) ) : array();
		}
		return array();
	}

	/**
	 * The sources that carry a country on the current request, so the settings can say what the host sends.
	 *
	 * @return string[] Keys of COUNTRY_SOURCES.
	 */
	public static function detected_sources(): array {
		return array_keys( array_filter( self::COUNTRY_SOURCES, static fn( string $key ): bool => '' !== self::country_code( $key ) ) );
	}

	/**
	 * A valid country code from one server variable, or an empty string.
	 *
	 * @param string $key Key of $_SERVER.
	 */
	private static function country_code( string $key ): string {
		$code = isset( $_SERVER[ $key ] ) ? strtoupper( sanitize_text_field( wp_unslash( (string) $_SERVER[ $key ] ) ) ) : '';
		return preg_match( '/^[A-Z]{2}$/', $code ) && 'XX' !== $code ? $code : '';
	}

	/**
	 * What the checks read from the current request.
	 *
	 * @return array<string,mixed>
	 */
	public static function context(): array {
		$user = wp_get_current_user();
		return array(
			'logged_in' => is_user_logged_in(),
			'roles'     => (array) $user->roles,
			'mobile'    => wp_is_mobile(),
			'language'  => isset( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ) ) : '',
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by Path::sanitize_uri(), which keeps the URL as sent.
			'referrer'  => isset( $_SERVER['HTTP_REFERER'] ) ? Path::sanitize_uri( (string) wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '',
			'agent'     => isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '',
			// Only the names, sanitized like the name a cookie condition stores.
			'cookies'   => array_map( static fn( $name ): string => sanitize_text_field( (string) $name ), array_keys( $_COOKIE ) ),
			'not_found' => is_404(),
			'country'   => self::country(),
			// Site time: ISO weekday (1 = Monday) and minutes since midnight.
			'weekday'   => (int) wp_date( 'N' ),
			'minute'    => (int) wp_date( 'G' ) * 60 + (int) wp_date( 'i' ),
		);
	}

	/**
	 * Whether every condition passes.
	 *
	 * @param array<int,array<string,string>> $conditions Sanitized conditions.
	 * @param array<string,mixed>             $context    From context().
	 */
	public static function pass( array $conditions, array $context ): bool {
		foreach ( $conditions as $condition ) {
			if ( ! self::check( $condition, $context ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * One condition.
	 *
	 * @param array<string,string> $condition Condition.
	 * @param array<string,mixed>  $context   Request context.
	 */
	private static function check( array $condition, array $context ): bool {
		$value = $condition['value'];
		$not   = in_array( $condition['operator'], array( 'not', 'not_contains', 'not_exists' ), true );
		switch ( $condition['type'] ) {
			case 'login':
				return ( 'in' === $value ) === (bool) $context['logged_in'];
			case 'role':
				$result = in_array( $value, (array) $context['roles'], true );
				break;
			case 'device':
				return ( 'mobile' === $value ) === (bool) $context['mobile'];
			case 'language':
				// "de" matches "de-DE,de;q=0.9" and "en,de;q=0.5": any listed language counts.
				$result = (bool) preg_match( '/(^|,)\s*' . preg_quote( strtolower( $value ), '/' ) . '(-|;|,|$)/', (string) $context['language'] );
				break;
			case 'referrer':
			case 'agent':
				$result = '' !== $context[ $condition['type'] ] && false !== stripos( (string) $context[ $condition['type'] ], $value );
				break;
			case 'cookie':
				$result = in_array( $value, (array) $context['cookies'], true );
				break;
			case 'country':
				// Without a known country the condition does not apply, whichever the operator.
				if ( '' === (string) ( $context['country'] ?? '' ) ) {
					return false;
				}
				$result = in_array( $context['country'], explode( ',', $value ), true );
				break;
			case 'time':
				list( $from, $to ) = array_map(
					static fn( string $time ): int => (int) substr( $time, 0, 2 ) * 60 + (int) substr( $time, 3, 2 ),
					explode( '-', $value )
				);
				$now               = (int) ( $context['minute'] ?? 0 );
				$result            = $from < $to ? ( $now >= $from && $now < $to ) : ( $now >= $from || $now < $to );
				break;
			case 'weekday':
				$day    = (int) ( $context['weekday'] ?? 0 );
				$range  = array_map( 'intval', explode( '-', $value ) );
				$result = $day >= $range[0] && $day <= ( $range[1] ?? $range[0] );
				break;
			case 'not_found':
				return (bool) $context['not_found'];
			default:
				return false;
		}
		return $not ? ! $result : $result;
	}
}
