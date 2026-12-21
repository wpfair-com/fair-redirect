<?php
/**
 * Migration runner: order, stored version per step, nothing to do, lock, failing step.
 *
 * @package Wpfair\Redirect
 */

/**
 * Tests for wpfair_redirect_migrate().
 */
class Test_Schema extends WP_UnitTestCase {

	const OPTION = 'wpfair_redirect_test_db_version';

	/**
	 * Steps that ran, in order.
	 *
	 * @var int[]
	 */
	private array $ran = array();

	/**
	 * Migrations that record their version.
	 *
	 * @param int[] $versions Versions.
	 * @return array<int,callable():void>
	 */
	private function steps( array $versions ): array {
		$steps = array();
		foreach ( $versions as $version ) {
			$steps[ $version ] = function () use ( $version ): void {
				$this->ran[] = $version;
			};
		}
		return $steps;
	}

	public function test_the_list_names_every_table_once_with_the_site_prefix(): void {
		global $wpdb;
		$tables = wpfair_redirect_tables();
		$this->assertSame( array( 'redirects', 'errors', 'stats', 'pages', 'trace', 'rotation', 'breakdown', 'links' ), array_keys( $tables ) );
		$this->assertCount( count( $tables ), array_unique( $tables ) );
		foreach ( $tables as $table ) {
			$this->assertStringStartsWith( $wpdb->prefix . 'wpfair_redirect', $table );
		}
		// The stores read their names from the list instead of keeping their own.
		$this->assertSame( $tables['redirects'], Wpfair\Redirect\Redirect_Store::table() );
		$this->assertSame( $tables['errors'], Wpfair\Redirect\Error_Store::table() );
		$this->assertSame( $tables['links'], Wpfair\Redirect\Link_Scan::table() );
	}

	public function test_a_fresh_site_runs_every_step_in_order(): void {
		$this->assertSame( 3, wpfair_redirect_migrate( self::OPTION, $this->steps( array( 3, 1, 2 ) ) ) );
		$this->assertSame( array( 1, 2, 3 ), $this->ran );
		$this->assertSame( 3, (int) get_option( self::OPTION ) );
	}

	public function test_an_older_site_runs_only_the_missing_steps_and_only_once(): void {
		update_option( self::OPTION, 1 );
		wpfair_redirect_migrate( self::OPTION, $this->steps( array( 1, 2, 3 ) ) );
		wpfair_redirect_migrate( self::OPTION, $this->steps( array( 1, 2, 3 ) ) );
		$this->assertSame( array( 2, 3 ), $this->ran );
	}

	public function test_no_migrations_store_nothing(): void {
		$this->assertSame( 0, wpfair_redirect_migrate( self::OPTION, array() ) );
		$this->assertFalse( get_option( self::OPTION ) );
	}

	public function test_the_version_is_autoloaded_so_the_check_costs_no_query(): void {
		global $wpdb;
		wpfair_redirect_migrate( self::OPTION, $this->steps( array( 1 ) ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads the autoload flag.
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );
		$this->assertContains( $autoload, array( 'on', 'yes', 'auto-on' ) );
	}

	public function test_a_held_lock_skips_the_run_and_a_stale_one_is_taken_over(): void {
		add_option( self::OPTION . '_lock', time() . '|other', '', false );
		$this->assertSame( 0, wpfair_redirect_migrate( self::OPTION, $this->steps( array( 1 ) ) ) );
		$this->assertSame( array(), $this->ran );

		update_option( self::OPTION . '_lock', ( time() - HOUR_IN_SECONDS ) . '|dead', false );
		$this->assertSame( 1, wpfair_redirect_migrate( self::OPTION, $this->steps( array( 1 ) ) ) );
		$this->assertFalse( get_option( self::OPTION . '_lock' ) );
	}

	/**
	 * Runs $race once, right before the first query that matches $pattern, as if a second request got
	 * there first.
	 *
	 * @param string   $pattern Regular expression on the SQL.
	 * @param callable $race    The other request's write.
	 */
	private function race_before( string $pattern, callable $race ): void {
		$done = false;
		add_filter(
			'query',
			static function ( $query ) use ( $pattern, $race, &$done ) {
				if ( ! $done && preg_match( $pattern, $query ) ) {
					$done = true;
					$race();
				}
				return $query;
			}
		);
	}

	public function test_of_two_requests_that_find_no_lock_only_one_takes_it(): void {
		global $wpdb;
		$lock = self::OPTION . '_lock';
		$this->race_before(
			'/^INSERT IGNORE/',
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the competing request.
			static fn() => $wpdb->insert(
				$wpdb->options,
				array(
					'option_name'  => $lock,
					'option_value' => time() . '|other',
					'autoload'     => 'off',
				)
			)
		);
		$this->assertSame( '', wpfair_redirect_migration_lock( $lock ) );
		$this->assertStringEndsWith( '|other', get_option( $lock ) );
	}

	public function test_of_two_requests_that_see_the_same_stale_lock_only_one_takes_it(): void {
		global $wpdb;
		$lock = self::OPTION . '_lock';
		add_option( $lock, ( time() - HOUR_IN_SECONDS ) . '|dead', '', false );
		// The other request takes over between this one's read of the stale lock and its UPDATE.
		$this->race_before(
			'/^UPDATE .*option_value = /',
			static fn() => $wpdb->update( $wpdb->options, array( 'option_value' => time() . '|other' ), array( 'option_name' => $lock ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the competing request.
		);
		$this->assertSame( '', wpfair_redirect_migration_lock( $lock ) );
		wp_cache_delete( $lock, 'options' );
		$this->assertStringEndsWith( '|other', get_option( $lock ) );
	}

	public function test_a_run_another_request_finished_while_this_one_waited_for_the_lock_does_not_repeat(): void {
		global $wpdb;
		// This request read version 0 at its start; the other one stores version 2 before this one locks.
		$this->race_before(
			'/^INSERT IGNORE/',
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the competing request, past this request's cache.
			static fn() => $wpdb->insert(
				$wpdb->options,
				array(
					'option_name'  => self::OPTION,
					'option_value' => '2',
					'autoload'     => 'on',
				)
			)
		);
		$this->assertSame( 2, wpfair_redirect_migrate( self::OPTION, $this->steps( array( 1, 2 ) ) ) );
		$this->assertSame( array(), $this->ran );
	}

	public function test_a_failed_version_read_after_the_lock_runs_nothing_and_releases_the_lock(): void {
		global $wpdb;
		update_option( self::OPTION, 1 );
		add_filter( 'query', static fn( $query ) => str_starts_with( $query, 'SELECT option_value FROM' ) ? 'SELECT broken FROM nowhere' : $query );
		$suppress = $wpdb->suppress_errors( true );
		$this->assertSame( 1, wpfair_redirect_migrate( self::OPTION, $this->steps( array( 1, 2 ) ) ) );
		$wpdb->suppress_errors( $suppress );
		$this->assertSame( array(), $this->ran );
		$this->assertFalse( get_option( self::OPTION . '_lock' ) );
	}

	public function test_a_failing_step_after_a_gap_reports_its_own_version(): void {
		$steps    = $this->steps( array( 1 ) );
		$steps[3] = static function (): void {
			throw new RuntimeException( 'step 3 failed' );
		};
		$reported = 0;
		add_action(
			'wpfair_redirect_migration_failed',
			static function ( $option, $version ) use ( &$reported ): void {
				$reported = $version;
			},
			10,
			2
		);
		wpfair_redirect_migrate( self::OPTION, $steps );
		$this->assertSame( 3, $reported );
	}
	public function test_a_request_releases_only_its_own_lock(): void {
		$lock  = self::OPTION . '_lock';
		$token = wpfair_redirect_migration_lock( $lock );
		$this->assertNotSame( '', $token );
		wpfair_redirect_migration_unlock( $lock, 'not-the-token' );
		$this->assertSame( $token, get_option( $lock ) );
		wpfair_redirect_migration_unlock( $lock, $token );
		$this->assertFalse( get_option( $lock ) );
	}

	public function test_a_failing_step_keeps_the_versions_before_it_reports_and_releases_the_lock(): void {
		$steps    = $this->steps( array( 1, 3 ) );
		$steps[2] = static function (): void {
			throw new RuntimeException( 'step 2 failed' );
		};
		$reported = array();
		add_action(
			'wpfair_redirect_migration_failed',
			static function ( $option, $version, $error ) use ( &$reported ): void {
				$reported = array( $option, $version, $error->getMessage() );
			},
			10,
			3
		);
		$this->assertSame( 1, wpfair_redirect_migrate( self::OPTION, $steps ) );
		$this->assertSame( array( 1 ), $this->ran );
		$this->assertSame( array( self::OPTION, 2, 'step 2 failed' ), $reported );
		$this->assertSame( 1, (int) get_option( self::OPTION ) );
		$this->assertFalse( get_option( self::OPTION . '_lock' ) );
	}

	public function test_a_version_1_table_gets_the_columns_of_the_later_versions(): void {
		global $wpdb;
		$table = wpfair_redirect_tables()['redirects'];
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- turns the table back into version 1.
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN max_hits, DROP COLUMN fallback', $table ) );
		update_option( 'wpfair_redirect_db_version', 1 );
		wpfair_redirect_maybe_migrate();
		// ALTER TABLE committed the test transaction; commit the rest too, so the rollback at the end does not
		// bring back version 1 and the lock.
		$wpdb->query( 'COMMIT' );
		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) );
		// phpcs:enable
		$this->assertContains( 'max_hits', $columns );
		$this->assertContains( 'fallback', $columns );
		$this->assertSame( max( array_keys( wpfair_redirect_migrations() ) ), (int) get_option( 'wpfair_redirect_db_version' ) );
	}
}
