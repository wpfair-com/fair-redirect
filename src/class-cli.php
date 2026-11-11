<?php
/**
 * `wp fair-redirect` (#39): redirects, short links, 404 log, import, export, test and check. Every write
 * goes through Redirect_Store, so the command refuses what the admin page refuses.
 *
 * @package Fair\Redirect
 */

namespace Fair\Redirect;

use Fair\Redirect\Import\Exporter;
use Fair\Redirect\Import\Importer;
use WP_CLI;
use WP_CLI\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Manage redirects, short links and the 404 log of Fair Redirect.
 *
 * ## EXAMPLES
 *
 *     wp fair-redirect add /old-page /new-page
 *     wp fair-redirect list --format=csv
 *     wp fair-redirect import redirection --dry-run
 *     wp fair-redirect export --format=htaccess > redirects.htaccess
 */
class CLI {

	const FIELDS = array( 'id', 'source', 'target', 'status_code', 'match_type', 'enabled', 'hits', 'group_name', 'origin' );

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
	 *     wp fair-redirect list --kind=short --format=json
	 *
	 * @subcommand list
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function list_( array $args, array $assoc_args ): void {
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
	 *     wp fair-redirect add /old /new --code=302
	 *     wp fair-redirect add '/blog/*' '/news/*' --match=wildcard
	 *     wp fair-redirect add partner https://example.com/?ref=1 --short
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function add( array $args, array $assoc_args ): void {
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
	 *     wp fair-redirect update 12 --target=/newer --code=308
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function update( array $args, array $assoc_args ): void {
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
	 *     wp fair-redirect test /old-page
	 *
	 * @param string[] $args Positional arguments.
	 */
	public function test( array $args ): void {
		$trace = Health::trace( $args[0] );
		foreach ( $trace['steps'] as $step ) {
			WP_CLI::log( sprintf( '%s  --%d-->  %s  (redirect %d)', $step['url'], $step['code'], $step['target'] ? $step['target'] : '-', $step['id'] ) );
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
	 *     wp fair-redirect import --list
	 *     wp fair-redirect import rank-math --dry-run
	 *     wp fair-redirect import redirects.csv
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function import( array $args, array $assoc_args ): void {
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
			WP_CLI::error( 'Unknown source. Run wp fair-redirect import --list.' );
		}
		if ( isset( $assoc_args['undo'] ) ) {
			WP_CLI::success( sprintf( 'Deleted %d imported redirects.', Importer::undo( 'import:' . $source->id() ) ) );
			return;
		}
		$totals = Importer::run_all( $source, $dry );
		$this->report( $totals['created'], $totals['exists'], $totals['skipped'], $totals['reasons'], $dry );
		if ( ! $dry && $totals['errors'] ) {
			WP_CLI::log( sprintf( '404 log entries imported: %d', $totals['errors'] ) );
		}
		if ( $source->active() && $source->detect() ) {
			WP_CLI::warning( sprintf( '%s is still active and still has its redirects. %s', $source->label(), $source->turn_off() ) );
		}
	}

	/**
	 * Exports every redirect, or the ones given with --ids. The server formats leave out what a web server
	 * cannot answer like Fair Redirect and say why, in the file and as warnings.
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
	 *     wp fair-redirect export --format=nginx > redirects.conf
	 *     wp fair-redirect export --format=htaccess --ids=12,14,15
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function export( array $args, array $assoc_args ): void {
		$ids  = isset( $assoc_args['ids'] ) ? array_filter( array_map( 'absint', explode( ',', (string) $assoc_args['ids'] ) ) ) : array();
		$file = Exporter::export( $assoc_args['format'] ?? 'csv', $ids );
		WP_CLI::line( rtrim( $file['content'] ) );
		foreach ( $file['left_out'] as $skip ) {
			WP_CLI::warning( sprintf( 'Left out %d %s: %s', $skip['id'], $skip['source'], $skip['reason'] ) );
		}
	}

	/**
	 * Lists or clears the 404 log.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : list or clear.
	 *
	 * [--status=<status>]
	 * : open, ignored or fixed.
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp fair-redirect 404 list --status=open
	 *     wp fair-redirect 404 clear
	 *
	 * @subcommand 404
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string,string> $assoc_args Options.
	 */
	public function errors( array $args, array $assoc_args ): void {
		$status = $assoc_args['status'] ?? '';
		if ( 'clear' === $args[0] ) {
			WP_CLI::success( sprintf( 'Deleted %d entries.', Error_Store::clear( $status ) ) );
			return;
		}
		Utils\format_items( $assoc_args['format'] ?? 'table', Error_Store::query( array( 'status' => $status ) ), array( 'id', 'url', 'hits', 'last_seen', 'status', 'referrer' ) );
	}

	/**
	 * Rebuilds the cache of pattern redirects.
	 *
	 * @subcommand flush-cache
	 */
	public function flush_cache(): void {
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
}
