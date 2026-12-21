<?php
/**
 * `wp wpfair-redirect` (#39): redirects, short links, 404 log, broken links, import, export, test and check.
 * Every write goes through the stores, so the command refuses what the admin page refuses.
 *
 * @package Wpfair\Redirect
 */

namespace Wpfair\Redirect;

use Wpfair\Redirect\Import\Exporter;
use Wpfair\Redirect\Import\Importer;
use WP_CLI;
use WP_CLI\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Manage redirects, short links, the 404 log and the broken links of wpfair Redirect.
 *
 * ## EXAMPLES
 *
 *     wp wpfair-redirect add /old-page /new-page --user=admin
 *     wp wpfair-redirect list --format=csv --user=admin
 *     wp wpfair-redirect import redirection --dry-run --user=admin
 *     wp wpfair-redirect export --format=htaccess --user=admin > redirects.htaccess
 */
class CLI {

	const FIELDS = array( 'id', 'source', 'target', 'status_code', 'match_type', 'enabled', 'hits', 'group_name', 'origin' );

	/** Rounds without progress before `broken-links recheck` or `scan` gives up: about a minute with $pause. */
	const TRIES = 12;

	/**
	 * Seconds between two such rounds; tests set 0.
	 *
	 * @var int
	 */
	public static $pause = 5;

	/**
	 * Lists redirects.
	 *
	 * ## OPTIONS
	 *
	 * [--kind=<kind>]
	 * : redirect or short.
	 *
	 * [--search=<text>]
	 * : Only redirects whose source, target, note or group contains this text.
	 *
	 * [--origin=<origin>]
	 * : manual, auto, import-file or import:<source>.
	 *
	 * [--fields=<fields>]
	 * : Comma-separated fields.
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml, ids or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp wpfair-redirect list --kind=short --format=json --user=admin
	 *
	 * @subcommand list
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function list_( array $args, array $assoc_args ): void {
		self::check_user();
		$rows = Redirect_Store::query(
			array(
				'kind'   => $assoc_args['kind'] ?? '',
				'search' => $assoc_args['search'] ?? '',
				'origin' => $assoc_args['origin'] ?? '',
			)
		);
		$this->output( $rows, $assoc_args );
	}

	/**
	 * Shows one redirect.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Redirect ID.
	 *
	 * [--format=<format>]
	 * : table, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function get( array $args, array $assoc_args ): void {
		self::check_user();
		$row = Redirect_Store::get( (int) $args[0] );
		if ( ! $row ) {
			WP_CLI::error( 'This redirect does not exist.' );
		}
		$row['conditions'] = wp_json_encode( $row['conditions'] );
		Utils\format_items( $assoc_args['format'] ?? 'table', array( $row ), array_keys( $row ) );
	}

	/**
	 * Adds a redirect or a short link.
	 *
	 * ## OPTIONS
	 *
	 * <source>
	 * : Path, wildcard pattern (with --match=wildcard) or regular expression (with --match=regex). For a short link its name.
	 *
	 * [<target>]
	 * : Target URL or path. Not needed for --code=410 or 451.
	 *
	 * [--code=<code>]
	 * : 301, 302, 303, 307, 308, 410 or 451. Default from the settings.
	 *
	 * [--match=<match>]
	 * : exact, wildcard or regex.
	 *
	 * [--query=<mode>]
	 * : pass, ignore or exact.
	 *
	 * [--group=<group>]
	 * : Group.
	 *
	 * [--note=<note>]
	 * : Note.
	 *
	 * [--short]
	 * : Create a short link below the prefix.
	 *
	 * [--disabled]
	 * : Create it turned off.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wpfair-redirect add /old /new --code=302 --user=admin
	 *     wp wpfair-redirect add '/blog/*' '/news/*' --match=wildcard --user=admin
	 *     wp wpfair-redirect add partner https://example.com/?ref=1 --short --user=admin
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function add( array $args, array $assoc_args ): void {
		self::check_user();
		$id = Redirect_Store::insert(
			array_merge(
				$this->data( $assoc_args ),
				array(
					'source' => $args[0],
					'target' => $args[1] ?? '',
				),
				isset( $assoc_args['short'] ) ? array( 'kind' => 'short' ) : array(),
				isset( $assoc_args['disabled'] ) ? array( 'enabled' => false ) : array()
			)
		);
		if ( is_wp_error( $id ) ) {
			WP_CLI::error( $id->get_error_message() );
		}
		WP_CLI::success( sprintf( 'Created redirect %d: %s', $id, Redirect_Store::get( $id )['source'] ) );
		$this->warn_target( $id );
	}

	/**
	 * Changes a redirect.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Redirect ID.
	 *
	 * [--source=<source>]
	 * : New source.
	 *
	 * [--target=<target>]
	 * : New target.
	 *
	 * [--code=<code>]
	 * : New status code.
	 *
	 * [--match=<match>]
	 * : exact, wildcard or regex.
	 *
	 * [--query=<mode>]
	 * : pass, ignore or exact.
	 *
	 * [--group=<group>]
	 * : Group.
	 *
	 * [--note=<note>]
	 * : Note.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wpfair-redirect update 12 --target=/newer --code=308 --user=admin
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function update( array $args, array $assoc_args ): void {
		self::check_user();
		$data = $this->data( $assoc_args );
		foreach ( array( 'source', 'target' ) as $key ) {
			if ( isset( $assoc_args[ $key ] ) ) {
				$data[ $key ] = $assoc_args[ $key ];
			}
		}
		if ( isset( $assoc_args['target'] ) ) {
			$data['target_type'] = 'url';
		}
		$result = Redirect_Store::update( (int) $args[0], $data );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		WP_CLI::success( sprintf( 'Updated redirect %d.', (int) $args[0] ) );
		if ( isset( $assoc_args['target'] ) ) {
			$this->warn_target( (int) $args[0] );
		}
	}

	/**
	 * Warns when the saved target is a path of this site that does not exist (#104), as the editor does.
	 *
	 * @param int $id Redirect ID.
	 */
	private function warn_target( int $id ): void {
		$row = Redirect_Store::get( $id );
		if ( $row && 'url' === $row['target_type'] ) {
			$warning = Health::target_warning( (string) $row['target'] );
			if ( '' !== $warning ) {
				WP_CLI::warning( $warning );
			}
		}
	}

	/**
	 * Deletes redirects.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : One or more redirect IDs.
	 *
	 * @param string[] $args Positional arguments.
	 */
	public function delete( array $args ): void {
		self::check_user();
		WP_CLI::success( sprintf( 'Deleted %d redirects.', Redirect_Store::delete( array_map( 'intval', $args ) ) ) );
	}

	/**
	 * Turns redirects on.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : One or more redirect IDs.
	 *
	 * @param string[] $args Positional arguments.
	 */
	public function enable( array $args ): void {
		self::check_user();
		WP_CLI::success( sprintf( 'Turned on %d redirects.', Redirect_Store::set( array_map( 'intval', $args ), 'enabled', 1 ) ) );
	}

	/**
	 * Turns redirects off.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : One or more redirect IDs.
	 *
	 * @param string[] $args Positional arguments.
	 */
	public function disable( array $args ): void {
		self::check_user();
		WP_CLI::success( sprintf( 'Turned off %d redirects.', Redirect_Store::set( array_map( 'intval', $args ), 'enabled', 0 ) ) );
	}

	/**
	 * Shows which redirects apply to a URL and where a visitor ends up. Runs locally.
	 *
	 * ## OPTIONS
	 *
	 * <url>
	 * : URL or path of this site.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wpfair-redirect test /old-page --user=admin
	 *
	 * @param string[] $args Positional arguments.
	 */
	public function test( array $args ): void {
		self::check_user();
		$trace = Health::trace( $args[0], array(), true );
		foreach ( $trace['steps'] as $step ) {
			WP_CLI::log( sprintf( '%s  --%d-->  %s  (redirect %d)', $step['url'], $step['code'], $step['target'] ? $step['target'] : '-', $step['id'] ) );
		}
		foreach ( $trace['skipped'] as $skipped ) {
			WP_CLI::log( sprintf( 'Did not answer: redirect %d (%s), reason %s', $skipped['id'], $skipped['source'], $skipped['reason'] ) );
		}
		WP_CLI::log( sprintf( 'Result: %s, final URL %s', $trace['result'], $trace['final'] ) );
	}

	/**
	 * Checks the redirects for loops, chains, missing targets, ended schedules and hidden pages.
	 *
	 * ## OPTIONS
	 *
	 * [--fix-chains]
	 * : Point every redirect of a chain straight at the final URL.
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function check( array $args, array $assoc_args ): void {
		self::check_user();
		$problems = Health::problems();
		if ( isset( $assoc_args['fix-chains'] ) ) {
			foreach ( $problems as $problem ) {
				if ( 'chain' === $problem['type'] && true === Health::shorten( $problem['id'] ) ) {
					WP_CLI::log( sprintf( 'Shortened chain of redirect %d.', $problem['id'] ) );
				}
			}
			$problems = Health::problems();
		}
		if ( ! $problems ) {
			WP_CLI::success( 'No problems found.' );
			return;
		}
		Utils\format_items( $assoc_args['format'] ?? 'table', $problems, array( 'id', 'type', 'source', 'message' ) );
	}

	/**
	 * Imports redirects from another plugin or a file.
	 *
	 * ## OPTIONS
	 *
	 * [<source>]
	 * : Plugin ID (see --list) or a CSV or JSON file.
	 *
	 * [--list]
	 * : List the plugins with redirects on this site.
	 *
	 * [--dry-run]
	 * : Count only, change nothing.
	 *
	 * [--undo]
	 * : Delete the redirects of the last import from this plugin.
	 *
	 * ## EXAMPLES
	 *
	 *     wp wpfair-redirect import --list --user=admin
	 *     wp wpfair-redirect import rank-math --dry-run --user=admin
	 *     wp wpfair-redirect import redirects.csv --user=admin
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function import( array $args, array $assoc_args ): void {
		self::check_user();
		if ( isset( $assoc_args['list'] ) || ! $args ) {
			Utils\format_items( 'table', Importer::detect(), array( 'id', 'label', 'redirects', 'errors', 'imported' ) );
			return;
		}
		$dry = isset( $assoc_args['dry-run'] );
		if ( is_file( $args[0] ) ) {
			$rows   = $this->file_rows( $args[0] );
			$result = Importer::items( Importer::file_items( $rows ), 'import-file', 0, max( 1, count( $rows ) ), $dry, count( $rows ) );
			$this->report( $result['created'], $result['exists'], $result['skipped'], $result['reasons'], $dry );
			return;
		}
		$source = Importer::source( $args[0] );
		if ( ! $source ) {
			WP_CLI::error( 'Unknown source. Run wp wpfair-redirect import --list.' );
		}
		if ( isset( $assoc_args['undo'] ) ) {
			WP_CLI::success( sprintf( 'Deleted %d imported redirects.', Importer::undo( 'import:' . $source->id() ) ) );
			return;
		}
		$totals = Importer::run_all( $source, $dry );
		if ( isset( $totals['error'] ) ) {
			WP_CLI::error( $totals['error'] );
		}
		$this->report( $totals['created'], $totals['exists'], $totals['skipped'], $totals['reasons'], $dry );
		if ( ! $dry && $totals['errors'] ) {
			WP_CLI::log( sprintf( '404 log entries imported: %d', $totals['errors'] ) );
		}
		if ( $totals['hits'] ) {
			WP_CLI::log( sprintf( $dry ? 'Logged hits to take over into the statistics: %d' : 'Logged hits taken over into the statistics: %d', $totals['hits'] ) );
		}
		if ( $source->active() && $source->detect() ) {
			WP_CLI::warning( sprintf( '%s is still active and still has its redirects. %s', $source->label(), $source->turn_off() ) );
		}
	}

	/**
	 * Exports every redirect, or the ones given with --ids. The server formats leave out what a web server
	 * cannot answer like wpfair Redirect and say why, in the file and as warnings.
	 *
	 * ## OPTIONS
	 *
	 * [--ids=<ids>]
	 * : Comma-separated redirect IDs.
	 *
	 * [--format=<format>]
	 * : csv, json, htaccess or nginx.
	 * ---
	 * default: csv
	 * options:
	 *   - csv
	 *   - json
	 *   - htaccess
	 *   - nginx
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp wpfair-redirect export --format=nginx --user=admin > redirects.conf
	 *     wp wpfair-redirect export --format=htaccess --ids=12,14,15 --user=admin
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function export( array $args, array $assoc_args ): void {
		self::check_user();
		$ids  = isset( $assoc_args['ids'] ) ? array_filter( array_map( 'absint', explode( ',', (string) $assoc_args['ids'] ) ) ) : array();
		$file = Exporter::export( $assoc_args['format'] ?? 'csv', $ids );
		WP_CLI::line( rtrim( $file['content'] ) );
		foreach ( $file['left_out'] as $skip ) {
			WP_CLI::warning( sprintf( 'Left out %d %s: %s', $skip['id'], $skip['source'], $skip['reason'] ) );
		}
	}

	/**
	 * Lists, shows, ignores, opens again, deletes or clears 404 log entries.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : list, get, ignore, open, delete or clear.
	 *
	 * [<id>...]
	 * : Entry IDs, for get (one), ignore, open and delete.
	 *
	 * [--status=<status>]
	 * : open, ignored or fixed; for list and clear.
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml, ids or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp wpfair-redirect 404 list --status=open --user=admin
	 *     wp wpfair-redirect 404 ignore 12 13 --user=admin
	 *     wp wpfair-redirect 404 clear --user=admin
	 *
	 * @subcommand 404
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function errors( array $args, array $assoc_args ): void {
		self::check_user();
		$action = array_shift( $args );
		$ids    = array_map( 'intval', $args );
		$status = $assoc_args['status'] ?? '';
		$format = $assoc_args['format'] ?? 'table';
		switch ( $action ) {
			case 'list':
				self::items( $format, Error_Store::query( array( 'status' => $status ) ), array( 'id', 'url', 'hits', 'last_seen', 'status', 'referrer' ) );
				return;
			case 'get':
				$entry = Error_Store::get( $ids[0] ?? 0 );
				if ( ! $entry ) {
					WP_CLI::error( 'This 404 log entry does not exist.' );
				}
				Utils\format_items( $format, array( $entry ), array_keys( $entry ) );
				return;
			case 'ignore':
			case 'open':
				WP_CLI::success( sprintf( 'Changed %d entries.', Error_Store::set_status( self::ids( $ids ), 'ignore' === $action ? 'ignored' : 'open' ) ) );
				return;
			case 'delete':
				WP_CLI::success( sprintf( 'Deleted %d entries.', Error_Store::delete( self::ids( $ids ) ) ) );
				return;
			case 'clear':
				WP_CLI::success( sprintf( 'Deleted %d entries.', Error_Store::clear( $status ) ) );
				return;
		}
		WP_CLI::error( 'Unknown action. Use list, get, ignore, open, delete or clear.' );
	}

	/**
	 * Lists the links with a problem that the link scan found, ignores them, opens them again, checks them
	 * again or runs the scan. Ignoring or opening a link does the same for every link to its URL, as on the
	 * Broken links tab.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : list, ignore, open, recheck or scan.
	 *
	 * [<id>...]
	 * : Link IDs, for ignore, open and recheck.
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml, ids or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp wpfair-redirect broken-links scan --user=admin
	 *     wp wpfair-redirect broken-links list --format=csv --user=admin
	 *     wp wpfair-redirect broken-links ignore 7 --user=admin
	 *
	 * @subcommand broken-links
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function broken_links( array $args, array $assoc_args ): void {
		self::check_user();
		$action = array_shift( $args );
		$ids    = array_map( 'intval', $args );
		switch ( $action ) {
			case 'list':
				// The same rows as the tab: the site's own short links redirect by design and are left out.
				$rows = array();
				foreach ( Link_Scan::problems() as $row ) {
					$row['problem'] = Link_Scan::problem( (int) $row['status'], (bool) $row['internal'], (string) $row['url'] );
					if ( '' !== $row['problem'] ) {
						$rows[] = $row;
					}
				}
				self::items( $assoc_args['format'] ?? 'table', $rows, array( 'id', 'url', 'status', 'problem', 'object_type', 'object_id', 'checked', 'ignored' ) );
				return;
			case 'ignore':
			case 'open':
				WP_CLI::success( sprintf( 'Changed %d links.', Link_Scan::set_ignored( self::ids( $ids ), 'ignore' === $action ) ) );
				return;
			case 'recheck':
				// recheck() stops after 15 seconds for a web request; here it goes on until every link is done.
				$ids     = self::ids( $ids );
				$checked = 0;
				$stalled = 0;
				while ( $ids ) {
					$left     = count( $ids );
					$result   = Link_Scan::recheck( $ids );
					$checked += $result['checked'];
					$ids      = $result['remaining'];
					if ( count( $ids ) < $left ) {
						$stalled = 0;
						continue;
					}
					// A round that got nowhere: another request holds the check (Link_Scan::LOCK).
					self::wait( $stalled, sprintf( 'Checked %d URLs; links not checked: %s. Another request is checking links; run the command again in a few minutes.', $checked, implode( ' ', $ids ) ) );
				}
				WP_CLI::success( sprintf( 'Checked %d URLs.', $checked ) );
				return;
			case 'scan':
				// Links to other sites follow the setting check_external, like the weekly scan and the tab.
				Link_Scan::start( ! empty( wpfair_redirect_get_settings()['check_external'] ) );
				$stalled = 0;
				do {
					$before = Link_Scan::state();
					$state  = Link_Scan::step( microtime( true ) + 15 );
					if ( $state === $before ) {
						// Another request holds the check, or the URLs wait for their host.
						self::wait( $stalled, sprintf( 'Scan not finished: %d scanned, %d checked, %d URLs left. Another request is checking links; run the command again in a few minutes.', $state['scanned'], $state['checked'], Link_Scan::due( $state['started'], $state['external'] ) ) );
						continue;
					}
					$stalled = 0;
					WP_CLI::log( sprintf( '%s: %d scanned, %d checked', $state['phase'], $state['scanned'], $state['checked'] ) );
				} while ( Link_Scan::running() );
				WP_CLI::success( sprintf( 'Scan finished: %d open broken links.', Link_Scan::open_count() ) );
				return;
		}
		WP_CLI::error( 'Unknown action. Use list, ignore, open, recheck or scan.' );
	}

	/**
	 * Rebuilds the cache of pattern redirects.
	 *
	 * @subcommand flush-cache
	 */
	public function flush_cache(): void {
		self::check_user();
		$cache = Redirect_Store::rebuild();
		WP_CLI::success( sprintf( 'Cache rebuilt: %d exact, %d pattern redirects.', $cache['exact'], count( $cache['patterns'] ) ) );
	}

	/**
	 * Fields from options.
	 *
	 * @param array<string,string> $assoc_args Options.
	 * @return array<string,mixed>
	 */
	private function data( array $assoc_args ): array {
		$map  = array(
			'code'  => 'status_code',
			'match' => 'match_type',
			'query' => 'query_mode',
			'group' => 'group_name',
			'note'  => 'note',
		);
		$data = array();
		foreach ( $map as $option => $field ) {
			if ( isset( $assoc_args[ $option ] ) ) {
				$data[ $field ] = $assoc_args[ $option ];
			}
		}
		return $data;
	}

	/**
	 * Rows of a CSV or JSON file.
	 *
	 * @param string $path File path.
	 * @return array<int,array<string,mixed>>
	 */
	private function file_rows( string $path ): array {
		global $wp_filesystem;
		require_once ABSPATH . 'wp-admin/includes/file.php';
		WP_Filesystem();
		$text = (string) $wp_filesystem->get_contents( $path );
		if ( str_ends_with( strtolower( $path ), '.json' ) ) {
			$data = json_decode( $text, true );
			return is_array( $data ) ? ( $data['redirects'] ?? $data ) : array();
		}
		$lines  = Importer::csv_records( $text );
		$header = array_map( static fn( $h ) => strtolower( trim( (string) $h ) ), $lines[0] ?? array() );
		$named  = in_array( 'source', $header, true );
		$cols   = $named ? $header : array( 'source', 'target', 'status_code' );
		$rows   = array();
		foreach ( $named ? array_slice( $lines, 1 ) : $lines as $cells ) {
			$row = array();
			foreach ( $cols as $i => $col ) {
				$row[ $col ] = preg_replace( "/^'(?=[=+\\-@])/", '', (string) ( $cells[ $i ] ?? '' ) );
			}
			$rows[] = $row;
		}
		return $rows;
	}

	/**
	 * Prints the result of an import.
	 *
	 * @param int               $created Imported.
	 * @param int               $exists  Already present.
	 * @param int               $skipped Skipped.
	 * @param array<string,int> $reasons Skip reasons.
	 * @param bool              $dry     Dry run.
	 */
	private function report( int $created, int $exists, int $skipped, array $reasons, bool $dry ): void {
		foreach ( $reasons as $reason => $count ) {
			WP_CLI::log( sprintf( 'Skipped %d: %s', $count, $reason ) );
		}
		WP_CLI::success( sprintf( '%s %d, already present %d, skipped %d.', $dry ? 'Would import' : 'Imported', $created, $exists, $skipped ) );
	}

	/**
	 * Prints redirects.
	 *
	 * @param array<int,array<string,mixed>> $rows       Redirects.
	 * @param array<string,string>           $assoc_args Options.
	 */
	private function output( array $rows, array $assoc_args ): void {
		$format = $assoc_args['format'] ?? 'table';
		if ( 'ids' === $format ) {
			WP_CLI::line( implode( ' ', array_column( $rows, 'id' ) ) );
			return;
		}
		if ( 'count' === $format ) {
			WP_CLI::line( (string) count( $rows ) );
			return;
		}
		$fields = isset( $assoc_args['fields'] ) ? explode( ',', $assoc_args['fields'] ) : self::FIELDS;
		$rows   = array_map(
			static function ( $row ) {
				$row['enabled']    = $row['enabled'] ? 'yes' : 'no';
				$row['conditions'] = wp_json_encode( $row['conditions'] );
				return $row;
			},
			$rows
		);
		Utils\format_items( $format, $rows, $fields );
	}

	/**
	 * Rows in a format, with ids and count like list.
	 *
	 * @param string                         $format Output format.
	 * @param array<int,array<string,mixed>> $rows   Rows.
	 * @param string[]                       $fields Fields.
	 */
	private static function items( string $format, array $rows, array $fields ): void {
		if ( 'ids' === $format ) {
			WP_CLI::line( implode( ' ', array_column( $rows, 'id' ) ) );
			return;
		}
		if ( 'count' === $format ) {
			WP_CLI::line( (string) count( $rows ) );
			return;
		}
		Utils\format_items( $format, $rows, $fields );
	}

	/**
	 * Waits before the next round when a round got nowhere; after TRIES such rounds in a row it stops with
	 * the message, which names what is not done. An abandoned lock is only freed after 10 minutes.
	 *
	 * @param int    $stalled Rounds in a row without progress.
	 * @param string $message Error when the command gives up.
	 */
	private static function wait( int &$stalled, string $message ): void {
		if ( ++$stalled >= self::TRIES ) {
			WP_CLI::error( $message );
		}
		sleep( self::$pause );
	}

	/**
	 * The IDs an action needs; stops without any.
	 *
	 * @param int[] $ids IDs from the arguments.
	 * @return int[]
	 */
	private static function ids( array $ids ): array {
		$ids = array_values( array_filter( $ids ) );
		if ( ! $ids ) {
			WP_CLI::error( 'Name at least one ID.' );
		}
		return $ids;
	}

	/**
	 * Like the admin page, every subcommand needs the capability (security.md, #97): run it with
	 * `--user=<login>`. A policy, not a boundary: whoever has a shell can choose any user, but a script
	 * without one no longer changes redirects by accident.
	 */
	private static function check_user(): void {
		if ( ! current_user_can( 'wpfair_redirect_manage' ) ) {
			WP_CLI::error( 'Run this command as a user who may manage redirects, for example with --user=admin.' );
		}
	}
}
