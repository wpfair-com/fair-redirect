<?php
/**
 * WP-CLI for the 404 log and the broken links (boilerplate #152, core.md): list, get, ignore, open, delete
 * and clear entries; list, ignore, open, recheck and scan links. HTTP is answered with 200; nothing leaves
 * the test.
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\CLI;
use Wpfair\Redirect\Error_Store;
use Wpfair\Redirect\Link_Scan;
use Wpfair\Redirect\Redirect_Store;

require_once __DIR__ . '/wp-cli-stub.php';
require_once dirname( __DIR__, 2 ) . '/src/class-cli.php';

/**
 * Tests for the subcommands `404` and `broken-links` of src/class-cli.php.
 */
class Test_CLI extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		add_filter( 'pre_http_request', array( $this, 'ok' ) );
		delete_option( Link_Scan::STATE );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		WP_CLI::$out = array();
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'ok' ) );
		parent::tear_down();
	}

	/**
	 * Every HTTP request answers 200.
	 *
	 * @return array<string,mixed>
	 */
	public function ok(): array {
		return array(
			'headers'  => new WpOrg\Requests\Utility\CaseInsensitiveDictionary( array() ),
			'body'     => '',
			'response' => array(
				'code'    => 200,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * The last output line.
	 */
	private function last(): string {
		return (string) end( WP_CLI::$out );
	}

	/**
	 * The message a command stopped with, or '' when it ran through.
	 *
	 * @param callable $run Command.
	 */
	private function error_of( callable $run ): string {
		try {
			$run();
		} catch ( RuntimeException $e ) {
			return $e->getMessage();
		}
		return '';
	}

	public function test_404_entries_are_listed_shown_ignored_opened_and_deleted(): void {
		Error_Store::record( '/first' );
		Error_Store::record( '/second' );
		$ids = array_column( Error_Store::query( array() ), 'id', 'url' );
		$one = (string) $ids['/first'];
		$cli = new CLI();

		$cli->errors( array( 'list' ), array( 'format' => 'count' ) );
		$this->assertSame( '2', $this->last() );
		$cli->errors( array( 'get', $one ), array( 'format' => 'json' ) );
		$this->assertStringContainsString( '"url":"\/first"', $this->last() );

		$cli->errors( array( 'ignore', $one ), array() );
		$this->assertSame( 'Success: Changed 1 entries.', $this->last() );
		$this->assertSame( 'ignored', Error_Store::get( (int) $one )['status'] );
		$cli->errors(
			array( 'list' ),
			array(
				'status' => 'ignored',
				'format' => 'ids',
			)
		);
		$this->assertSame( $one, $this->last() );
		$cli->errors( array( 'open', $one ), array() );
		$this->assertSame( 'open', Error_Store::get( (int) $one )['status'] );

		$cli->errors( array( 'delete', $one ), array() );
		$this->assertSame( 'Success: Deleted 1 entries.', $this->last() );
		$this->assertNull( Error_Store::get( (int) $one ) );
		$this->assertStringContainsString( 'does not exist', $this->error_of( fn() => $cli->errors( array( 'get', $one ), array() ) ) );
	}

	public function test_404_refuses_a_missing_id_and_an_unknown_action(): void {
		$cli = new CLI();
		$this->assertSame( 'Name at least one ID.', $this->error_of( fn() => $cli->errors( array( 'delete' ), array() ) ) );
		$this->assertStringStartsWith( 'Unknown action.', $this->error_of( fn() => $cli->errors( array( 'purge' ), array() ) ) );
	}

	public function test_broken_links_are_scanned_listed_ignored_and_opened(): void {
		Redirect_Store::insert(
			array(
				'source'      => '/removed',
				'status_code' => 410,
				'target_type' => 'none',
			)
		);
		self::factory()->post->create( array( 'post_content' => '<a href="' . home_url( '/removed' ) . '">Gone</a>' ) );
		$cli = new CLI();

		$cli->broken_links( array( 'scan' ), array() );
		$this->assertSame( 'Success: Scan finished: 1 open broken links.', $this->last() );
		$this->assertFalse( Link_Scan::running() );

		$cli->broken_links( array( 'list' ), array( 'format' => 'json' ) );
		$this->assertStringContainsString( '\/removed', $this->last() );
		$this->assertStringContainsString( '"status":"410"', $this->last() );
		$cli->broken_links( array( 'list' ), array( 'format' => 'ids' ) );
		$id = $this->last();

		$cli->broken_links( array( 'ignore', $id ), array() );
		$this->assertSame( 'Success: Changed 1 links.', $this->last() );
		$this->assertSame( 0, Link_Scan::open_count() );
		$cli->broken_links( array( 'open', $id ), array() );
		$this->assertSame( 1, Link_Scan::open_count() );

		$cli->broken_links( array( 'recheck', $id ), array() );
		$this->assertSame( 'Success: Checked 1 URLs.', $this->last() );
		$this->assertStringStartsWith( 'Unknown action.', $this->error_of( fn() => $cli->broken_links( array( 'fix' ), array() ) ) );
	}

	public function test_recheck_and_scan_stop_with_an_error_while_another_request_holds_the_check(): void {
		Redirect_Store::insert(
			array(
				'source'      => '/removed',
				'status_code' => 410,
				'target_type' => 'none',
			)
		);
		self::factory()->post->create( array( 'post_content' => '<a href="' . home_url( '/removed' ) . '">Gone</a>' ) );
		$cli = new CLI();
		$cli->broken_links( array( 'scan' ), array() );
		$cli->broken_links( array( 'list' ), array( 'format' => 'ids' ) );
		$id = $this->last();
		// Checked long ago, so the next scan has the URL to check again (a scan only checks URLs older than its start).
		global $wpdb;
		$wpdb->update( Link_Scan::table(), array( 'checked' => '2000-01-01 00:00:00' ), array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test setup.

		// Another request (the tab, the weekly run) checks links right now.
		$lock        = wpfair_redirect_migration_lock( Link_Scan::LOCK );
		CLI::$pause  = 0;
		WP_CLI::$out = array();
		$recheck     = $this->error_of( fn() => $cli->broken_links( array( 'recheck', $id ), array() ) );
		$scan        = $this->error_of( fn() => $cli->broken_links( array( 'scan' ), array() ) );
		CLI::$pause  = 5;
		wpfair_redirect_migration_unlock( Link_Scan::LOCK, $lock );

		// No success while links stay unchecked; the error names them.
		$this->assertSame( "Checked 0 URLs; links not checked: $id. Another request is checking links; run the command again in a few minutes.", $recheck );
		$this->assertStringStartsWith( 'Scan not finished: ', $scan );
		$this->assertStringContainsString( ' 0 checked, 1 URLs left. Another request is checking links', $scan );
		$this->assertNotContains( 'Success: Checked 0 URLs.', WP_CLI::$out );
		// The scan logs progress only, not the same line for every round it waited.
		$this->assertSame( array_unique( WP_CLI::$out ), WP_CLI::$out );

		$cli->broken_links( array( 'recheck', $id ), array() );
		$this->assertSame( 'Success: Checked 1 URLs.', $this->last() );
	}

	public function test_both_subcommands_need_the_capability(): void {
		wp_set_current_user( 0 );
		$cli = new CLI();
		$this->assertStringContainsString( '--user=admin', $this->error_of( fn() => $cli->errors( array( 'list' ), array() ) ) );
		$this->assertStringContainsString( '--user=admin', $this->error_of( fn() => $cli->broken_links( array( 'list' ), array() ) ) );
		$this->assertSame( array(), WP_CLI::$out );
	}
}
