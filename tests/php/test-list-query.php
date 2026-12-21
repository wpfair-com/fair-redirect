<?php
/**
 * The list query shared by the redirects and the 404 log.
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Error_Store;
use Wpfair\Redirect\List_Query;

/**
 * Tests for src/class-list-query.php.
 */
class Test_List_Query extends WP_UnitTestCase {

	/**
	 * Three 404 rows with distinct hits and URLs.
	 */
	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test data.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Error_Store::table() ) );
		foreach ( array(
			array( '/a-100%/', 3 ),
			array( '/b-alpha/', 1 ),
			array( '/c-alpha/', 2 ),
		) as $row ) {
			$wpdb->insert(
				Error_Store::table(),
				array(
					'url'        => $row[0],
					'url_hash'   => md5( $row[0] ),
					'hits'       => $row[1],
					'first_seen' => '2026-11-01 00:00:00',
					'last_seen'  => '2026-11-01 00:00:00',
					'status'     => 'open',
				)
			);
		}
		// phpcs:enable
	}

	/**
	 * URLs of rows.
	 *
	 * @param array<int,array<string,mixed>> $rows Rows.
	 * @return string[]
	 */
	private function urls( array $rows ): array {
		return array_column( $rows, 'url' );
	}

	public function test_sorts_by_allowed_column_and_falls_back_otherwise(): void {
		$table = Error_Store::table();
		$all   = array( '1=1', array() );
		$this->assertSame(
			array( '/b-alpha/', '/c-alpha/', '/a-100%/' ),
			$this->urls(
				List_Query::rows(
					$table,
					$all,
					array(
						'orderby' => 'hits',
						'order'   => 'ASC',
					),
					array( 'hits', 'url' ),
					'url'
				)
			)
		);
		$this->assertSame( array( '/c-alpha/', '/b-alpha/', '/a-100%/' ), $this->urls( List_Query::rows( $table, $all, array( 'orderby' => 'hits; DROP TABLE x' ), array( 'hits', 'url' ), 'url' ) ), 'An unknown column falls back, descending by default.' );
		$this->assertSame(
			array( '/c-alpha/', '/b-alpha/', '/a-100%/' ),
			$this->urls(
				List_Query::rows(
					$table,
					$all,
					array(
						'orderby' => 'url',
						'order'   => 'sideways',
					),
					array( 'hits', 'url' ),
					'hits'
				)
			),
			'An unknown direction is descending.'
		);
	}

	public function test_pages_and_counts(): void {
		$table = Error_Store::table();
		$all   = array( '1=1', array() );
		$args  = array(
			'orderby'  => 'url',
			'order'    => 'asc',
			'per_page' => 2,
		);
		$this->assertSame( array( '/a-100%/', '/b-alpha/' ), $this->urls( List_Query::rows( $table, $all, $args + array( 'page' => 1 ), array( 'url' ), 'url' ) ) );
		$this->assertSame( array( '/c-alpha/' ), $this->urls( List_Query::rows( $table, $all, $args + array( 'page' => 2 ), array( 'url' ), 'url' ) ) );
		$this->assertCount( 3, List_Query::rows( $table, $all, array( 'per_page' => 0 ), array( 'url' ), 'url' ), 'per_page 0 returns every row.' );
		$this->assertSame( 3, List_Query::count( $table, $all ) );
		$this->assertSame( 1, List_Query::count( $table, array( 'hits > %d', array( 2 ) ) ) );
	}

	public function test_search_escapes_like_wildcards(): void {
		$table                   = Error_Store::table();
		list( $clause, $values ) = List_Query::search( array( 'url', 'referrer' ), '100%' );
		$this->assertSame( '(url LIKE %s OR referrer LIKE %s)', $clause );
		$this->assertCount( 2, $values );
		$this->assertSame( array( '/a-100%/' ), $this->urls( List_Query::rows( $table, array( $clause, $values ), array(), array( 'url' ), 'url' ) ) );
		$this->assertSame( 2, List_Query::count( $table, List_Query::search( array( 'url' ), 'alpha' ) ) );
		$this->assertSame( 0, List_Query::count( $table, List_Query::search( array( 'url' ), '_-' ) ), 'An underscore matches only itself.' );
	}
}
