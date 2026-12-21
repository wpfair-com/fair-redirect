<?php
/**
 * Bundled translations (#244): WordPress loads them just in time through `lang_dir_for_domain` when no
 * language pack has the locale; a language pack still wins.
 *
 * @package Wpfair\Redirect
 */

/**
 * Tests for wpfair_redirect_lang_dir().
 */
class Test_Bundled_Translations extends WP_UnitTestCase {

	/**
	 * Temporary folder with one bundled translation.
	 *
	 * @var string
	 */
	private string $dir = '';

	public function set_up(): void {
		parent::set_up();
		$this->dir = trailingslashit( get_temp_dir() ) . 'wpfair-redirect-l10n-' . wp_generate_password( 8, false ) . '/';
		wp_mkdir_p( $this->dir );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		file_put_contents( $this->dir . 'wpfair-redirect-de_DE.l10n.php', "<?php\nreturn array( 'messages' => array( 'Plugin translation test' => 'Test der Plugin-Übersetzung' ) );\n" );
	}

	public function tear_down(): void {
		wp_delete_file( $this->dir . 'wpfair-redirect-de_DE.l10n.php' );
		rmdir( $this->dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- test fixture.
		// Reloadable, and the controller back on the test's locale, so later tests load as before.
		unload_textdomain( 'wpfair-redirect', true );
		$controller = WP_Translation_Controller::get_instance();
		$controller->unload_textdomain( 'wpfair-redirect', 'de_DE' );
		$controller->set_locale( determine_locale() );
		parent::tear_down();
	}

	public function test_it_is_hooked_and_leaves_language_packs_and_other_domains_alone(): void {
		$this->assertSame( 10, has_filter( 'lang_dir_for_domain', 'wpfair_redirect_lang_dir' ) );
		$this->assertSame( '/packs/', wpfair_redirect_lang_dir( '/packs/', 'wpfair-redirect', 'de_DE', $this->dir ) );
		$this->assertFalse( wpfair_redirect_lang_dir( false, 'other', 'de_DE', $this->dir ) );
		$this->assertSame( $this->dir, wpfair_redirect_lang_dir( false, 'wpfair-redirect', 'de_DE', $this->dir ) );
	}

	public function test_wordpress_loads_the_bundled_translation_just_in_time(): void {
		$dir      = $this->dir;
		$bundled  = static fn( $path, string $domain, string $locale ) => wpfair_redirect_lang_dir( $path, $domain, $locale, $dir );
		$german   = static fn(): string => 'de_DE';
		$registry = $GLOBALS['wp_textdomain_registry'];
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a fresh registry, so nothing cached decides.
		$GLOBALS['wp_textdomain_registry'] = new WP_Textdomain_Registry();
		add_filter( 'lang_dir_for_domain', $bundled, 9, 3 );
		add_filter( 'determine_locale', $german );
		unload_textdomain( 'wpfair-redirect', true );

		$translated = __( 'Plugin translation test', 'wpfair-redirect' ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- test string, not in the POT.

		remove_filter( 'lang_dir_for_domain', $bundled, 9 );
		remove_filter( 'determine_locale', $german );
		$GLOBALS['wp_textdomain_registry'] = $registry; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored.
		$this->assertSame( 'Test der Plugin-Übersetzung', $translated );
	}

	public function test_a_lookup_before_the_plugin_loaded_is_tried_again(): void {
		global $l10n;
		// What get_translations_for_domain() leaves after a lookup without translations.
		$l10n['wpfair-redirect'] = new NOOP_Translations(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the state under test.
		wpfair_redirect_retry_translations();
		$this->assertSame( 1, has_action( 'init', 'wpfair_redirect_retry_translations' ), 'Again once the user\'s locale is known.' );
		$this->assertArrayNotHasKey( 'wpfair-redirect', $l10n );
		$this->assertArrayNotHasKey( 'wpfair-redirect', (array) $GLOBALS['l10n_unloaded'], 'Still loadable just in time.' );
	}

	public function test_translations_loaded_for_the_locale_stay(): void {
		$german   = static fn(): string => 'de_DE';
		$registry = $GLOBALS['wp_textdomain_registry'];
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a fresh registry, so the fixture path does not outlive the test.
		$GLOBALS['wp_textdomain_registry'] = new WP_Textdomain_Registry();
		add_filter( 'determine_locale', $german );
		load_textdomain( 'wpfair-redirect', $this->dir . 'wpfair-redirect-de_DE.l10n.php', 'de_DE' );
		wpfair_redirect_retry_translations();
		$translated = __( 'Plugin translation test', 'wpfair-redirect' ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- test string, not in the POT.
		remove_filter( 'determine_locale', $german );
		$GLOBALS['wp_textdomain_registry'] = $registry; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored.
		$this->assertSame( 'Test der Plugin-Übersetzung', $translated, 'A file loaded on purpose stays.' );
	}

	public function test_translations_another_plugin_supplied_stay(): void {
		global $l10n;
		$mo = new MO();
		$mo->add_entry(
			new Translation_Entry(
				array(
					'singular'     => 'Plugin translation test',
					'translations' => array( 'Test der Plugin-Übersetzung' ),
				)
			)
		);
		$l10n['wpfair-redirect'] = $mo; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- what an override_load_textdomain filter leaves.
		wpfair_redirect_retry_translations();
		$this->assertSame( $mo, $l10n['wpfair-redirect'] ?? null );
	}

	public function test_a_translation_override_works_without_a_bundled_file(): void {
		$swedish  = static fn(): string => 'sv_SE';
		$override = static function ( $done, $domain ) {
			if ( 'wpfair-redirect' !== $domain ) {
				return $done;
			}
			$mo = new MO();
			$mo->add_entry(
				new Translation_Entry(
					array(
						'singular'     => 'Plugin translation test',
						'translations' => array( 'Test av pluginöversättning' ),
					)
				)
			);
			$GLOBALS['l10n'][ $domain ] = $mo; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- what a translation plugin does.
			return true;
		};
		$registry = $GLOBALS['wp_textdomain_registry'];
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a fresh registry, so nothing cached decides.
		$GLOBALS['wp_textdomain_registry'] = new WP_Textdomain_Registry();
		add_filter( 'determine_locale', $swedish );
		add_filter( 'override_load_textdomain', $override, 10, 2 );
		unload_textdomain( 'wpfair-redirect', true );

		$translated = __( 'Plugin translation test', 'wpfair-redirect' ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- test string, not in the POT.

		remove_filter( 'override_load_textdomain', $override );
		remove_filter( 'determine_locale', $swedish );
		$GLOBALS['wp_textdomain_registry'] = $registry; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored.
		$this->assertSame( 'Test av pluginöversättning', $translated );
	}
}
