<?php
/**
 * Tests for the server formats of src/import/class-exporter.php (#45). tests/server/check.sh runs the same
 * kinds of rules in a real Apache and Nginx.
 *
 * @package Wpfair\Redirect
 */

use Wpfair\Redirect\Import\Exporter;
use Wpfair\Redirect\Redirect_Store;

/**
 * Apache and Nginx rules.
 */
class Test_Export extends WP_UnitTestCase {

	/**
	 * Adds a redirect.
	 *
	 * @param array<string,mixed> $data Fields.
	 */
	private function add( array $data ): int {
		$id = Redirect_Store::insert( $data + array( 'target' => '/new' ) );
		$this->assertIsInt( $id );
		return $id;
	}

	/**
	 * The rule of one redirect.
	 *
	 * @param int    $id     Redirect ID.
	 * @param string $format htaccess or nginx.
	 * @param string $base   Folder of the site.
	 * @return string|array{reason: string}
	 */
	private function rule( int $id, string $format, string $base = '' ) {
		return Exporter::rule( Redirect_Store::get( $id ), $format, $base );
	}

	public function test_an_exact_redirect_with_the_default_flags(): void {
		$id = $this->add( array( 'source' => '/old' ) );
		$this->assertStringEndsWith(
			"RewriteCond %{REQUEST_URI} \"^/old/?$\" [NC]\nRewriteRule ^ \"" . home_url( '/new' ) . '" [R=301,L,NE]',
			$this->rule( $id, 'htaccess' )
		);
		$this->assertStringEndsWith( 'if ($uri ~ "(?i)^/old/?$") { return 301 "' . home_url( '/new' ) . '$is_args$args"; }', $this->rule( $id, 'nginx' ) );
	}

	public function test_case_and_slash_count_when_the_flags_are_off(): void {
		$id = $this->add(
			array(
				'source'       => '/Old/',
				'ignore_case'  => false,
				'ignore_slash' => false,
			)
		);
		$this->assertStringContainsString( "RewriteCond %{REQUEST_URI} \"^/Old/$\"\n", $this->rule( $id, 'htaccess' ) );
		$this->assertStringContainsString( 'if ($uri ~ "^/Old/$")', $this->rule( $id, 'nginx' ) );
	}

	public function test_a_query_in_the_source_is_required_in_any_order(): void {
		$id     = $this->add(
			array(
				'source'     => '/search?q=coffee&page=2',
				'query_mode' => 'ignore',
			)
		);
		$apache = $this->rule( $id, 'htaccess' );
		$this->assertStringContainsString( 'RewriteCond %{QUERY_STRING} "^(?=(?:.*&)?q=coffee(?:&(?!(?:.*&)?q=)|$))(?=(?:.*&)?page=2(?:&(?!(?:.*&)?page=)|$))"', $apache );
		$this->assertStringContainsString( '[R=301,L,NE,QSD]', $apache );
		$this->assertStringContainsString( 'if ($wpfair_redirect_uri ~ "(?i)^/search/?(?-i)\?(?=(?:.*&)?q=coffee(?:&(?!(?:.*&)?q=)|$))(?=(?:.*&)?page=2(?:&(?!(?:.*&)?page=)|$))")', $this->rule( $id, 'nginx' ) );
		$this->assertStringContainsString( 'set $wpfair_redirect_uri "$uri?$args";', Exporter::export( 'nginx', array( $id ) )['content'] );
	}

	public function test_query_exact_allows_no_other_arguments(): void {
		$with    = $this->add(
			array(
				'source'     => '/filter?a=1&b=2',
				'query_mode' => 'exact',
			)
		);
		$without = $this->add(
			array(
				'source'     => '/strict',
				'query_mode' => 'exact',
			)
		);
		$this->assertStringContainsString( '(?=(?:.*&)?b=2(?:&(?!(?:.*&)?b=)|$))(?:a|b)=[^&]*(?:&(?:a|b)=[^&]*)*$"', $this->rule( $with, 'htaccess' ) );
		$this->assertStringContainsString( 'RewriteCond %{QUERY_STRING} "^$"', $this->rule( $without, 'htaccess' ) );
		$this->assertStringContainsString( '(?-i)\?$")', $this->rule( $without, 'nginx' ) );
	}

	public function test_the_query_goes_before_the_fragment_of_the_target(): void {
		$id     = $this->add(
			array(
				'source' => '/frag',
				'target' => '/page/#top',
			)
		);
		$apache = $this->rule( $id, 'htaccess' );
		$this->assertStringContainsString( "RewriteCond %{QUERY_STRING} .\n", $apache );
		$this->assertStringContainsString( '"' . str_replace( '%', '\%', home_url( '/page/' ) ) . '?%{QUERY_STRING}#top" [R=301,L,NE]', $apache );
		$this->assertStringContainsString( home_url( '/page/' ) . '$is_args$args#top"', $this->rule( $id, 'nginx' ) );
	}

	public function test_gone_and_unavailable_have_no_target(): void {
		$gone  = $this->add(
			array(
				'source'      => '/gone',
				'status_code' => 410,
			)
		);
		$legal = $this->add(
			array(
				'source'      => '/legal',
				'status_code' => 451,
			)
		);
		$this->assertStringEndsWith( 'RewriteRule ^ - [G,L]', $this->rule( $gone, 'htaccess' ) );
		$this->assertStringEndsWith( 'RewriteRule ^ - [R=451,L]', $this->rule( $legal, 'htaccess' ) );
		$this->assertStringEndsWith( '{ return 451; }', $this->rule( $legal, 'nginx' ) );
	}

	public function test_captures_and_literal_percent_signs_in_the_target(): void {
		$id     = $this->add(
			array(
				'source'     => '/blog/*',
				'target'     => '/news/*/a%20b',
				'match_type' => 'wildcard',
			)
		);
		$apache = $this->rule( $id, 'htaccess' );
		$this->assertStringContainsString( 'RewriteCond %{REQUEST_URI} "^/blog/(.*)/?$" [NC]', $apache );
		// %1 is the capture; \% a literal percent sign, which Apache would read as a back-reference.
		$this->assertStringContainsString( str_replace( '%', '\%', home_url( '/news/' ) ) . '%1/a\%20b"', $apache );
		$this->assertStringContainsString( home_url( '/news/' ) . '$1/a%20b$is_args$args"', $this->rule( $id, 'nginx' ) );
	}

	public function test_a_regex_quantifier_is_no_query_string(): void {
		$id = $this->add(
			array(
				'source'     => '^/cat/(.+?)/?$',
				'target'     => '/topics/$1/',
				'match_type' => 'regex',
			)
		);
		$this->assertStringNotContainsString( 'QUERY_STRING', $this->rule( $id, 'htaccess' ) );
		$this->assertStringContainsString( 'if ($uri ~ "(?i)^/cat/(.+?)/?$")', $this->rule( $id, 'nginx' ) );
	}

	public function test_a_site_in_a_folder_gets_the_folder_in_every_path(): void {
		$exact = $this->add( array( 'source' => '/old' ) );
		$regex = $this->add(
			array(
				'source'     => '^/a/(.*)',
				'match_type' => 'regex',
			)
		);
		$loose = $this->add(
			array(
				'source'     => 'legacy-(\d+)',
				'match_type' => 'regex',
			)
		);
		$this->assertStringContainsString( '"^/sub/old/?$"', $this->rule( $exact, 'htaccess', '/sub' ) );
		$this->assertStringContainsString( '"(?i)^/sub/a/(.*)"', $this->rule( $regex, 'nginx', '/sub' ) );
		$this->assertArrayHasKey( 'reason', $this->rule( $loose, 'nginx', '/sub' ), 'It could match the folder name.' );
		$this->assertIsString( $this->rule( $loose, 'nginx' ) );
	}

	public function test_what_a_web_server_cannot_answer_alike_is_left_out_with_the_reason(): void {
		$cases = array(
			'turned off'                     => array( 'enabled' => false ),
			'conditions'                     => array(
				'conditions' => array(
					array(
						'type'  => 'device',
						'value' => 'mobile',
					),
				),
			),
			'start or end date'              => array( 'ends_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ) ),
			'number of hits'                 => array( 'max_hits' => 100 ),
			'Ignore or Exact'                => array( 'source' => '/s?q=1' ),
			'Set the query string to Ignore' => array( 'target' => '/t?ref=1' ),
			'tests the query string'         => array(
				'source'     => '^/a\?b=1',
				'match_type' => 'regex',
			),
			'change the host'                => array(
				'source'     => '^/h/(.*)',
				'match_type' => 'regex',
				'target'     => 'https://example.com$1',
			),
		);
		foreach ( $cases as $reason => $data ) {
			$id   = $this->add( $data + array( 'source' => '/case-' . sanitize_title( $reason ) ) );
			$rule = $this->rule( $id, 'htaccess' );
			$this->assertIsArray( $rule, $reason );
			$this->assertStringContainsString( $reason, $rule['reason'] );
		}
		$regex = $this->add(
			array(
				'source'     => '^/r$',
				'match_type' => 'regex',
				'query_mode' => 'exact',
			)
		);
		$this->assertIsString( $this->rule( $regex, 'htaccess' ), 'Apache can.' );
		$this->assertArrayHasKey( 'reason', $this->rule( $regex, 'nginx' ), 'Nginx cannot.' );
	}

	public function test_the_export_takes_the_chosen_redirects_in_the_order_of_the_matcher(): void {
		$pattern = $this->add(
			array(
				'source'     => '/p/*',
				'match_type' => 'wildcard',
			)
		);
		$exact   = $this->add( array( 'source' => '/p/exact' ) );
		$off     = $this->add(
			array(
				'source'  => '/p/off',
				'enabled' => false,
			)
		);
		$this->add( array( 'source' => '/not-chosen' ) );
		$file = Exporter::export( 'htaccess', array( $pattern, $exact, $off ) );
		$this->assertSame( 2, $file['count'] );
		$this->assertSame(
			array(
				array(
					'id'     => $off,
					'source' => '/p/off',
					'reason' => 'It is turned off.',
				),
			),
			$file['left_out']
		);
		$this->assertStringNotContainsString( 'not-chosen', $file['content'] );
		$this->assertLessThan( strpos( $file['content'], '/p/(.*)' ), strpos( $file['content'], '/p/exact' ), 'Exact first, like the matcher.' );
		$this->assertStringContainsString( '# Left out ' . $off . ' /p/off: It is turned off.', $file['content'] );
	}

	public function test_every_star_of_a_wildcard_target_takes_its_own_capture(): void {
		$id = $this->add(
			array(
				'source'     => '/old/*/*',
				'target'     => '/new/*/*',
				'match_type' => 'wildcard',
			)
		);
		$this->assertStringContainsString( '/new/%1/%2"', $this->rule( $id, 'htaccess' ) );
		$this->assertStringContainsString( '/new/$1/$2$is_args$args"', $this->rule( $id, 'nginx' ) );
	}

	public function test_query_conditions_read_repeated_keys_like_the_matcher(): void {
		$ignore = $this->add(
			array(
				'source'     => '/search?q=coffee',
				'query_mode' => 'ignore',
			)
		);
		$exact  = $this->add(
			array(
				'source'     => '/filter?a=1&b=2',
				'query_mode' => 'exact',
			)
		);
		$regex  = function ( int $id ): string {
			preg_match( '/RewriteCond %\{QUERY_STRING\} "(.*)"/', (string) $this->rule( $id, 'htaccess' ), $m );
			return '#' . $m[1] . '#';
		};
		$cases  = array(
			array( $ignore, 'q=coffee', true ),
			array( $ignore, 'x=1&q=coffee', true ),
			array( $ignore, 'q=coffee&q=coffee', true ),
			array( $ignore, 'q=coffee&q=tea', false ),
			array( $ignore, 'q=tea&q=coffee', true ),
			array( $ignore, 'aq=coffee', false ),
			array( $exact, 'b=2&a=1', true ),
			array( $exact, 'a=1&b=2&a=1', true ),
			array( $exact, 'a=1&b=2&c=3', false ),
			array( $exact, 'a=1', false ),
		);
		foreach ( $cases as list( $id, $query, $want ) ) {
			// The matcher decides what is right; the rule must agree.
			$this->assertSame( $want, Wpfair\Redirect\Matcher::query_matches( Redirect_Store::get( $id )['query_mode'], (string) wp_parse_url( Redirect_Store::get( $id )['source'], PHP_URL_QUERY ), $query ), "matcher: $query" );
			$this->assertSame( $want, (bool) preg_match( $regex( $id ), $query ), "rule: $query" );
		}
	}

	public function test_a_list_argument_in_the_source_is_left_out(): void {
		$id = $this->add(
			array(
				'source'     => '/tags?t[]=a',
				'query_mode' => 'ignore',
			)
		);
		$this->assertStringContainsString( 'list argument', $this->rule( $id, 'nginx' )['reason'] );
	}

	public function test_a_large_export_reads_in_blocks_and_selected_ids_by_id(): void {
		global $wpdb;
		$table = wpfair_redirect_tables()['redirects'];
		$total = 2 * Exporter::BLOCK + 100;
		$now   = current_time( 'mysql', true );
		$rows  = array();
		for ( $i = 0; $i < $total; $i++ ) {
			$rows[] = $wpdb->prepare( '(%s, %s, %s, %s, %s)', "/bulk-$i", md5( "/bulk-$i" ), '/new', $now, $now );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- test data in one statement; every row is prepared above.
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (source, source_hash, target, created_at, updated_at) VALUES ', $table ) . implode( ',', $rows ) );
		$reads = array();
		add_filter(
			'query',
			static function ( $sql ) use ( &$reads, $table ) {
				if ( str_starts_with( $sql, "SELECT * FROM `$table`" ) ) {
					$reads[] = $sql;
				}
				return $sql;
			}
		);

		$csv = Exporter::export( 'csv' );
		$this->assertSame( $total, $csv['count'] );
		$this->assertSame( $total + 1, substr_count( $csv['content'], "\r\n" ), 'Header and one line per redirect.' );
		$this->assertStringContainsString( '"/bulk-' . ( $total - 1 ) . '"', $csv['content'] );
		$this->assertCount( 3, $reads, 'Blocks of Exporter::BLOCK rows, never the whole table (#195).' );
		foreach ( $reads as $sql ) {
			$this->assertStringContainsString( 'LIMIT ' . Exporter::BLOCK, $sql );
		}
		$this->assertSame( $total, Exporter::export( 'json' )['count'] );
		$this->assertSame( $total, Exporter::export( 'htaccess' )['count'] );

		$reads = array();
		$ids   = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id DESC LIMIT 2', $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test.
		$file  = Exporter::export( 'json', $ids );
		$this->assertSame( 2, $file['count'] );
		$this->assertCount( 1, $reads );
		$this->assertStringContainsString( 'id IN (', $reads[0], 'Selected redirects are asked for by ID.' );
	}
}
