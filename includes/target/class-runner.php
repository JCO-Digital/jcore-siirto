<?php
/**
 * Drives a migration forward in short, resumable steps.
 *
 * @package Jcore\Siirto
 */

namespace Jcore\Siirto\Target;

use Jcore\Siirto\Checks;
use Jcore\Siirto\Crypto;
use Jcore\Siirto\Log;
use Jcore\Siirto\Roots;
use Jcore\Siirto\Source\Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Starts a job and advances it one time-boxed step per admin request.
 *
 * The admin screen calls step() in a loop. Nothing depends on WP-Cron or on a
 * single long request, so the migration works on hosts with short execution
 * limits, and closing the tab simply pauses it.
 */
final class Runner {

	/**
	 * Consecutive transport failures tolerated before the job stops.
	 */
	private const MAX_RETRIES = 5;

	/**
	 * Consecutive steps cut off by a PHP fatal error before the job stops.
	 * Each one lowers the load (see throttle()), so the last tries run with
	 * single, small reads.
	 */
	private const MAX_FATALS = 6;

	/**
	 * Highest throttle level: reads and row batches at 1/16 of normal.
	 */
	private const MAX_THROTTLE = 4;

	/**
	 * ID of the job a step is advancing, for the shutdown handler; 0 when no
	 * step is under way.
	 *
	 * @var int
	 */
	private static int $stepping = 0;

	/**
	 * Most unticked names of a root sent to the source in full.
	 */
	private const SEND_SKIP = 1000;

	/**
	 * Seconds one step keeps working before it reports back, so the progress
	 * shown in the browser moves every few seconds. A unit of work already
	 * under way finishes first, so steps run somewhat longer than this.
	 */
	private const STEP_SECONDS = 4.0;

	/**
	 * Table names that are safe to use as identifiers after prefixing.
	 */
	private const TABLE_SUFFIX = '/^[A-Za-z0-9_$]{1,50}$/';

	/**
	 * Connects to the source and stores what it reports.
	 *
	 * @param Job $job A new job.
	 *
	 * @return void
	 *
	 * @throws \RuntimeException If the source can't be used.
	 */
	public static function connect( Job $job ): void {
		$hello = ( new Client( $job ) )->json( 'hello' );

		if ( Crypto::VERSION !== ( $hello['protocol'] ?? '' ) ) {
			throw new \RuntimeException( esc_html__( 'The source site runs an incompatible version of JCORE Siirto. Update the plugin on both sites.', 'jcore-siirto' ) );
		}

		foreach ( array( 'home', 'siteurl', 'prefix' ) as $field ) {
			if ( ! is_string( $hello[ $field ] ?? null ) || '' === $hello[ $field ] ) {
				throw new \RuntimeException( esc_html__( 'The source site sent incomplete information.', 'jcore-siirto' ) );
			}
		}

		if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $hello['prefix'] ) ) {
			throw new \RuntimeException( esc_html__( 'The source site uses an unsupported table prefix.', 'jcore-siirto' ) );
		}

		if ( array() !== array_diff( Server::FEATURES, (array) ( $hello['features'] ?? array() ) ) ) {
			throw new \RuntimeException( esc_html__( 'The source site runs an older version of JCORE Siirto. Update the plugin on both sites to the same version.', 'jcore-siirto' ) );
		}

		$job->state['source'] = $hello;
		$job->state['cipher'] = Crypto::negotiate( array_map( 'strval', (array) ( $hello['ciphers'] ?? array() ) ), ! empty( $hello['sodium'] ) );

		// Offer the choices of the last migration from the same site, so a
		// migration can be repeated with a new key.
		$job->state['previous'] = Job::previous( (string) ( $job->state['key']['url'] ?? '' ), $job->id );

		// Count what each root holds before the administrator chooses, unless
		// files can't be copied anyway.
		$roots = (array) ( $hello['roots'] ?? array() );
		if ( array() !== $roots && Checks::target()['files'] ) {
			Scanner::init( $job, $roots );
			$job->status = 'scanning';
		} else {
			$job->status = 'connected';
		}

		$job->save();

		Log::add( 'target', 'connected', 'Connected to ' . $hello['home'] );
	}

	/**
	 * Continues a job with a new key from the same source.
	 *
	 * Keys are short-lived on purpose, and a long copy that was paused or
	 * interrupted can outlive its key. The new key must come from the site
	 * the job was copying from and allow what is left to copy. The old key is
	 * put back if the source can't be reached with the new one.
	 *
	 * @param Job                                            $job A connected or failed job.
	 * @param array{url: string, id: string, secret: string} $key Decoded key.
	 *
	 * @return void
	 *
	 * @throws \RuntimeException If the key is for another site or doesn't allow enough.
	 */
	public static function rekey( Job $job, array $key ): void {
		if ( ! $job->same_source( $key['url'] ) ) {
			throw new \RuntimeException( esc_html__( 'This key is for a different site than the one this migration copies from.', 'jcore-siirto' ) );
		}

		$source = (array) ( $job->state['source'] ?? array() );
		$old    = $job->state['key'];
		$job->replace_key( $key );

		try {
			$hello = ( new Client( $job ) )->json( 'hello' );

			if ( ( $hello['home'] ?? null ) !== ( $source['home'] ?? null ) || ( $hello['prefix'] ?? null ) !== ( $source['prefix'] ?? null ) ) {
				throw new \RuntimeException( esc_html__( 'The source site has changed since this migration started. Cancel it and start a new one.', 'jcore-siirto' ) );
			}

			$options = $job->state['options'] ?? null;
			$needed  = is_array( $options )
				? array_merge( array() !== ( $options['roots'] ?? array() ) ? array( 'files' ) : array(), ! empty( $options['database'] ) ? array( 'database' ) : array() )
				: (array) ( $source['scopes'] ?? array() );

			if ( array() !== array_diff( $needed, (array) ( $hello['scopes'] ?? array() ) ) ) {
				throw new \RuntimeException( esc_html__( 'The new key does not allow everything this migration copies. Create one with the same choices as before.', 'jcore-siirto' ) );
			}
		} catch ( \RuntimeException $e ) {
			$job->state['key'] = $old;
			throw $e;
		}

		Log::add( 'target', 'rekeyed', 'Continuing with a new key from ' . $key['url'] );
	}

	/**
	 * Puts a failed job back to work where it stopped. A table that was being
	 * copied starts again, as its last batch may be partly inserted.
	 *
	 * @param Job $job A failed job that hasn't started finalizing.
	 *
	 * @return void
	 *
	 * @throws \RuntimeException If the table can't be emptied.
	 */
	public static function reopen( Job $job ): void {
		$status = (string) ( $job->state['resume_status'] ?? 'running' );

		if ( 'running' === $status && 'database' === $job->phase ) {
			Db_Importer::restart_table( $job );
		}

		$job->status           = $status;
		$job->error            = '';
		$job->state['retries'] = 0;
		$job->state['fatals']  = 0;
	}

	/**
	 * Starts copying with the administrator's choices.
	 *
	 * @param Job                  $job     A connected job.
	 * @param array<string, mixed> $options `roots`, `skip` (top-level names per root), `database`,
	 *                                      `skip_executables`, `skip_transients`, `reuse_files`, `exclude`.
	 *
	 * @return void
	 *
	 * @throws \RuntimeException If nothing was selected.
	 */
	public static function start( Job $job, array $options ): void {
		global $wpdb;

		$source = $job->state['source'];
		$roots  = array_values( array_intersect( Roots::ALL, (array) ( $options['roots'] ?? array() ), (array) ( $source['roots'] ?? array() ) ) );
		$db     = ! empty( $options['database'] ) && in_array( 'database', (array) ( $source['scopes'] ?? array() ), true );

		// Only names the scan found count; a root with everything unticked
		// isn't copied at all.
		$scanned = $job->state['scan']['roots'] ?? array();
		$skip    = array();
		foreach ( $roots as $index => $root ) {
			$names         = array_map( 'strval', array_keys( $scanned[ $root ] ?? array() ) );
			$skip[ $root ] = array_values( array_intersect( $names, array_map( 'strval', (array) ( $options['skip'][ $root ] ?? array() ) ) ) );

			if ( array() !== $names && count( $skip[ $root ] ) === count( $names ) ) {
				unset( $roots[ $index ], $skip[ $root ] );
			}
		}
		$roots = array_values( $roots );

		if ( array() === $roots && ! $db ) {
			throw new \RuntimeException( esc_html__( 'Select something to migrate.', 'jcore-siirto' ) );
		}

		$exclude = array_values(
			array_filter(
				array_map( 'trim', (array) ( $options['exclude'] ?? array() ) ),
				static fn( $pattern ) => '' !== $pattern
			)
		);

		$uploads = wp_get_upload_dir();

		$job->state['options'] = array(
			'roots'            => $roots,
			'skip'             => $skip,
			'database'         => $db,
			'skip_executables' => ! empty( $options['skip_executables'] ),
			'skip_transients'  => ! empty( $options['skip_transients'] ),
			'reuse_files'      => ! empty( $options['reuse_files'] ),
			'exclude'          => $exclude, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- File patterns, not a query argument.
		);
		$job->state['target']  = array(
			'home'         => home_url(),
			'siteurl'      => site_url(),
			'abspath'      => untrailingslashit( ABSPATH ),
			'content'      => untrailingslashit( WP_CONTENT_DIR ),
			'uploads_path' => $uploads['basedir'],
			'uploads_url'  => $uploads['baseurl'],
			'prefix'       => $wpdb->prefix,
		);
		$job->state['tag']     = substr( Crypto::new_id(), 0, 6 );
		$job->state['stats']   = array();
		$job->state['skipped'] = array();
		$job->state['totals']  = Scanner::totals( $job, $roots, $skip );

		if ( array() !== $roots ) {
			$job->state['staging'] = Staging::create();
			// A long skip list goes to the source with every listing request.
			// Then only the folders are sent, which spare the source a walk;
			// the target leaves out the files itself.
			$send = array();
			foreach ( $skip as $root => $names ) {
				$send[ $root ] = count( $names ) <= self::SEND_SKIP
					? $names
					: array_values( array_filter( $names, static fn( string $name ): bool => ! empty( $scanned[ $root ][ $name ][2] ) ) );
			}

			File_Importer::init( $job, $roots, $send );
		}

		$tables = array();
		if ( $db ) {
			foreach ( array_keys( (array) ( $source['tables'] ?? array() ) ) as $table ) {
				$suffix = substr( (string) $table, strlen( $source['prefix'] ) );
				if ( str_starts_with( (string) $table, $source['prefix'] ) && preg_match( self::TABLE_SUFFIX, $suffix ) && strlen( $wpdb->prefix . $suffix ) <= 64 ) {
					$tables[] = (string) $table;
				} else {
					$job->skip( (string) $table, 'unsupported table name' );
				}
			}
		}
		Db_Importer::init( $job, $tables );

		foreach ( $tables as $table ) {
			$job->state['totals']['rows']     = (int) ( $job->state['totals']['rows'] ?? 0 ) + (int) ( $source['tables'][ $table ]['rows'] ?? 0 );
			$job->state['totals']['db_bytes'] = (int) ( $job->state['totals']['db_bytes'] ?? 0 ) + (int) ( $source['tables'][ $table ]['bytes'] ?? 0 );
		}

		// The scan lists every top-level entry, which with flat uploads can be
		// hundreds of thousands. Nothing needs it once the choice is made, and
		// the state is loaded and saved on every step.
		unset( $job->state['scan'], $job->state['previous'] );

		$job->status = 'running';
		$job->phase  = array() !== $roots ? 'files' : 'database';
		$job->save();

		Log::add( 'target', 'started', 'Copying ' . implode( ', ', array_merge( $roots, $db ? array( 'database' ) : array() ) ) . ' from ' . $source['home'] );
	}

	/**
	 * Advances a scanning or running job for a few seconds.
	 *
	 * @param Job $job The job.
	 *
	 * @return void
	 */
	public static function step( Job $job ): void {
		$status = $job->status;
		if ( ! in_array( $status, array( 'scanning', 'running' ), true ) || ! self::lock() ) {
			return;
		}

		// Finish the step and save progress even if the browser goes away,
		// for example when the computer driving the migration goes to sleep.
		ignore_user_abort( true );

		$started  = microtime( true );
		$deadline = $started + min( self::STEP_SECONDS, self::budget() );
		$client   = new Client( $job );

		self::watch( $job );

		try {
			while ( $status === $job->status && microtime( true ) < $deadline ) {
				if ( 'scanning' === $status ) {
					if ( ! Scanner::work( $job, $client ) ) {
						$job->status           = 'connected';
						$job->state['current'] = '';
					}
				} elseif ( 'files' === $job->phase ) {
					if ( ! ( new File_Importer( $job, $client ) )->work() ) {
						$job->phase = 'database';
					}
				} elseif ( ! ( new Db_Importer( $job, $client ) )->work() ) {
					$job->status           = 'ready';
					$job->phase            = '';
					$job->state['current'] = '';
					Log::add( 'target', 'staged', 'All selected data copied; waiting for confirmation.' );
				}

				$job->state['retries'] = 0;
				$job->state['fatals']  = 0;
				$job->error            = '';
			}
		} catch ( Remote_Exception $e ) {
			$job->state['retries'] = (int) ( $job->state['retries'] ?? 0 ) + 1;
			$job->error            = $e->getMessage();

			if ( $job->state['retries'] >= self::MAX_RETRIES || in_array( $e->getCode(), array( 401, 403, 404 ), true ) ) {
				self::fail( $job, $status, $e->getMessage() );
			}
		} catch ( \Throwable $e ) {
			self::fail( $job, $status, $e->getMessage() );
		}

		// Time spent copying, for the speed and time estimate.
		if ( 'running' === $status ) {
			$job->state['stats']['seconds'] = (float) ( $job->state['stats']['seconds'] ?? 0 ) + microtime( true ) - $started;
		}

		self::$stepping = 0;
		$job->save();
		self::unlock();
	}

	/**
	 * How far the load of each step is lowered after PHP fatal errors: reads
	 * in parallel and bytes per read are divided by 2 to this power.
	 *
	 * @param Job $job The job.
	 *
	 * @return int 0 to MAX_THROTTLE.
	 */
	public static function throttle( Job $job ): int {
		return max( 0, min( self::MAX_THROTTLE, (int) ( $job->state['throttle'] ?? 0 ) ) );
	}

	/**
	 * Arranges for a PHP fatal error during the step to be recorded.
	 *
	 * A fatal error, such as running out of memory or time, can't be caught,
	 * and without this the request ends with WordPress's generic "critical
	 * error" page while the job looks untouched. Then nobody learns what went
	 * wrong, and the next step fails the same way.
	 *
	 * @param Job $job The job being advanced.
	 *
	 * @return void
	 */
	private static function watch( Job $job ): void {
		static $registered = false;

		self::$stepping = $job->id;

		if ( ! $registered ) {
			$registered = true;
			register_shutdown_function( array( self::class, 'on_shutdown' ) );
		}
	}

	/**
	 * Shutdown handler: if a step was cut off by a fatal error, records the
	 * error and lowers the load so the next step can get through.
	 *
	 * @internal Public only so PHP can call it.
	 *
	 * @return void
	 */
	public static function on_shutdown(): void {
		$id = self::$stepping;
		if ( 0 === $id ) {
			return;
		}
		self::$stepping = 0;

		$error = error_get_last();
		if ( null === $error || ! in_array( $error['type'], array( E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_PARSE ), true ) ) {
			return;
		}

		// Room to finish: the error may have been running out of either.
		// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.IniSet.memory_limit_Disallowed -- Best effort.
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $limit > 0 ) {
			@ini_set( 'memory_limit', (string) ( $limit + 64 * MB_IN_BYTES ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 30 );
		}
		// phpcs:enable

		try {
			// The job as last saved, not as the step left it in memory: that
			// is consistent, and the step's unsaved work is done again.
			$job = Job::find( $id );
			if ( null === $job || ! in_array( $job->status, array( 'scanning', 'running' ), true ) ) {
				self::unlock();
				return;
			}

			$message = sprintf( 'PHP fatal error: %s (%s:%d)', self::first_line( (string) $error['message'] ), self::short_path( (string) $error['file'] ), (int) $error['line'] );

			$job->state['fatals']   = (int) ( $job->state['fatals'] ?? 0 ) + 1;
			$job->state['throttle'] = min( self::MAX_THROTTLE, self::throttle( $job ) + 1 );
			$job->error             = $message;

			Log::add( 'target', 'fatal', $message . ' Lowering the load to 1/' . ( 2 ** $job->state['throttle'] ) . '.' );

			if ( 'running' === $job->status && 'database' === $job->phase ) {
				// Rows of the batch, and of earlier batches of this step, may
				// already be in the table; the table starts again with
				// smaller batches.
				$db = &$job->state['db'];
				if ( isset( $db['limit'] ) ) {
					$db['limit'] = max( 1, intdiv( (int) $db['limit'], 2 ) );
				}
				unset( $db );
				Db_Importer::restart_table( $job );
			}

			if ( $job->state['fatals'] >= self::MAX_FATALS ) {
				self::fail( $job, $job->status, $message );
			}

			$job->save();
		} catch ( \Throwable $e ) {
			// Nothing more can be done in a dying request.
			unset( $e );
		}

		self::unlock();
	}

	/**
	 * First line of an error message; PHP appends a stack trace to uncaught ones.
	 *
	 * @param string $message Message.
	 *
	 * @return string
	 */
	private static function first_line( string $message ): string {
		return substr( explode( "\n", $message, 2 )[0], 0, 500 );
	}

	/**
	 * Path relative to the WordPress root, to keep messages short.
	 *
	 * @param string $file Absolute path.
	 *
	 * @return string
	 */
	private static function short_path( string $file ): string {
		$root = wp_normalize_path( ABSPATH );
		$file = wp_normalize_path( $file );

		return str_starts_with( $file, $root ) ? substr( $file, strlen( $root ) ) : $file;
	}

	/**
	 * Stops a job, remembering what it was doing so it can be resumed.
	 *
	 * @param Job    $job     The job.
	 * @param string $status  Status to resume into.
	 * @param string $message Error.
	 *
	 * @return void
	 */
	private static function fail( Job $job, string $status, string $message ): void {
		$job->state['resume_status'] = $status;
		$job->status                 = 'failed';
		$job->error                  = $message;
		Log::add( 'target', 'failed', $message );
	}

	/**
	 * Seconds of work per step, leaving headroom below the PHP time limit.
	 *
	 * @return float
	 */
	public static function budget(): float {
		if ( function_exists( 'set_time_limit' ) ) {
			// Best effort, and silenced because some hosts disable it; the
			// budget below still respects whatever limit is in force.
			// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged
			@set_time_limit( 120 );
		}

		$limit = (int) ini_get( 'max_execution_time' );

		return $limit > 0 ? max( 3.0, min( 20.0, $limit / 2 ) ) : 20.0;
	}

	/**
	 * Takes the per-site job lock, so two tabs can't step the same job.
	 *
	 * @return bool
	 */
	public static function lock(): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock.
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::lock_name() ) );
	}

	/**
	 * Releases the job lock.
	 *
	 * @return void
	 */
	public static function unlock(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) );
	}

	/**
	 * Lock name, unique per database and table prefix.
	 *
	 * @return string
	 */
	private static function lock_name(): string {
		global $wpdb;

		return 'jcore_siirto_' . substr( md5( DB_NAME . '|' . $wpdb->prefix ), 0, 16 );
	}
}
