<?php
/**
 * Rotation of short links (#64): several targets, chosen by weight or in turn, hits per target.
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Import\Exporter;
use Wpfair\Redirect\Import\Importer;
use Wpfair\Redirect\Redirect_Store;
use Wpfair\Redirect\Redirector;
use Wpfair\Redirect\Rotation;

/**
 * Tests for src/class-rotation.php and its use in the Redirector.
 */
class Test_Rotation extends WP_UnitTestCase {

	/**
	 * Locations sent by Redirector::handle().
	 *
	 * @var string[]
	 */
	private array $sent = array();

	public function set_up(): void {
		parent::set_up();
		$this->sent = array();
		add_filter( 'wpfair_redirect_exit', '__return_false' );
		add_filter(
			'wp_redirect',
			function ( $location ) {
				$this->sent[] = $location;
				return false;
			}
		);
		Redirect_Store::rebuild();
	}

	/**
	 * A rotating short link.
	 *
	 * @param array<string,mixed> $rotation Rotation.
	 * @param array<string,mixed> $extra    More fields.
	 */
	private function link( array $rotation, array $extra = array() ): int {
		$id = Redirect_Store::insert(
			$extra + array(
				'kind'     => 'short',
				'source'   => 'deal',
				'target'   => 'https://a.example/',
				'rotation' => $rotation,
			)
		);
		$this->assertIsInt( $id, is_wp_error( $id ) ? $id->get_error_message() : '' );
		return $id;
	}

	/**
	 * Requests a path like a visitor.
	 *
	 * @param string $uri Request URI.
	 */
	private function visit( string $uri ): void {
		$this->go_to( $uri );
		$_SERVER['REQUEST_URI']    = $uri;
		$_SERVER['REQUEST_METHOD'] = 'GET';
		Redirector::handle();
	}

	public function test_the_stored_form_is_clean_and_wrong_input_is_refused(): void {
		$this->assertNull( Rotation::sanitize( array( 'targets' => array() ) ) );
		$this->assertSame(
			array(
				'mode'    => 'random',
				'weight'  => 1000,
				'targets' => array(
					array(
						'url'    => 'https://b.example/',
						'weight' => 1,
					),
				),
			),
			Rotation::sanitize(
				array(
					'mode'    => 'other',
					'weight'  => 5000,
					'targets' => array(
						array(
							'url'    => ' https://b.example/ ',
							'weight' => -3,
						),
					),
				)
			)
		);
		$this->assertCount( Rotation::MAX_TARGETS, Rotation::sanitize( array( 'targets' => array_fill( 0, 20, array( 'url' => 'https://c.example/' ) ) ) )['targets'] );
		$redirect = Redirect_Store::insert(
			array(
				'source'   => '/plain',
				'target'   => '/x',
				'rotation' => array( 'targets' => array( array( 'url' => 'https://b.example/' ) ) ),
			)
		);
		$this->assertSame( 'wpfair_redirect_rotation', $redirect->get_error_code(), 'Only short links rotate.' );
		$empty = Redirect_Store::insert(
			array(
				'kind'     => 'short',
				'source'   => 'empty',
				'target'   => 'https://a.example/',
				'rotation' => array( 'targets' => array( array( 'url' => '' ) ) ),
			)
		);
		$this->assertSame( 'wpfair_redirect_rotation', $empty->get_error_code(), 'A target without URL is named, not dropped.' );
	}

	public function test_in_turn_goes_through_every_target_and_counts_each(): void {
		$id = $this->link(
			array(
				'mode'    => 'turn',
				'targets' => array( array( 'url' => 'https://b.example/' ), array( 'url' => '/local-c' ) ),
			)
		);
		for ( $i = 0; $i < 4; $i++ ) {
			$this->visit( '/go/deal' );
		}
		$this->assertSame( array( 'https://a.example/', 'https://b.example/', home_url( '/local-c' ), 'https://a.example/' ), $this->sent );
		$this->assertSame( array( 2, 1, 1 ), array_column( Rotation::hits( Redirect_Store::get( $id ) ), 'hits' ) );
	}

	public function test_at_random_follows_the_weights_and_passes_the_query_on(): void {
		$this->link(
			array(
				'mode'    => 'random',
				'weight'  => 1,
				'targets' => array(
					array(
						'url'    => 'https://heavy.example/',
						'weight' => 1000,
					),
				),
			),
			array( 'query_mode' => 'pass' )
		);
		for ( $i = 0; $i < 40; $i++ ) {
			$this->visit( '/go/deal?ref=mail' );
		}
		$heavy = count( array_filter( $this->sent, static fn( $url ) => str_starts_with( $url, 'https://heavy.example/' ) ) );
		$this->assertGreaterThanOrEqual( 36, $heavy, '1000 to 1: almost every hit goes to the heavy target.' );
		$this->assertContains( 'https://heavy.example/?ref=mail', $this->sent );
	}

	public function test_an_ended_rotating_link_sends_everyone_to_its_fallback(): void {
		$this->link(
			array( 'targets' => array( array( 'url' => 'https://b.example/' ) ) ),
			array(
				'ends_at'  => gmdate( 'c', time() - HOUR_IN_SECONDS ),
				'fallback' => '/over',
			)
		);
		$this->visit( '/go/deal' );
		$this->assertSame( array( home_url( '/over' ) ), $this->sent );
	}

	public function test_statistics_export_and_delete_know_the_targets(): void {
		$id = $this->link(
			array(
				'mode'    => 'turn',
				'targets' => array( array( 'url' => 'https://b.example/' ) ),
			)
		);
		$this->visit( '/go/deal' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$stats = rest_do_request( new WP_REST_Request( 'GET', "/wpfair-redirect/v1/redirects/$id/stats" ) )->get_data();
		$this->assertSame( array( 'https://a.example/', 'https://b.example/' ), array_column( $stats['targets'], 'url' ) );
		$this->assertSame( array( 1, 0 ), array_column( $stats['targets'], 'hits' ) );

		$this->assertStringContainsString( 'rotates between several targets', Exporter::export( 'htaccess', array( $id ) )['left_out'][0]['reason'] ?? wp_json_encode( Exporter::export( 'htaccess', array( $id ) ) ) );
		$json  = json_decode( Exporter::export( 'json', array( $id ) )['content'], true );
		$items = Importer::file_items( $json['redirects'] );
		$this->assertSame( 'https://b.example/', $items[0]['rotation']['targets'][0]['url'] );

		Redirect_Store::delete( array( $id ) );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- checks the cleanup.
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE redirect_id = %d', wpfair_redirect_tables()['rotation'], $id ) ) );
	}

	public function test_a_further_target_to_the_link_itself_is_refused(): void {
		$result = Redirect_Store::insert(
			array(
				'kind'     => 'short',
				'source'   => 'loop',
				'target'   => 'https://a.example/',
				'rotation' => array( 'targets' => array( array( 'url' => '/go/loop' ) ) ),
			)
		);
		$this->assertSame( 'wpfair_redirect_loop', $result->get_error_code() );
	}

	public function test_target_hits_follow_the_statistics_setting_and_the_filter(): void {
		$id = $this->link(
			array(
				'mode'    => 'turn',
				'targets' => array( array( 'url' => 'https://b.example/' ) ),
			)
		);
		update_option( 'wpfair_redirect_settings', array( 'stats' => false ) );
		$this->visit( '/go/deal' );
		$this->assertSame( array( 0, 0 ), array_column( Rotation::hits( Redirect_Store::get( $id ) ), 'hits' ), 'Statistics off: no hits per target.' );
		update_option( 'wpfair_redirect_settings', array( 'stats' => true ) );
		add_filter( 'wpfair_redirect_matched', '__return_null' );
		$this->visit( '/go/deal' );
		remove_filter( 'wpfair_redirect_matched', '__return_null' );
		$this->assertSame( array( 0, 0 ), array_column( Rotation::hits( Redirect_Store::get( $id ) ), 'hits' ), 'A cancelled redirect is not counted.' );
		$this->visit( '/go/deal' );
		$this->assertSame( 1, array_sum( array_column( Rotation::hits( Redirect_Store::get( $id ) ), 'hits' ) ) );
	}

	public function test_changed_targets_start_their_counts_again(): void {
		$id = $this->link(
			array(
				'mode'    => 'turn',
				'targets' => array( array( 'url' => 'https://b.example/' ) ),
			)
		);
		$this->visit( '/go/deal' );
		$this->visit( '/go/deal' );
		Redirect_Store::update( $id, array( 'note' => 'unchanged targets' ) );
		$this->assertSame( array( 1, 1 ), array_column( Rotation::hits( Redirect_Store::get( $id ) ), 'hits' ) );
		Redirect_Store::update(
			$id,
			array(
				'rotation' => array(
					'mode'    => 'turn',
					'targets' => array( array( 'url' => 'https://c.example/' ) ),
				),
			)
		);
		$this->assertSame( array( 0, 0 ), array_column( Rotation::hits( Redirect_Store::get( $id ) ), 'hits' ), 'C does not inherit the clicks of B.' );
	}

	public function test_deleting_the_statistics_clears_the_target_hits(): void {
		global $wpdb;
		$id = $this->link(
			array(
				'mode'    => 'turn',
				'targets' => array( array( 'url' => 'https://b.example/' ) ),
			)
		);
		$this->visit( '/go/deal' );
		try {
			Wpfair\Redirect\Stats::clear();
			$this->assertSame( array( 0, 0 ), array_column( Rotation::hits( Redirect_Store::get( $id ) ), 'hits' ) );
		} finally {
			// TRUNCATE committed the test transaction.
			Redirect_Store::delete( array( $id ) );
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test cleanup.
		}
	}

	public function test_a_chain_through_a_rotating_link_is_not_shortened(): void {
		$this->link( array( 'targets' => array( array( 'url' => 'https://b.example/' ) ) ) );
		$old = Redirect_Store::insert(
			array(
				'source' => '/old-deal',
				'target' => '/go/deal',
			)
		);
		$this->assertArrayNotHasKey( '/old-deal', array_column( Wpfair\Redirect\Health::problems(), 'type', 'source' ) );
		$this->assertSame( 'wpfair_redirect_no_chain', Wpfair\Redirect\Health::shorten( $old )->get_error_code() );
		$this->assertSame( '/go/deal', Redirect_Store::get( $old )['target'] );
	}

	public function test_a_file_with_broken_rotation_json_is_refused(): void {
		$items = Importer::file_items(
			array(
				array(
					'kind'     => 'short',
					'source'   => 'broken',
					'target'   => 'https://a.example/',
					'rotation' => '{"targets":[{"url":',
				),
				array(
					'kind'     => 'short',
					'source'   => 'none',
					'target'   => 'https://a.example/',
					'rotation' => '',
				),
			)
		);
		$this->assertSame( 'wpfair_redirect_rotation', Redirect_Store::insert( $items[0] )->get_error_code() );
		$this->assertIsInt( Redirect_Store::insert( $items[1] ), 'An empty cell means no rotation.' );
	}
}
