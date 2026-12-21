<?php
/**
 * Import offer after activation (#38). On the Plugins screen only, for users who may manage redirects:
 * if another plugin's redirects are found, one notice says which and how many, with one action that
 * imports them; checking first is a link, and closing it with the X hides it for good (#223). Nothing found, no notice. The detection runs once, on the first visit of the Plugins
 * screen after activation, and is stored, so no other admin page pays for it (guideline 11).
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect;

use Wpfair\Redirect\Import\Importer;

defined( 'ABSPATH' ) || exit;

/**
 * Onboarding notice.
 */
class Onboarding {

	const OPTION = 'wpfair_redirect_onboarding';

	/**
	 * Registers the hooks.
	 */
	public static function init(): void {
		add_action( 'load-plugins.php', array( self::class, 'detect' ) );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		add_action( 'admin_post_wpfair_redirect_onboarding', array( self::class, 'handle' ) );
	}

	/**
	 * Called on activation: the next visit of the Plugins screen detects other plugins' redirects.
	 */
	public static function activated(): void {
		$state = get_option( self::OPTION, array() );
		if ( ! empty( $state['done'] ) ) {
			return;
		}
		update_option( self::OPTION, array( 'pending' => true ), false );
	}

	/**
	 * The stored state.
	 *
	 * @return array{pending?: bool, done?: bool, sources?: array<int,array<string,mixed>>}
	 */
	public static function state(): array {
		$state = get_option( self::OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Runs the detection once after activation.
	 */
	public static function detect(): void {
		$state = self::state();
		if ( empty( $state['pending'] ) || ! current_user_can( 'wpfair_redirect_manage' ) ) {
			return;
		}
		$sources = array_values( array_filter( Importer::detect(), static fn( $source ) => $source['redirects'] > 0 && 0 === $source['imported'] ) );
		update_option(
			self::OPTION,
			array(
				'sources' => $sources,
				'done'    => ! $sources,
			),
			false
		);
	}

	/**
	 * The notice on the Plugins screen.
	 */
	public static function notice(): void {
		$screen = get_current_screen();
		if ( ! $screen || 'plugins' !== $screen->id || ! current_user_can( 'wpfair_redirect_manage' ) ) {
			return;
		}
		$result = get_transient( 'wpfair_redirect_onboarding_result_' . get_current_user_id() );
		if ( is_array( $result ) ) {
			delete_transient( 'wpfair_redirect_onboarding_result_' . get_current_user_id() );
			echo wp_kses_post( self::result_markup( $result ) );
			return;
		}
		$state = self::state();
		if ( ! empty( $state['done'] ) || empty( $state['sources'] ) ) {
			return;
		}
		echo wp_kses(
			self::markup( $state['sources'] ),
			array(
				'div'    => array( 'class' => true ),
				'p'      => array(),
				'strong' => array(),
				'span'   => array( 'class' => true ),
				'ul'     => array( 'class' => true ),
				'li'     => array(),
				'form'   => array(
					'method' => true,
					'action' => true,
				),
				'input'  => array(
					'type'  => true,
					'name'  => true,
					'value' => true,
					'id'    => true,
				),
				'button' => array(
					'type'  => true,
					'class' => true,
					'name'  => true,
					'value' => true,
				),
				'a'      => array(
					'class' => true,
					'href'  => true,
				),
			)
		);
	}

	/**
	 * Markup of the notice.
	 *
	 * @param array<int,array<string,mixed>> $sources Detected sources.
	 */
	public static function markup( array $sources ): string {
		$items = '';
		$drops = array();
		foreach ( $sources as $source ) {
			$items .= '<li>' . esc_html(
				sprintf(
					/* translators: 1: plugin name, 2: number of redirects */
					_n( '%1$s: %2$s redirect', '%1$s: %2$s redirects', (int) $source['redirects'], 'wpfair-redirect' ),
					$source['label'],
					number_format_i18n( (int) $source['redirects'] )
				)
			) . '</li>';
			if ( ! empty( $source['drops_data'] ) ) {
				$drops[] = $source['label'];
			}
		}
		$url  = admin_url( 'admin-post.php' );
		$html = '<div class="notice notice-info is-dismissible"><form method="post" action="' . esc_url( $url ) . '">'
			. '<input type="hidden" name="action" value="wpfair_redirect_onboarding" />'
			. wp_nonce_field( 'wpfair_redirect_onboarding', '_wpnonce', true, false )
			. '<p><strong>' . esc_html__( 'wpfair Redirect found redirects of another plugin.', 'wpfair-redirect' ) . '</strong> '
			. esc_html__( 'Import them here; the other plugin keeps its data, so you can compare first. Redirects that already exist are skipped.', 'wpfair-redirect' ) . '</p>'
			. '<ul class="ul-disc">' . $items . '</ul>';
		if ( $drops ) {
			$html .= '<p>' . esc_html(
				sprintf(
					/* translators: %s: plugin names */
					__( '%s deletes its data when it is deleted. Import before you delete it.', 'wpfair-redirect' ),
					implode( ', ', $drops )
				)
			) . '</p>';
		}
		// One action (design.md, #223): checking first is a link, and the X closes the notice for good. The X
		// is a submit button with WordPress's own class, so it works without JavaScript and common.js adds no
		// second one.
		$html .= '<p><button type="submit" class="button button-primary" name="do" value="import">' . esc_html__( 'Import redirects', 'wpfair-redirect' ) . '</button></p>'
			. '<p>' . sprintf(
				/* translators: %s: link "Import from plugins" */
				esc_html__( 'To check each redirect first, open %s on the Tools tab.', 'wpfair-redirect' ),
				'<a href="' . esc_url( admin_url( 'admin.php?page=wpfair-redirect-wp-admin&tab=tools#import-from-plugins' ) ) . '">' . esc_html__( 'Import from plugins', 'wpfair-redirect' ) . '</a>'
			) . ' ' . esc_html__( 'Once closed, this notice does not come back.', 'wpfair-redirect' ) . '</p>'
			. '<button type="submit" class="notice-dismiss" name="do" value="dismiss"><span class="screen-reader-text">' . esc_html__( 'Close this notice for good', 'wpfair-redirect' ) . '</span></button>'
			. '</form></div>';
		return $html;
	}

	/**
	 * Notice after the import: what came in, what was already there, and every reason something was
	 * left out, so nobody deletes the old plugin without knowing.
	 *
	 * @param array<string,mixed> $result Totals of import().
	 */
	public static function result_markup( array $result ): string {
		$skipped = (int) ( $result['skipped'] ?? 0 );
		$created = (int) ( $result['created'] ?? 0 );
		$exists  = (int) ( $result['exists'] ?? 0 );
		// One sentence each, so every count gets its plural form (#223).
		$text = sprintf(
			/* translators: %s: number of redirects */
			_n( 'wpfair Redirect imported %s redirect.', 'wpfair Redirect imported %s redirects.', $created, 'wpfair-redirect' ),
			number_format_i18n( $created )
		);
		if ( $exists ) {
			$text .= ' ' . sprintf(
				/* translators: %s: number of redirects */
				_n( '%s redirect already existed and was skipped.', '%s redirects already existed and were skipped.', $exists, 'wpfair-redirect' ),
				number_format_i18n( $exists )
			);
		}
		$text .= ' ' . __( 'The other plugin\'s data was not changed.', 'wpfair-redirect' );
		$html  = '<div class="notice notice-' . ( $skipped ? 'warning' : 'success' ) . ' is-dismissible"><p>' . esc_html( $text ) . '</p>';
		if ( $skipped ) {
			$html .= '<p>' . esc_html(
				sprintf(
					/* translators: %s: number of redirects */
					_n( '%s redirect was not imported. Check it before you delete the other plugin:', '%s redirects were not imported. Check them before you delete the other plugin:', $skipped, 'wpfair-redirect' ),
					number_format_i18n( $skipped )
				)
			) . '</p><ul class="ul-disc">';
			foreach ( (array) $result['reasons'] as $reason => $count ) {
				$html .= '<li>' . esc_html( number_format_i18n( (int) $count ) . ' × ' . $reason ) . '</li>';
			}
			$html .= '</ul><p><a href="' . esc_url( admin_url( 'admin.php?page=wpfair-redirect-wp-admin&tab=tools#import-from-plugins' ) ) . '">' . esc_html__( 'Open the import to see each one', 'wpfair-redirect' ) . '</a></p>';
		}
		return $html . '</div>';
	}

	/**
	 * Import or dismiss from the notice.
	 */
	public static function handle(): void {
		check_admin_referer( 'wpfair_redirect_onboarding' );
		if ( ! current_user_can( 'wpfair_redirect_manage' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage redirects.', 'wpfair-redirect' ), 403 );
		}
		$action = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		if ( 'import' === $action ) {
			set_transient( 'wpfair_redirect_onboarding_result_' . get_current_user_id(), self::import(), MINUTE_IN_SECONDS * 5 );
		}
		update_option( self::OPTION, array( 'done' => true ), false );
		wp_safe_redirect( admin_url( 'plugins.php' ) );
		exit;
	}

	/**
	 * Imports every detected source.
	 *
	 * @return array{created: int, exists: int, skipped: int, reasons: array<string,int>}
	 */
	public static function import(): array {
		$totals = array(
			'created' => 0,
			'exists'  => 0,
			'skipped' => 0,
			'reasons' => array(),
		);
		foreach ( self::state()['sources'] ?? array() as $found ) {
			$source = Importer::source( (string) $found['id'] );
			if ( ! $source ) {
				continue;
			}
			$result = Importer::run_all( $source );
			foreach ( array( 'created', 'exists', 'skipped' ) as $key ) {
				$totals[ $key ] += $result[ $key ];
			}
			foreach ( $result['reasons'] as $reason => $count ) {
				$totals['reasons'][ $reason ] = ( $totals['reasons'][ $reason ] ?? 0 ) + $count;
			}
		}
		return $totals;
	}
}
