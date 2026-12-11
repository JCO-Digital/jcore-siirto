<?php
/**
 * Copies files from the source into staging.
 *
 * @package Jcore\Siirto
 */

namespace Jcore\Siirto\Target;

use Jcore\Siirto\Crypto;
use Jcore\Siirto\Log;
use Jcore\Siirto\Roots;
use Jcore\Siirto\Source\Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lists each selected root a few thousand files at a time and downloads them
 * in batches.
 *
 * The source walks whole trees per listing request, so the number of requests
 * depends on the number of files and bytes, not on how many directories the
 * site has. Only the current page of the listing is kept in the job state.
 */
final class File_Importer {

	/**
	 * Most files requested in one read.
	 */
	private const FILES_PER_READ = 1000;

	/**
	 * Seconds one read should take. Reads are sized to it as the transfer
	 * goes, so a fast connection gets big reads that spread the fixed cost of
	 * a request, and a slow one gets small reads that keep progress moving and
	 * stay well inside the HTTP timeout.
	 */
	private const READ_SECONDS = 3.0;

	/**
	 * Size of the first read, before there is a measurement.
	 */
	private const FIRST_READ = 8 * MB_IN_BYTES;

	/**
	 * File reads sent at once, where the source accepts that. Several reads
	 * in flight hide the fixed cost of each request (connection, the
	 * source's WordPress bootstrap) and use more of a fast link.
	 */
	private const PARALLEL = 4;

	/**
	 * Roots in which executable files are skipped when the option is on. These
	 * hold uploaded content, where a PHP file is far more likely a backdoor
	 * than something the site needs.
	 */
	private const CONTENT_ROOTS = array( 'uploads', 'content' );

	/**
	 * Constructor.
	 *
	 * @param Job    $job    The job.
	 * @param Client $client Client for the source.
	 */
	public function __construct( private Job $job, private Client $client ) {
	}

	/**
	 * Prepares the copy of the selected roots.
	 *
	 * @param Job                     $job   The job.
	 * @param string[]                $roots Roots to copy. What to leave out of each
	 *                                       is read from the options; see skip().
	 * @param array<string, string[]> $send  Top-level names the source leaves out,
	 *                                       per root: all of those, or a part.
	 *
	 * @return void
	 */
	public static function init( Job $job, array $roots, array $send ): void {
		$job->state['files'] = array(
			'roots'   => array_map(
				static fn( string $root ): array => array( $root, array_values( $send[ $root ] ?? array() ) ),
				array_values( $roots )
			),
			'i'       => 0,
			'cursor'  => array(),
			'listed'  => false,
			'items'   => array(),
			'n'       => 0,
			'partial' => 0,
		);
	}

	/**
	 * Top-level names of a root left out. Read from the options, which hold
	 * the only copy: the list can have hundreds of thousands of names.
	 *
	 * @param string $root Root.
	 *
	 * @return string[]
	 */
	private function skip( string $root ): array {
		return array_map( 'strval', (array) ( $this->job->state['options']['skip'][ $root ] ?? array() ) );
	}

	/**
	 * Does one unit of work: list the next page, or download the next batch.
	 *
	 * @return bool Whether there is more to do.
	 */
	public function work(): bool {
		$files = &$this->job->state['files'];

		if ( $files['i'] >= count( $files['roots'] ) ) {
			return false;
		}

		if ( $files['n'] < count( $files['items'] ) ) {
			$this->download( $files );

			return true;
		}

		if ( $files['listed'] ) {
			++$files['i'];
			$files['cursor'] = array();
			$files['listed'] = false;
			$files['items']  = array();
			$files['n']      = 0;

			return true;
		}

		$this->list_page( $files );

		return true;
	}

	/**
	 * Fetches the next page of the current root's file list.
	 *
	 * @param array<string, mixed> $files File state.
	 *
	 * @return void
	 */
	private function list_page( array &$files ): void {
		$root = (string) $files['roots'][ $files['i'] ][0];
		$send = (array) ( $files['roots'][ $files['i'] ][1] ?? array() );
		$skip = $this->skip( $root );

		$this->job->state['current'] = $root . ( array() === $files['cursor'] ? '' : '/' . implode( '/', $files['cursor'] ) );

		$page = $this->client->json(
			'files',
			array(
				'root'   => $root,
				'cursor' => $files['cursor'],
				'skip'   => $send,
			)
		);

		$options    = $this->job->state['options'];
		$patterns   = $options['exclude'] ?? array();
		$staging    = (string) $this->job->staging_dir();
		$items      = array();
		$reuse_base = $this->reuse_base( $files, $root, $staging );
		$left_out   = array_flip( $skip );

		foreach ( (array) ( $page['files'] ?? array() ) as $entry ) {
			$rel  = (string) ( $entry[0] ?? '' );
			$size = (int) ( $entry[1] ?? 0 );
			$dir  = $size < 0;
			$top  = explode( '/', $rel, 2 )[0];

			// Re-check everything the source already checked: the target
			// decides for itself what it is willing to write.
			if ( '' === $rel || ! Roots::valid_relative( $rel ) ) {
				$this->skip_file( $root . '/' . $rel, 'invalid name', $size );
				continue;
			}

			// Unticked: the scan didn't count them. The source leaves out at
			// least the folders among them, and all of them when there are few.
			if ( isset( $left_out[ $top ] ) || Roots::is_excluded( $root, $rel, $dir ) ) {
				continue;
			}

			if ( Roots::matches_pattern( $root, $rel, $patterns ) ) {
				$this->skip_file( $root . '/' . $rel, 'excluded by pattern', $size );
				continue;
			}

			if ( $dir ) {
				Staging::mkdir( $staging, $root, $rel );
				continue;
			}

			if ( ! empty( $options['skip_executables'] ) && in_array( $root, self::CONTENT_ROOTS, true ) && Roots::is_executable( basename( $rel ) ) ) {
				$this->skip_file( $root . '/' . $rel, 'executable file in content', $size );
				continue;
			}

			$mtime = (int) ( $entry[2] ?? 0 );

			if ( null !== $reuse_base && $this->reuse( $root, $rel, $size, $mtime, $reuse_base, $staging ) ) {
				continue;
			}

			$items[] = array( $rel, max( 0, $size ), $mtime );
		}

		foreach ( (array) ( $page['skipped'] ?? array() ) as $skipped ) {
			$this->job->skip( $root . '/' . (string) ( $skipped[0] ?? '' ), 'source: ' . (string) ( $skipped[1] ?? '' ) );
		}

		$cursor = $page['cursor'] ?? null;

		$files['items']   = $items;
		$files['n']       = 0;
		$files['partial'] = 0;
		$files['listed']  = null === $cursor;
		$files['cursor']  = null === $cursor ? array() : array_map( 'strval', (array) $cursor );
	}

	/**
	 * Downloads the next batch of the current page.
	 *
	 * Plans up to PARALLEL consecutive reads, each a run of whole files or a
	 * byte range of a large one, sends them at once when the source allows
	 * it, and applies the answers strictly in order. If an answer covers less
	 * than planned, as when the source has less memory to spare, the reads
	 * after it no longer line up; they are dropped and asked for again.
	 *
	 * @param array<string, mixed> $files File state.
	 *
	 * @return void
	 *
	 * @throws \RuntimeException On a malformed response or a failed first read.
	 */
	private function download( array &$files ): void {
		$root     = (string) $files['roots'][ $files['i'] ][0];
		$staging  = (string) $this->job->staging_dir();
		$parallel = $this->parallel();
		$cap      = max( MB_IN_BYTES, Server::chunk_size( $this->job->cipher(), $parallel ) >> Runner::throttle( $this->job ) );
		$max      = max( MB_IN_BYTES, min( $cap, (int) ( $files['chunk'] ?? self::FIRST_READ ) ) );

		if ( $files['partial'] > 0 ) {
			$this->reconcile_partial( $files, $root, $staging );
		}

		$reads = $this->plan( $files, $root, $max, $parallel );
		$calls = array_map(
			static fn( array $read ): array => array(
				'files' => $read,
				'max'   => $max,
			),
			$reads
		);

		$this->job->state['current'] = $root . '/' . $reads[0][0]['path'];

		$started = microtime( true );
		$results = $this->client->call_many( 'read', $calls );
		$elapsed = microtime( true ) - $started;
		$filled  = 0;

		foreach ( $reads as $k => $read ) {
			$data = $results[ $k ] ?? null;

			if ( ! is_string( $data ) ) {
				// The first read failing is an error for the runner to retry;
				// a later one just ends this batch.
				if ( 0 === $k && $data instanceof \Throwable ) {
					throw $data;
				}
				break;
			}

			if ( strlen( $data ) >= 0.75 * $max ) {
				++$filled;
			}

			if ( ! $this->apply( $files, $root, $staging, $read, $data, 0 === $k ) ) {
				break;
			}
		}

		// Only reads that filled their budget say something about the
		// connection; ones cut short by the file count mostly measure overhead.
		// The reads run side by side, so a full one took about the whole time.
		// Grow or shrink at most twofold per batch so one odd request can't
		// swing it far.
		if ( $filled > 0 ) {
			$ideal          = (int) ( $max * self::READ_SECONDS / max( 0.05, $elapsed ) );
			$files['chunk'] = max( MB_IN_BYTES, min( $cap, 2 * $max, max( intdiv( $max, 2 ), $ideal ) ) );
		}
	}

	/**
	 * How many reads to send at once.
	 *
	 * @return int
	 */
	private function parallel(): int {
		$features = (array) ( $this->job->state['source']['features'] ?? array() );

		// With the pure-PHP cipher, decrypting is the bottleneck, and the
		// answers are decrypted one after the other anyway.
		if ( ! in_array( 'parallel', $features, true ) || ! Crypto::is_fast( $this->job->cipher() ) || ! Client::can_parallel() ) {
			return 1;
		}

		/**
		 * Filters how many file reads the target sends to the source at once.
		 *
		 * @param int $parallel Reads at once, 1 to 16.
		 */
		$parallel = max( 1, min( 16, (int) apply_filters( 'jcore_siirto_parallel_reads', self::PARALLEL ) ) );

		// Fewer at once after a step ran out of memory or time.
		return max( 1, $parallel >> Runner::throttle( $this->job ) );
	}

	/**
	 * Splits the next stretch of the current page into consecutive reads.
	 *
	 * @param array<string, mixed> $files    File state.
	 * @param string               $root     Current root.
	 * @param int                  $max      Bytes per read.
	 * @param int                  $parallel Most reads.
	 *
	 * @return array<int, array<int, array{root: string, path: string, offset: int, length: int}>>
	 */
	private function plan( array $files, string $root, int $max, int $parallel ): array {
		$count  = count( $files['items'] );
		$n      = (int) $files['n'];
		$offset = (int) $files['partial'];
		$reads  = array();

		for ( $k = 0; $k < $parallel && $n < $count; $k++ ) {
			$read   = array();
			$budget = $max;
			$last   = min( $count, $n + self::FILES_PER_READ );

			while ( $n < $last && $budget > 0 ) {
				list( $rel, $size ) = $files['items'][ $n ];
				$left               = max( 0, (int) $size - $offset );
				$take               = min( $left, $budget );
				$read[]             = array(
					'root'   => $root,
					'path'   => (string) $rel,
					'offset' => $offset,
					'length' => $take,
				);
				$budget            -= max( 1, $take );

				if ( $take < $left ) {
					// The rest of this file starts the next read.
					$offset += $take;
					break;
				}

				++$n;
				$offset = 0;
			}

			$reads[] = $read;
		}

		return $reads;
	}

	/**
	 * Writes one read's answer to staging and moves the position on.
	 *
	 * @param array<string, mixed>                                                    $files   File state.
	 * @param string                                                                  $root    Current root.
	 * @param string                                                                  $staging Staging directory.
	 * @param array<int, array{root: string, path: string, offset: int, length: int}> $read    What was asked for.
	 * @param string                                                                  $data    The answer.
	 * @param bool                                                                    $first   Whether this is the batch's first read, which must line up.
	 *
	 * @return bool Whether the answer covered everything asked for, so the next read lines up.
	 *
	 * @throws \RuntimeException On a malformed answer.
	 */
	private function apply( array &$files, string $root, string $staging, array $read, string $data, bool $first ): bool {
		$pos    = 0;
		$length = strlen( $data );

		foreach ( $read as $wanted ) {
			$current = $files['items'][ $files['n'] ] ?? null;

			// An earlier read covered less than planned.
			if ( null === $current || (string) $current[0] !== $wanted['path'] || (int) $files['partial'] !== $wanted['offset'] ) {
				return false;
			}

			if ( $pos >= $length ) {
				// The source stopped at its size budget; carry on next time.
				return false;
			}

			$header_length = unpack( 'N', substr( $data, $pos, 4 ) )[1] ?? 0;
			$header        = json_decode( substr( $data, $pos + 4, $header_length ), true );
			$pos          += 4 + $header_length;

			if ( ! is_array( $header ) || ( $header['root'] ?? null ) !== $root || ( $header['path'] ?? null ) !== $wanted['path'] || (int) ( $header['offset'] ?? -1 ) !== $wanted['offset'] ) {
				if ( $first ) {
					throw new \RuntimeException( esc_html__( 'The source sent files out of order.', 'jcore-siirto' ) );
				}
				return false;
			}

			$bytes = (int) ( $header['length'] ?? 0 );
			$chunk = substr( $data, $pos, $bytes );
			$pos  += $bytes;

			if ( strlen( $chunk ) !== $bytes ) {
				throw new \RuntimeException( esc_html__( 'The source sent a truncated file.', 'jcore-siirto' ) );
			}

			$listed_size = (int) $current[1];

			if ( isset( $header['error'] ) ) {
				$this->skip_file( $root . '/' . $wanted['path'], 'source: ' . (string) $header['error'], $listed_size - $wanted['offset'] );
				$this->advance( $files );
				continue;
			}

			Staging::write( $staging, $root, $wanted['path'], $wanted['offset'], $chunk );
			$this->job->count( 'bytes', $bytes );

			$size = (int) ( $header['size'] ?? 0 );
			$done = $wanted['offset'] + $bytes;

			if ( $done >= $size ) {
				Staging::touch( $staging, $root, $wanted['path'], (int) ( $header['mtime'] ?? 0 ) );
				$this->job->count( 'files' );
				$this->advance( $files );
			} elseif ( 0 === $bytes ) {
				$this->skip_file( $root . '/' . $wanted['path'], 'source returned no data', $size - $wanted['offset'] );
				$this->advance( $files );
			} else {
				$files['partial'] = $done;

				// Less than asked for: the source ran out of budget.
				if ( $bytes < $wanted['length'] ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Where to look for live files that can be reused in a root, or null if
	 * files aren't reused there.
	 *
	 * Reusing needs hard links, which only work within one file system. A
	 * root on another mount than the staging directory is downloaded in full,
	 * as copying it locally could take longer than a step may run.
	 *
	 * @param array<string, mixed> $files   File state.
	 * @param string               $root    Root.
	 * @param string               $staging Staging directory.
	 *
	 * @return string|null
	 */
	private function reuse_base( array &$files, string $root, string $staging ): ?string {
		if ( empty( $this->job->state['options']['reuse_files'] ) ) {
			return null;
		}

		$base = Roots::dir( $root );
		if ( null === $base ) {
			return null;
		}

		if ( ! isset( $files['reuse'][ $root ] ) ) {
			$here  = stat( $base );
			$there = stat( $staging );
			$same  = false !== $here && false !== $there && $here['dev'] === $there['dev'];

			$files['reuse'][ $root ] = $same;
			if ( ! $same ) {
				Log::add( 'target', 'reuse_unavailable', 'Files in ' . $root . ' are on another disk than the staging directory, so all of them are downloaded.' );
			}
		}

		return $files['reuse'][ $root ] ? $base : null;
	}

	/**
	 * Stages a file from the live site if it is the same as the source's:
	 * same size and same modification time. Migrations keep the source's
	 * modification times, so files copied by an earlier migration match.
	 *
	 * @param string $root    Root.
	 * @param string $rel     Path relative to the root.
	 * @param int    $size    Size on the source.
	 * @param int    $mtime   Modification time on the source.
	 * @param string $base    The root's live directory.
	 * @param string $staging Staging directory.
	 *
	 * @return bool Whether the file was staged and needs no download.
	 */
	private function reuse( string $root, string $rel, int $size, int $mtime, string $base, string $staging ): bool {
		if ( $mtime <= 0 ) {
			return false;
		}

		$live = Roots::resolve( $root, $rel, $base );
		if ( null === $live ) {
			return false;
		}

		$stat = stat( $live );
		if ( false === $stat || ! is_file( $live ) || $stat['size'] !== $size || $stat['mtime'] !== $mtime ) {
			return false;
		}

		if ( ! Staging::link( $staging, $root, $rel, $live ) ) {
			return false;
		}

		$this->job->count( 'files_reused' );
		$this->job->count( 'bytes_reused', $size );

		return true;
	}

	/**
	 * Brings a half-copied file back in line with the saved progress.
	 *
	 * Progress is saved at the end of each step, but chunks are written as
	 * they arrive. A step that is cut off in between, say by a timeout or a
	 * server restart, leaves more on disk than the saved state knows about.
	 * The extra bytes are cut off, as they are about to be fetched again. A
	 * file that is shorter than expected or gone is copied again from the
	 * start.
	 *
	 * @param array<string, mixed> $files   File state.
	 * @param string               $root    Current root.
	 * @param string               $staging Staging directory.
	 *
	 * @return void
	 */
	private function reconcile_partial( array &$files, string $root, string $staging ): void {
		$rel     = (string) $files['items'][ $files['n'] ][0];
		$partial = (int) $files['partial'];
		$have    = Staging::size( $staging, $root, $rel );

		if ( null === $have || $have < $partial ) {
			$this->job->count( 'bytes', -$partial );
			$files['partial'] = 0;
		} elseif ( $have > $partial ) {
			Staging::truncate( $staging, $root, $rel, $partial );
		}
	}

	/**
	 * Counts a file that won't be copied, so progress still reaches the end.
	 *
	 * @param string $what   Path for the report.
	 * @param string $reason Why.
	 * @param int    $size   Its size; negative for directories.
	 *
	 * @return void
	 */
	private function skip_file( string $what, string $reason, int $size ): void {
		if ( $size >= 0 ) {
			$this->job->count( 'files_skipped' );
			$this->job->count( 'bytes_skipped', $size );
		}

		$this->job->skip( $what, $reason );
	}

	/**
	 * Moves to the next file of the current page.
	 *
	 * @param array<string, mixed> $files File state.
	 *
	 * @return void
	 */
	private function advance( array &$files ): void {
		++$files['n'];
		$files['partial'] = 0;
	}
}
