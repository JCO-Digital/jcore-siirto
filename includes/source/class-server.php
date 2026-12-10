<?php
/**
 * The endpoints a target site calls to read this site.
 *
 * @package Jcore\Siirto
 */

namespace Jcore\Siirto\Source;

use Jcore\Siirto\Crypto;
use Jcore\Siirto\Database;
use Jcore\Siirto\Log;
use Jcore\Siirto\Roots;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Serves file listings, file contents, table schemas and rows to a target that
 * holds a valid migration key.
 *
 * Nothing here relies on a WordPress login. Every request is authenticated by
 * an HMAC over its route, body, timestamp and a sequence number, and every
 * response is encrypted and authenticated for that one request. The routes
 * only exist while an unexpired key does.
 */
final class Server {

	/**
	 * Route namespace and base.
	 */
	public const NAMESPACE = 'jcore-siirto/v1';
	public const BASE      = 'source';

	/**
	 * Accepted clock difference between the sites, in seconds.
	 */
	private const MAX_SKEW = 300;

	/**
	 * Failed requests per IP and hour before the IP is refused outright.
	 */
	private const MAX_IP_FAILURES = 30;

	/**
	 * Most entries returned by one file listing.
	 */
	private const MAX_LIST = 5000;

	/**
	 * Most files read in one request.
	 */
	private const MAX_READ = 1000;

	/**
	 * Largest file data response, in bytes. The target asks for less when
	 * its connection is slow; see File_Importer.
	 */
	public const MAX_CHUNK = 32 * MB_IN_BYTES;

	/**
	 * Seconds a scan or listing request may spend walking the disk.
	 */
	private const WALK_SECONDS = 8.0;

	/**
	 * What this version of the protocol can do. The target checks these, so
	 * a mismatched pair of plugin versions fails with a clear message.
	 */
	public const FEATURES = array( 'scan', 'files', 'deflate' );

	/**
	 * Optional abilities, reported by hello but not required of the source.
	 * `parallel`: requests within the replay window may arrive out of order.
	 */
	public const OPTIONAL = array( 'parallel' );

	/**
	 * Extensions of formats that are already compressed, so deflating them
	 * again costs time and saves nothing.
	 */
	private const COMPRESSED = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'mp4', 'm4v', 'mov', 'webm', 'mkv', 'avi', 'mp3', 'm4a', 'aac', 'ogg', 'oga', 'ogv', 'opus', 'flac', 'zip', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar', 'pdf', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp', 'woff', 'woff2', 'jar', 'apk', 'epub' );

	/**
	 * Most rows returned by one rows request.
	 */
	private const MAX_ROWS = 20000;

	/**
	 * Scope each action needs. `null` means any valid key.
	 */
	private const ACTIONS = array(
		'hello'  => null,
		'scan'   => 'files',
		'files'  => 'files',
		'read'   => 'files',
		'schema' => 'database',
		'rows'   => 'database',
		'finish' => null,
	);

	/**
	 * The key that authenticated the current request.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $key = null;

	/**
	 * The request authorize() accepted.
	 *
	 * @var \WP_REST_Request|null
	 */
	private ?\WP_REST_Request $request = null;

	/**
	 * Whether the last read_files() payload was mostly already-compressed files.
	 *
	 * @var bool
	 */
	private bool $incompressible = false;

	/**
	 * Registers the routes, but only while a key might be valid.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		if ( ! Keys::window_open() ) {
			return;
		}

		register_rest_route(
			self::NAMESPACE,
			'/' . self::BASE . '/(?P<action>' . implode( '|', array_keys( self::ACTIONS ) ) . ')',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'dispatch' ),
				// Not a WordPress login: authorize() verifies the request signature.
				'permission_callback' => array( $this, 'authorize' ),
			)
		);

		add_filter( 'rest_pre_serve_request', array( $this, 'serve_raw' ), 10, 4 );
	}

	/**
	 * Verifies a request. Runs before any action.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return true|\WP_Error
	 */
	public function authorize( \WP_REST_Request $request ) {
		// WordPress runs permission callbacks again after dispatch to build
		// the Allow header. The sequence number is spent by then, so repeat
		// the earlier verdict instead of verifying twice.
		if ( $request === $this->request ) {
			return true;
		}

		if ( is_multisite() ) {
			return $this->deny( 'Multisite is not supported.', '', 400 );
		}

		if ( ! is_ssl() && ! self::allow_http() ) {
			return $this->deny( 'HTTPS is required.', '', 403 );
		}

		$ip_key = 'jcore_siirto_fail_' . md5( Log::ip() );
		if ( (int) get_transient( $ip_key ) >= self::MAX_IP_FAILURES ) {
			return new \WP_Error( 'jcore_siirto_rate_limited', 'Too many failed requests.', array( 'status' => 429 ) );
		}

		$key_id    = (string) $request->get_header( 'x-siirto-key' );
		$client_id = (string) $request->get_header( 'x-siirto-client' );
		$seq       = (int) $request->get_header( 'x-siirto-seq' );
		$time      = (int) $request->get_header( 'x-siirto-time' );
		$signature = (string) $request->get_header( 'x-siirto-signature' );

		$key = Keys::find_active( $key_id );
		if ( null === $key ) {
			return $this->fail( $ip_key, 'Unknown, expired or revoked key.', $key_id );
		}

		if ( ! preg_match( '/^[a-f0-9]{32}$/', $client_id ) || $seq < 1 ) {
			return $this->fail( $ip_key, 'Malformed request.', $key_id );
		}

		if ( abs( time() - $time ) > self::MAX_SKEW ) {
			return $this->fail( $ip_key, 'Request timestamp out of range. Check both servers\' clocks.', $key_id );
		}

		$expected = Crypto::sign(
			$key['secret'],
			Crypto::canonical( $request->get_route(), $key_id, $client_id, $seq, $time, $request->get_body() )
		);

		if ( ! hash_equals( $expected, $signature ) ) {
			Keys::record_failure( $key_id );

			return $this->fail( $ip_key, 'Invalid signature.', $key_id );
		}

		if ( ! Keys::bind( $key_id, $client_id ) ) {
			return $this->fail( $ip_key, 'Key is already in use by another target site.', $key_id );
		}

		if ( ! Keys::consume_seq( $key_id, $seq ) ) {
			return $this->fail( $ip_key, 'Replayed or out-of-order request.', $key_id );
		}

		$action = (string) $request['action'];
		$scope  = self::ACTIONS[ $action ] ?? null;
		if ( ! array_key_exists( $action, self::ACTIONS ) || ( null !== $scope && ! in_array( $scope, $key['scopes'], true ) ) ) {
			return $this->deny( 'This key does not allow that.', $key_id, 403 );
		}

		$this->key     = $key;
		$this->request = $request;

		return true;
	}

	/**
	 * Runs the requested action and seals its result.
	 *
	 * @param \WP_REST_Request $request Request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function dispatch( \WP_REST_Request $request ) {
		$params = json_decode( $request->get_body(), true );
		$params = is_array( $params ) ? $params : array();
		$action = (string) $request['action'];

		// The target picks the cipher from what hello reported. Checked before
		// the action runs, so a request this site can't answer changes nothing.
		$cipher = (string) ( $params['_cipher'] ?? Crypto::XCHACHA );
		if ( ! in_array( $cipher, Crypto::ciphers(), true ) ) {
			return new \WP_Error( 'jcore_siirto_cipher', 'Unsupported cipher.', array( 'status' => 400 ) );
		}

		try {
			switch ( $action ) {
				case 'hello':
					$payload = (string) wp_json_encode( $this->hello() );
					break;
				case 'scan':
					$payload = (string) wp_json_encode( $this->scan( $params ) );
					break;
				case 'files':
					$payload = (string) wp_json_encode( $this->list_files( $params ) );
					break;
				case 'read':
					$payload = $this->read_files( $params, $cipher );
					break;
				case 'schema':
					$payload = (string) wp_json_encode( $this->schema( (string) ( $params['table'] ?? '' ) ) );
					break;
				case 'rows':
					$payload = (string) wp_json_encode( $this->rows( $params ) );
					break;
				default:
					Keys::revoke( $this->key['id'], 'Target reported the migration finished.' );
					$payload = (string) wp_json_encode( array( 'ok' => true ) );
			}
		} catch ( \RuntimeException $e ) {
			return new \WP_Error( 'jcore_siirto_source_error', $e->getMessage(), array( 'status' => 400 ) );
		}

		if ( 'hello' === $action ) {
			Log::add( 'source', 'hello', 'Target site read site information.', $this->key['id'] );
		}

		if ( 'deflate' === ( $params['_enc'] ?? '' ) ) {
			$payload = 'read' === $action && $this->incompressible ? 'R' . $payload : self::deflate( $payload );
		}

		$context = $this->key['id'] . "\n" . (int) $request->get_header( 'x-siirto-seq' ) . "\n" . $request->get_route();

		try {
			$sealed = Crypto::seal( $this->key['secret'], $payload, $context, $cipher );
		} catch ( \RuntimeException $e ) {
			return new \WP_Error( 'jcore_siirto_source_error', $e->getMessage(), array( 'status' => 500 ) );
		}

		$response = new \WP_REST_Response( $sealed, 200 );
		$response->header( 'Content-Type', 'application/octet-stream' );
		$response->header( 'Cache-Control', 'no-store, private' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );

		return $response;
	}

	/**
	 * Sends sealed responses as raw bytes instead of JSON.
	 *
	 * @param bool              $served  Whether the request was already served.
	 * @param \WP_HTTP_Response $result  Result.
	 * @param \WP_REST_Request  $request Request.
	 *
	 * @return bool
	 */
	public function serve_raw( $served, $result, $request ): bool {
		if ( $served || ! str_starts_with( $request->get_route(), '/' . self::NAMESPACE . '/' . self::BASE . '/' ) ) {
			return (bool) $served;
		}

		if ( 200 !== $result->get_status() || ! is_string( $result->get_data() ) ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Encrypted binary payload, not HTML.
		echo $result->get_data();

		return true;
	}

	/**
	 * Describes the site so the target can plan the migration.
	 *
	 * @return array<string, mixed>
	 */
	private function hello(): array {
		global $wpdb, $wp_version;

		$uploads = wp_get_upload_dir();

		$roots = array();
		foreach ( Roots::ALL as $root ) {
			if ( null !== Roots::dir( $root ) ) {
				$roots[] = $root;
			}
		}

		return array(
			'protocol' => Crypto::VERSION,
			'plugin'   => JCORE_SIIRTO_VERSION,
			'name'     => get_bloginfo( 'name' ),
			'wp'       => $wp_version,
			'php'      => PHP_VERSION,
			'db'       => $wpdb->db_server_info(),
			'home'     => home_url(),
			'siteurl'  => site_url(),
			'uploads'  => array(
				'url'  => $uploads['baseurl'],
				'path' => $uploads['basedir'],
			),
			'paths'    => array(
				'abspath' => untrailingslashit( ABSPATH ),
				'content' => untrailingslashit( WP_CONTENT_DIR ),
			),
			'prefix'   => $wpdb->prefix,
			'scopes'   => array_values( $this->key['scopes'] ),
			'roots'    => in_array( 'files', $this->key['scopes'], true ) ? $roots : array(),
			'tables'   => in_array( 'database', $this->key['scopes'], true ) ? self::tables() : array(),
			'sodium'   => extension_loaded( 'sodium' ),
			'ciphers'  => Crypto::ciphers(),
			'features' => array_merge( self::FEATURES, self::OPTIONAL ),
		);
	}

	/**
	 * Counts files and bytes under each top-level entry of a root, so the
	 * target can show what there is before anything is copied.
	 *
	 * @param array<string, mixed> $params `root`, `cursor`.
	 *
	 * @return array<string, mixed> `entries` (name => [files, bytes, is_dir]) for this
	 *                              slice of the walk, and the `cursor` to continue from.
	 */
	private function scan( array $params ): array {
		$root    = (string) ( $params['root'] ?? '' );
		$entries = array();
		$walker  = new Walker( $root, array(), microtime( true ) + self::walk_seconds(), PHP_INT_MAX );

		$cursor = $walker->run(
			self::cursor( $params ),
			static function ( string $rel, bool $is_dir, int $size ) use ( &$entries ): void {
				$parts = explode( '/', $rel, 2 );
				$top   = $parts[0];

				$entries[ $top ] ??= array( 0, 0, $is_dir || isset( $parts[1] ) );
				if ( ! $is_dir ) {
					++$entries[ $top ][0];
					$entries[ $top ][1] += $size;
				}
			}
		);

		return array(
			'entries' => $entries,
			'skipped' => count( $walker->skipped ),
			'cursor'  => $cursor,
		);
	}

	/**
	 * Lists the files of a root, across directories, from a cursor.
	 *
	 * @param array<string, mixed> $params `root`, `cursor`, `skip` (top-level names to leave out).
	 *
	 * @return array<string, mixed> `files` as [path, size, mtime], directories with
	 *                              nothing in them as [path, -1, 0], `skipped` and `cursor`.
	 */
	private function list_files( array $params ): array {
		$root  = (string) ( $params['root'] ?? '' );
		$skip  = array_map( 'strval', (array) ( $params['skip'] ?? array() ) );
		$files = array();

		$walker = new Walker( $root, $skip, microtime( true ) + self::walk_seconds(), self::MAX_LIST );
		$cursor = $walker->run(
			self::cursor( $params ),
			static function ( string $rel, bool $is_dir, int $size, int $mtime ) use ( &$files ): void {
				$files[] = $is_dir ? array( $rel, -1, 0 ) : array( $rel, $size, $mtime );
			}
		);

		return array(
			'files'   => $files,
			'skipped' => $walker->skipped,
			'cursor'  => $cursor,
		);
	}

	/**
	 * Reads and validates a walk cursor from request parameters.
	 *
	 * @param array<string, mixed> $params Parameters.
	 *
	 * @return string[]
	 *
	 * @throws \RuntimeException On a malformed cursor.
	 */
	private static function cursor( array $params ): array {
		$cursor = array_map( 'strval', (array) ( $params['cursor'] ?? array() ) );

		if ( array() !== $cursor && ! Roots::valid_relative( implode( '/', $cursor ) ) ) {
			throw new \RuntimeException( 'Invalid cursor.' );
		}

		return $cursor;
	}

	/**
	 * Seconds one walk may take, kept well inside PHP's time limit.
	 *
	 * @return float
	 */
	private static function walk_seconds(): float {
		$limit = (int) ini_get( 'max_execution_time' );

		return $limit > 0 ? min( self::WALK_SECONDS, $limit / 3 ) : self::WALK_SECONDS;
	}

	/**
	 * Compresses a payload when that makes it smaller. The first byte says
	 * which: `D` for deflated, `R` for raw.
	 *
	 * @param string $payload Payload.
	 *
	 * @return string
	 */
	private static function deflate( string $payload ): string {
		$deflated = function_exists( 'gzdeflate' ) ? gzdeflate( $payload, 1 ) : false;

		return false !== $deflated && strlen( $deflated ) < strlen( $payload ) ? 'D' . $deflated : 'R' . $payload;
	}

	/**
	 * Reads file contents, whole or in byte ranges.
	 *
	 * The result is a sequence of frames: a 4-byte big-endian header length,
	 * a JSON header, then the bytes the header announces.
	 *
	 * @param array<string, mixed> $params `files`: list of `root`, `path`, `offset`, `length`.
	 * @param string               $cipher Cipher the response will be sealed with.
	 *
	 * @return string
	 */
	private function read_files( array $params, string $cipher ): string {
		$budget     = min( self::chunk_size( $cipher ), max( 64 * KB_IN_BYTES, (int) ( $params['max'] ?? PHP_INT_MAX ) ) );
		$out        = '';
		$files      = is_array( $params['files'] ?? null ) ? array_slice( $params['files'], 0, self::MAX_READ ) : array();
		$compressed = 0;
		$bases      = array();

		foreach ( $files as $file ) {
			if ( $budget <= 0 ) {
				break;
			}

			$root   = (string) ( $file['root'] ?? '' );
			$rel    = (string) ( $file['path'] ?? '' );
			$offset = max( 0, (int) ( $file['offset'] ?? 0 ) );
			$header = array(
				'root'   => $root,
				'path'   => $rel,
				'offset' => $offset,
			);
			$data   = '';

			$bases[ $root ] ??= (string) Roots::dir( $root );

			$full = '' === $bases[ $root ] ? null : Roots::resolve( $root, $rel, $bases[ $root ] );
			if ( '' === $rel || null === $full || ! is_file( $full ) || Roots::is_excluded( $root, $rel, false ) ) {
				$header['error'] = 'not available';
			} else {
				$size   = (int) filesize( $full );
				$length = min( max( 0, (int) ( $file['length'] ?? $size ) ), max( 0, $size - $offset ), $budget );

				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming a byte range; WP_Filesystem can't.
				$handle = fopen( $full, 'rb' );
				if ( false === $handle ) {
					$header['error'] = 'unreadable';
				} else {
					if ( $length > 0 && 0 === fseek( $handle, $offset ) ) {
						$remaining = $length;
						while ( $remaining > 0 && ! feof( $handle ) ) {
							// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- See above.
							$chunk = fread( $handle, $remaining );
							if ( false === $chunk || '' === $chunk ) {
								break;
							}
							$data      .= $chunk;
							$remaining -= strlen( $chunk );
						}
					}
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.
					fclose( $handle );

					$header['size']  = $size;
					$header['mtime'] = (int) filemtime( $full );
				}
			}

			if ( in_array( strtolower( pathinfo( $rel, PATHINFO_EXTENSION ) ), self::COMPRESSED, true ) ) {
				$compressed += strlen( $data );
			}

			$header['length'] = strlen( $data );
			$json             = (string) wp_json_encode( $header );
			$out             .= pack( 'N', strlen( $json ) ) . $json . $data;
			$budget          -= max( 1, strlen( $data ) );
		}

		$this->incompressible = $compressed > 0.9 * strlen( $out );

		return $out;
	}

	/**
	 * Describes a table.
	 *
	 * @param string $table Table name.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws \RuntimeException If the table isn't one this site exports.
	 */
	private function schema( string $table ): array {
		global $wpdb;

		$info = self::tables()[ $table ] ?? null;
		if ( null === $info ) {
			throw new \RuntimeException( 'Table not available.' );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- SHOW CREATE TABLE only reads the schema, for export.
		$create = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $table ), ARRAY_N );

		return array(
			'create'  => is_array( $create ) ? (string) $create[1] : '',
			'columns' => self::columns( $table ),
			'pk'      => self::primary_key( $table ),
			'avg_row' => $info['avg_row'],
		);
	}

	/**
	 * Returns one batch of rows.
	 *
	 * Tables with a single-column primary key are paged by key (fast at any
	 * depth); others by offset.
	 *
	 * @param array<string, mixed> $params `table`, `after`, `offset`, `limit`, `skip_transients`.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws \RuntimeException If the table isn't one this site exports.
	 */
	private function rows( array $params ): array {
		global $wpdb;

		$table = (string) ( $params['table'] ?? '' );
		$info  = self::tables()[ $table ] ?? null;
		if ( null === $info ) {
			throw new \RuntimeException( 'Table not available.' );
		}

		$columns = self::columns( $table );
		$pk      = self::primary_key( $table );
		$limit   = max( 1, min( self::MAX_ROWS, self::row_budget( $info['avg_row'] ), (int) ( $params['limit'] ?? 500 ) ) );
		$offset  = max( 0, (int) ( $params['offset'] ?? 0 ) );
		$keyset  = 1 === count( $pk );

		$binary = array();
		foreach ( $columns as $index => $column ) {
			$binary[ $index ] = (bool) preg_match( '/blob|binary|bit\b|geometry|point|polygon|linestring/i', $column['type'] );
		}

		$pk_index  = $keyset ? array_search( $pk[0], array_column( $columns, 'name' ), true ) : false;
		$pk_binary = false !== $pk_index && $binary[ $pk_index ];

		// The last key of the previous page. Binary keys travel base64-encoded,
		// like binary values, as JSON can't carry their bytes.
		$after = $params['after'] ?? null;
		if ( is_array( $after ) ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary key from JSON.
			$after = base64_decode( (string) ( $after['b'] ?? '' ), true );
			if ( false === $after ) {
				throw new \RuntimeException( 'Invalid page position.' );
			}
		} elseif ( null !== $after ) {
			$after = (string) $after;
		}

		$where = array( '1=1' );
		$args  = array( $table );

		if ( $wpdb->prefix . 'options' === $table ) {
			// This plugin's own options never leave the site: they include the
			// state that decides whether these endpoints exist.
			$where[] = 'option_name NOT LIKE %s';
			$args[]  = $wpdb->esc_like( Database::NAME_PREFIX ) . '%';

			if ( ! empty( $params['skip_transients'] ) ) {
				$where[] = 'option_name NOT LIKE %s AND option_name NOT LIKE %s';
				$args[]  = $wpdb->esc_like( '_transient_' ) . '%';
				$args[]  = $wpdb->esc_like( '_site_transient_' ) . '%';
			}
		}

		if ( $keyset && null !== $after ) {
			// Compare binary keys as bytes; a string literal would be read in
			// the connection's character set.
			$where[] = $pk_binary ? '%i > UNHEX(%s)' : '%i > %s';
			$args[]  = $pk[0];
			$args[]  = $pk_binary ? bin2hex( $after ) : $after;
		}

		$sql = 'SELECT * FROM %i WHERE ' . implode( ' AND ', $where );

		if ( array() !== $pk ) {
			$sql .= ' ORDER BY ' . implode( ', ', array_fill( 0, count( $pk ), '%i' ) );
			$args = array_merge( $args, $pk );
		}

		$sql   .= ' LIMIT %d';
		$args[] = $limit;

		if ( ! $keyset ) {
			$sql   .= ' OFFSET %d';
			$args[] = $offset;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Exporting rows; the query is assembled from placeholders only.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_N );
		if ( ! is_array( $rows ) ) {
			throw new \RuntimeException( esc_html( 'Query failed: ' . $wpdb->last_error ) );
		}

		$last = null;

		foreach ( $rows as $r => $row ) {
			if ( false !== $pk_index ) {
				$last = $row[ $pk_index ];
			}

			foreach ( $row as $c => $value ) {
				if ( null !== $value && ( $binary[ $c ] || 1 !== preg_match( '//u', $value ) ) ) {
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary column value in JSON.
					$rows[ $r ][ $c ] = array( 'b' => base64_encode( $value ) );
				}
			}
		}

		if ( null !== $last && ( $pk_binary || 1 !== preg_match( '//u', $last ) ) ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary key in JSON.
			$last = array( 'b' => base64_encode( $last ) );
		}

		return array(
			'rows'   => $rows,
			'after'  => $last,
			'offset' => $offset + count( $rows ),
			'done'   => count( $rows ) < $limit,
		);
	}

	/**
	 * Returns the tables this site exports: base tables with the site's prefix,
	 * except the plugin's own and leftovers of earlier migrations.
	 *
	 * @return array<string, array{rows: int, bytes: int, avg_row: int}>
	 */
	public static function tables(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Listing tables for export.
		$status = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ), ARRAY_A );

		$tables = array();
		foreach ( is_array( $status ) ? $status : array() as $row ) {
			$name = (string) $row['Name'];

			if ( null === $row['Engine'] || ! str_starts_with( $name, $wpdb->prefix ) ) {
				continue;
			}

			if ( str_starts_with( $name, $wpdb->prefix . Database::NAME_PREFIX ) ) {
				continue;
			}

			$tables[ $name ] = array(
				'rows'    => (int) $row['Rows'],
				'bytes'   => (int) $row['Data_length'] + (int) $row['Index_length'],
				'avg_row' => (int) $row['Avg_row_length'],
			);
		}

		return $tables;
	}

	/**
	 * Column names and types, in table order.
	 *
	 * @param string $table Table name.
	 *
	 * @return array<int, array{name: string, type: string, extra: string}>
	 */
	private static function columns( string $table ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading the schema for export.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A );

		return array_map(
			static fn( array $row ): array => array(
				'name'  => (string) $row['Field'],
				'type'  => (string) $row['Type'],
				'extra' => (string) $row['Extra'],
			),
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * Primary key columns, in key order.
	 *
	 * @param string $table Table name.
	 *
	 * @return string[]
	 */
	private static function primary_key( string $table ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading the schema for export.
		$keys = $wpdb->get_results( $wpdb->prepare( "SHOW KEYS FROM %i WHERE Key_name = 'PRIMARY'", $table ), ARRAY_A );
		$keys = is_array( $keys ) ? $keys : array();

		usort( $keys, static fn( $a, $b ) => (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index'] );

		return array_map( static fn( array $row ): string => (string) $row['Column_name'], $keys );
	}

	/**
	 * Bytes of memory left under the PHP limit.
	 *
	 * @return int A generous figure when there is no limit.
	 */
	private static function free_memory(): int {
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );

		return $limit > 0 ? $limit - memory_get_usage() : 1024 * MB_IN_BYTES;
	}

	/**
	 * Most rows one rows request can hold in memory.
	 *
	 * WordPress keeps every row as an object and again as an array, and the JSON,
	 * compressed and encrypted copies follow, so a row costs several times its
	 * size plus a fixed overhead. Half the free memory goes to that.
	 *
	 * @param int $avg_row Average row length the table status reports.
	 *
	 * @return int
	 */
	private static function row_budget( int $avg_row ): int {
		return max( 100, intdiv( intdiv( self::free_memory(), 2 ), 6 * max( 64, $avg_row ) + KB_IN_BYTES ) );
	}

	/**
	 * Most bytes of file data in one response.
	 *
	 * A response is held in memory several times over (read, compressed,
	 * encrypted), so the size follows the memory limit: up to MAX_CHUNK where
	 * there is room, less on tight hosts. With the pure-PHP XChaCha20-Poly1305
	 * fallback it stays at 1 MB, as that takes seconds per megabyte.
	 *
	 * @param string $cipher Cipher the responses are sealed with.
	 * @param int    $share  How many responses are held at once. The HTTP
	 *                       library keeps several copies of each response it
	 *                       receives, so each gets its own share of memory.
	 *
	 * @return int
	 */
	public static function chunk_size( string $cipher = Crypto::XCHACHA, int $share = 1 ): int {
		if ( ! Crypto::is_fast( $cipher ) ) {
			return MB_IN_BYTES;
		}

		return (int) max( MB_IN_BYTES, min( self::MAX_CHUNK, intdiv( self::free_memory(), 6 * max( 1, $share ) ) ) );
	}

	/**
	 * Whether plain HTTP is allowed, for local development only.
	 *
	 * @return bool
	 */
	public static function allow_http(): bool {
		return defined( 'JCORE_SIIRTO_ALLOW_HTTP' ) && true === JCORE_SIIRTO_ALLOW_HTTP;
	}

	/**
	 * Logs and counts a failed request.
	 *
	 * @param string $ip_key Transient counting this IP's failures.
	 * @param string $reason Logged reason.
	 * @param string $key_id Key ID from the request.
	 *
	 * @return \WP_Error
	 */
	private function fail( string $ip_key, string $reason, string $key_id ): \WP_Error {
		set_transient( $ip_key, (int) get_transient( $ip_key ) + 1, HOUR_IN_SECONDS );

		return $this->deny( $reason, preg_match( '/^[a-f0-9]{32}$/', $key_id ) ? $key_id : '', 403 );
	}

	/**
	 * Logs a refused request and returns the error.
	 *
	 * @param string $reason Logged reason.
	 * @param string $key_id Key ID, if known.
	 * @param int    $status HTTP status.
	 *
	 * @return \WP_Error
	 */
	private function deny( string $reason, string $key_id, int $status ): \WP_Error {
		Log::add( 'source', 'denied', $reason, $key_id );

		// The reasons carry no secrets, and the target's administrator needs
		// them to fix things like clock skew or a key used elsewhere.
		return new \WP_Error( 'jcore_siirto_denied', $reason, array( 'status' => $status ) );
	}
}
