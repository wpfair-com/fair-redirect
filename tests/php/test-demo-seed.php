<?php
/**
 * Demo data seed (bin/demo-seed.php, boilerplate #153): the same records on every run, every tab filled,
 * local sites only, no inserts after a failed reset.
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Error_Store;
use Wpfair\Redirect\Link_Scan;
use Wpfair\Redirect\Redirect_Store;

require_once __DIR__ . '/wp-cli-stub.php';

/**
 * Tests for the demo data seed.
 */
class Test_Demo_Seed extends WP_UnitTestCase {

	const NOT_STORED = 'wpfair_redirect_not_stored';

	/**
	 * Options the seed writes, as they were before the test.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	/**
	 * Posts and pages that existed before the test.
	 *
	 * @var int[]
	 */
	private array $posts = array();

	public function set_up(): void {
		parent::set_up();
		foreach ( array( 'blogname', 'permalink_structure', 'rewrite_rules', 'wpfair_redirect_settings', 'wpfair_redirect_patterns', 'wpfair_redirect_onboarding', '301_redirects', '301_redirects_wildcard', Link_Scan::STATE ) as $name ) {
			// A sentinel, not false: a registered setting answers get_option() with its defaults.
			$this->options[ $name ] = get_option( $name, self::NOT_STORED );
		}
		$this->posts = $this->post_ids();
		WP_CLI::$out = array();
	}

	/**
	 * The seed's TRUNCATE commits what ran before it, so the rollback of the test cannot undo a first run:
	 * options and posts are put back by hand, and the TRUNCATE at the end commits that too.
	 */
	public function tear_down(): void {
		global $wpdb;
		foreach ( $this->options as $name => $value ) {
			self::NOT_STORED === $value ? delete_option( $name ) : update_option( $name, $value );
		}
		delete_transient( 'wpfair_redirect_health' );
		foreach ( array_diff( $this->post_ids(), $this->posts ) as $id ) {
			wp_delete_post( $id, true );
		}
		foreach ( wpfair_redirect_tables() as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- test cleanup, commits the restore above.
			$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $table ) );
		}
		parent::tear_down();
	}

	/**
	 * IDs of every post and page, any status.
	 *
	 * @return int[]
	 */
	private function post_ids(): array {
		return array_map(
			'intval',
			get_posts(
				array(
					'post_type'      => array( 'post', 'page' ),
					'post_status'    => 'any',
					'posts_per_page' => -1,
					'fields'         => 'ids',
				)
			)
		);
	}

	/**
	 * Runs the seed as `wp eval-file` would, in its own scope.
	 *
	 * @param string|null $environment Environment the seed sees; null leaves it to wp_get_environment_type().
	 */
	private function seed( ?string $environment ): void {
		$wpfair_redirect_environment = $environment; // Read by the seed.
		include dirname( __DIR__, 2 ) . '/bin/demo-seed.php';
	}

	/**
	 * What the tabs show: redirects and short links by ID, 404 entries with their status, broken links.
	 *
	 * @return array<string,mixed>
	 */
	private function state(): array {
		return array(
			'redirects' => array_column( Redirect_Store::query(), 'source', 'id' ),
			'errors'    => array_column( Error_Store::query( array( 'orderby' => 'url' ) ), 'status', 'url' ),
			'links'     => array_column( Link_Scan::problems(), 'ignored', 'url' ),
		);
	}

	public function test_two_runs_leave_the_same_records_in_every_tab(): void {
		Redirect_Store::insert(
			array(
				'source' => '/left-over',
				'target' => '/',
			)
		);

		$this->seed( 'local' );
		$first = $this->state();
		$this->seed( 'local' );

		$this->assertSame( $first, $this->state() );
		$this->assertSame( 1, min( array_keys( $first['redirects'] ) ), 'TRUNCATE resets the IDs.' );
		$this->assertNotContains( '/left-over', $first['redirects'] );
		$kinds = array_count_values( array_column( Redirect_Store::query(), 'kind' ) );
		$this->assertGreaterThanOrEqual( 5, $kinds['redirect'] );
		$this->assertGreaterThanOrEqual( 5, $kinds['short'] );
		$this->assertContains( false, array_column( Redirect_Store::query(), 'enabled' ), 'One redirect is switched off.' );
		$this->assertEqualsCanonicalizing( array( 'fixed', 'ignored', 'open' ), array_values( array_unique( $first['errors'] ) ) );
		$this->assertSame( 5, Link_Scan::open_count(), 'Two internal links, an image and two external links are broken; the ignored one does not count.' );
		$this->assertCount( 7, $first['links'], 'The broken, the redirected and the ignored links, not the working one.' );
		$texts = array_column( Link_Scan::problems(), null, 'url' );
		$this->assertSame( 'AeroPress guide', $texts[ home_url( '/brewing-guides/aeropress' ) ]['text'] );
		$image = $texts[ home_url( '/wp-content/uploads/2023/05/roastery-team.jpg' ) ];
		$this->assertSame( array( 'image', 'Our team at the roastery' ), array( $image['kind'], $image['text'] ) );
		$field = $texts[ home_url( '/wholesale/price-list.pdf' ) ];
		$this->assertSame( array( 'cta', 'Download the wholesale price list' ), array( $field['place'], $field['text'] ) );
		$this->assertSame( 'done', Link_Scan::state()['phase'] );
		$this->assertSame( array( 'pending' => true ), get_option( 'wpfair_redirect_onboarding' ), 'The import notice shows on the next visit of the Plugins screen.' );
		$this->assertStringStartsWith( 'Success: Demo data replaced: ', end( WP_CLI::$out ) );
	}

	public function test_refuses_on_a_site_that_is_not_local(): void {
		// The test suite runs without WP_ENVIRONMENT_TYPE, so WordPress reports `production`.
		$this->assertNotSame( 'local', wp_get_environment_type() );
		$id = Redirect_Store::insert(
			array(
				'source' => '/kept',
				'target' => '/',
			)
		);

		try {
			$this->seed( null );
			$this->fail( 'The seed must stop outside a local site.' );
		} catch ( RuntimeException $error ) {
			$this->assertStringContainsString( 'only on a local site', $error->getMessage() );
		}
		$this->assertSame( array( $id => '/kept' ), array_column( Redirect_Store::query(), 'source', 'id' ) );
	}

	public function test_failed_reset_adds_no_rows(): void {
		global $wpdb;
		$id = Redirect_Store::insert(
			array(
				'source' => '/kept',
				'target' => '/',
			)
		);
		// TRUNCATE fails, as on a table the database user may not empty; inserts still work.
		$break = static fn( $query ) => str_starts_with( $query, 'TRUNCATE' ) ? 'TRUNCATE TABLE wpfair_redirect_missing_table' : $query;
		add_filter( 'query', $break );
		$wpdb->suppress_errors( true );

		try {
			$this->seed( 'local' );
			$this->fail( 'A failed reset must stop the seed.' );
		} catch ( RuntimeException $error ) {
			$this->assertStringContainsString( 'nothing was added', $error->getMessage() );
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( false );
		}
		$this->assertSame( array( $id => '/kept' ), array_column( Redirect_Store::query(), 'source', 'id' ) );
	}
}
