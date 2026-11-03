<?php
/**
 * Conditions of a redirect (#8): all must pass. They read only what the request already carries, so a
 * redirect with conditions costs no extra query.
 *
 * @package Fair\Redirect
 */

namespace Fair\Redirect;

defined( 'ABSPATH' ) || exit;

/**
 * Condition types, sanitizing and checks.
 */
class Conditions {

	/** At most this many conditions per redirect. */
	const MAX = 5;

	/**
	 * Types and the operators they allow. `value` is free text unless the type lists values.
	 *
	 * @return array<string,array{label: string, operators: string[], values?: array<string,string>}>
	 */
	public static function types(): array {
		$roles = array();
		foreach ( wp_roles()->get_names() as $role => $name ) {
			$roles[ $role ] = translate_user_role( $name );
		}
		return array(
			'login'     => array(
				'label'     => __( 'Login status', 'fair-redirect' ),
				'operators' => array( 'is' ),
				'values'    => array(
					'in'  => __( 'Logged in', 'fair-redirect' ),
					'out' => __( 'Logged out', 'fair-redirect' ),
				),
			),
			'role'      => array(
				'label'     => __( 'User role', 'fair-redirect' ),
				'operators' => array( 'is', 'not' ),
				'values'    => $roles,
			),
			'device'    => array(
				'label'     => __( 'Device', 'fair-redirect' ),
				'operators' => array( 'is' ),
				'values'    => array(
					'mobile'  => __( 'Mobile', 'fair-redirect' ),
					'desktop' => __( 'Desktop', 'fair-redirect' ),
				),
			),
			'language'  => array(
				'label'     => __( 'Browser language', 'fair-redirect' ),
				'operators' => array( 'is', 'not' ),
			),
			'referrer'  => array(
				'label'     => __( 'Referrer', 'fair-redirect' ),
				'operators' => array( 'contains', 'not_contains' ),
			),
			'cookie'    => array(
				'label'     => __( 'Cookie', 'fair-redirect' ),
				'operators' => array( 'exists', 'not_exists' ),
			),
			'agent'     => array(
				'label'     => __( 'User agent', 'fair-redirect' ),
				'operators' => array( 'contains', 'not_contains' ),
			),
			'not_found' => array(
				'label'     => __( 'Only when the page does not exist', 'fair-redirect' ),
				'operators' => array( 'is' ),
				'values'    => array( 'yes' => __( 'Yes', 'fair-redirect' ) ),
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
			$value    = sanitize_text_field( (string) ( $condition['value'] ?? '' ) );
			if ( isset( $type['values'] ) && ! isset( $type['values'][ $value ] ) ) {
				$value = (string) array_key_first( $type['values'] );
			}
			if ( '' === $value ) {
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
	 * What the checks read from the current request.
	 *
	 * @return array<string,mixed>
	 */
	public static function context(): array {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only compared, never stored or printed.
		$user = wp_get_current_user();
		return array(
			'logged_in' => is_user_logged_in(),
			'roles'     => (array) $user->roles,
			'mobile'    => wp_is_mobile(),
			'language'  => isset( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ? strtolower( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ) : '',
			'referrer'  => isset( $_SERVER['HTTP_REFERER'] ) ? wp_unslash( $_SERVER['HTTP_REFERER'] ) : '',
			'agent'     => isset( $_SERVER['HTTP_USER_AGENT'] ) ? wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) : '',
			'cookies'   => array_keys( $_COOKIE ),
			'not_found' => is_404(),
		);
		// phpcs:enable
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
			case 'not_found':
				return (bool) $context['not_found'];
			default:
				return false;
		}
		return $not ? ! $result : $result;
	}

	/**
	 * Whether a redirect waits for WordPress to decide the request is a 404.
	 *
	 * @param array<int,array<string,string>> $conditions Conditions.
	 */
	public static function needs_404( array $conditions ): bool {
		return in_array( 'not_found', array_column( $conditions, 'type' ), true );
	}
}
