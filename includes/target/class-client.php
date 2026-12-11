<?php
/**
 * Signed requests to a source site.
 *
 * @package Jcore\Siirto
 */

namespace Jcore\Siirto\Target;

use Jcore\Siirto\Crypto;
use Jcore\Siirto\Source\Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Talks to the source endpoints on behalf of a job.
 */
final class Client {

	/**
	 * Constructor.
	 *
	 * @param Job $job The job whose key and sequence counter are used.
	 */
	public function __construct( private Job $job ) {
	}

	/**
	 * Seconds a request may take.
	 */
	private const TIMEOUT = 120;

	/**
	 * Calls a source action and returns the decrypted response body.
	 *
	 * @param string               $action Action name.
	 * @param array<string, mixed> $params Parameters.
	 *
	 * @return string
	 *
	 * @throws Remote_Exception On any transport, HTTP or authentication failure.
	 */
	public function call( string $action, array $params = array() ): string {
		$request = $this->prepare( $action, $params );

		$response = wp_remote_post(
			$request['url'],
			array(
				'timeout'     => self::TIMEOUT,
				// A redirect would send the signed request somewhere the
				// administrator didn't choose.
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => $request['headers'],
				'body'        => $request['body'],
			)
		);

		if ( is_wp_error( $response ) ) {
			throw new Remote_Exception( esc_html( $response->get_error_message() ) );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = (string) wp_remote_retrieve_body( $response );
		unset( $response );
		self::collect_garbage();

		return $this->open_response( $request, $status, $body );
	}

	/**
	 * Calls one action several times at once and returns the decrypted
	 * bodies in the order the calls were given.
	 *
	 * Each call is signed with its own sequence number; the source accepts
	 * them in any order within its replay window. A failed call is returned
	 * as its exception, and nothing after it is used: callers apply the
	 * results in order and stop at the first that isn't a string.
	 *
	 * Falls back to one call at a time where the requests can't go out
	 * together, such as through a proxy, which only WordPress's own HTTP
	 * functions are set up for.
	 *
	 * @param string                           $action Action name.
	 * @param array<int, array<string, mixed>> $calls  Parameters of each call.
	 *
	 * @return array<int, string|Remote_Exception>
	 *
	 * @throws Remote_Exception Only internally; failures are returned, not thrown.
	 */
	public function call_many( string $action, array $calls ): array {
		$calls = array_values( $calls );

		if ( count( $calls ) < 2 || ! self::can_parallel() ) {
			$results = array();
			foreach ( $calls as $params ) {
				try {
					$results[] = $this->call( $action, $params );
				} catch ( Remote_Exception $e ) {
					$results[] = $e;
					break;
				}
			}

			return $results;
		}

		$requests = array();
		$prepared = array();
		foreach ( $calls as $i => $params ) {
			try {
				$prepared[ $i ] = $this->prepare( $action, $params );
			} catch ( Remote_Exception $e ) {
				return array( $e );
			}

			$requests[ $i ] = array(
				'url'     => $prepared[ $i ]['url'],
				'headers' => $prepared[ $i ]['headers'],
				'data'    => $prepared[ $i ]['body'],
				'type'    => \WpOrg\Requests\Requests::POST,
			);
		}

		$responses = \WpOrg\Requests\Requests::request_multiple(
			$requests,
			array(
				'timeout'          => self::TIMEOUT,
				'connect_timeout'  => 10,
				'follow_redirects' => false,
				'verify'           => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
				'useragent'        => 'WordPress/' . get_bloginfo( 'version' ) . '; ' . home_url( '/' ),
			)
		);
		self::collect_garbage();

		$results = array();
		foreach ( $prepared as $i => $request ) {
			$response = $responses[ $i ] ?? null;

			// The HTTP library keeps about three copies of each body. Let them
			// go as each is opened, so the plain texts don't pile up on top.
			unset( $responses[ $i ] );

			try {
				if ( ! $response instanceof \WpOrg\Requests\Response ) {
					throw new Remote_Exception( esc_html( $response instanceof \Throwable ? $response->getMessage() : __( 'The request to the source site failed.', 'jcore-siirto' ) ) );
				}

				$results[] = $this->open_response( $request, (int) $response->status_code, (string) $response->body );
			} catch ( Remote_Exception $e ) {
				$results[] = $e;
				break;
			}
		}

		return $results;
	}

	/**
	 * Frees what the HTTP library leaves behind after a request.
	 *
	 * Its cURL transport ties each request object and its handle together in
	 * a reference cycle, and the object keeps copies of the response body.
	 * Plain reference counting never frees those, and PHP's cycle collector
	 * only runs after thousands of such cycles, not a few large ones. Without
	 * this, every batch of reads left about twice its size behind, and a
	 * 128 MB site ran out of memory on the second batch of a step.
	 *
	 * @return void
	 */
	private static function collect_garbage(): void {
		gc_collect_cycles();
	}

	/**
	 * Whether several requests can go out at once from this site.
	 *
	 * @return bool
	 */
	public static function can_parallel(): bool {
		return class_exists( \WpOrg\Requests\Requests::class ) && ! ( new \WP_HTTP_Proxy() )->is_enabled();
	}

	/**
	 * Builds a signed request, taking the next sequence number.
	 *
	 * @param string               $action Action name.
	 * @param array<string, mixed> $params Parameters.
	 *
	 * @return array{url: string, headers: array<string, string>, body: string, seq: int, route: string, cipher: string, deflate: bool, key: array{url: string, id: string, secret: string}}
	 *
	 * @throws Remote_Exception If the key is gone.
	 */
	private function prepare( string $action, array $params ): array {
		$key = $this->job->key();
		if ( null === $key ) {
			throw new Remote_Exception( esc_html__( 'The migration key is no longer available on this site.', 'jcore-siirto' ) );
		}

		// Every action but hello answers compressed when asked; hello is what
		// tells the target whether the source can.
		$deflate = 'hello' !== $action && function_exists( 'gzinflate' );
		if ( $deflate ) {
			$params['_enc'] = 'deflate';
		}

		// Likewise the cipher: hello always uses the default.
		$cipher = 'hello' === $action ? Crypto::XCHACHA : $this->job->cipher();
		if ( Crypto::XCHACHA !== $cipher ) {
			$params['_cipher'] = $cipher;
		}

		$route = '/' . Server::NAMESPACE . '/' . Server::BASE . '/' . $action;
		$body  = (string) wp_json_encode( (object) $params );
		$seq   = $this->job->next_seq();
		$time  = time();
		$cid   = $this->job->client_id();

		return array(
			'url'     => self::endpoint( $key['url'], $route ),
			'headers' => array(
				'Content-Type'       => 'application/json',
				'X-Siirto-Key'       => $key['id'],
				'X-Siirto-Client'    => $cid,
				'X-Siirto-Seq'       => (string) $seq,
				'X-Siirto-Time'      => (string) $time,
				'X-Siirto-Signature' => Crypto::sign( $key['secret'], Crypto::canonical( $route, $key['id'], $cid, $seq, $time, $body ) ),
			),
			'body'    => $body,
			'seq'     => $seq,
			'route'   => $route,
			'cipher'  => $cipher,
			'deflate' => $deflate,
			'key'     => $key,
		);
	}

	/**
	 * Checks, decrypts and decompresses a response.
	 *
	 * @param array<string, mixed> $request Output of prepare().
	 * @param int                  $status  HTTP status.
	 * @param string               $raw     Response body.
	 *
	 * @return string
	 *
	 * @throws Remote_Exception On an HTTP error or a response that fails authentication.
	 */
	private function open_response( array $request, int $status, string $raw ): string {
		if ( 200 !== $status ) {
			$error   = json_decode( $raw, true );
			$message = is_array( $error ) && isset( $error['message'] ) ? (string) $error['message'] : wp_strip_all_tags( substr( $raw, 0, 200 ) );

			/* translators: 1: HTTP status code, 2: error message */
			throw new Remote_Exception( esc_html( sprintf( __( 'The source site answered %1$d: %2$s', 'jcore-siirto' ), $status, $message ) ), (int) $status );
		}

		$key   = $request['key'];
		$plain = Crypto::open( $key['secret'], $raw, $key['id'] . "\n" . $request['seq'] . "\n" . $request['route'], $request['cipher'] );
		if ( null === $plain ) {
			throw new Remote_Exception( esc_html__( 'The response from the source site could not be authenticated. It may have been altered in transit.', 'jcore-siirto' ) );
		}

		return $request['deflate'] ? self::inflate( $plain ) : $plain;
	}

	/**
	 * Reverses the source's optional compression.
	 *
	 * @param string $payload Flag byte followed by the payload.
	 *
	 * @return string
	 *
	 * @throws Remote_Exception On an unknown flag or corrupt data.
	 */
	private static function inflate( string $payload ): string {
		$flag = substr( $payload, 0, 1 );
		$data = substr( $payload, 1 );

		if ( 'R' === $flag ) {
			return $data;
		}

		// The source never sends more than a chunk, so anything that inflates
		// past 64 MB is corrupt.
		$inflated = 'D' === $flag ? gzinflate( $data, 64 * MB_IN_BYTES ) : false;
		if ( false === $inflated ) {
			throw new Remote_Exception( esc_html__( 'The source site sent data that could not be decompressed.', 'jcore-siirto' ) );
		}

		return $inflated;
	}

	/**
	 * Calls an action that answers with JSON.
	 *
	 * @param string               $action Action name.
	 * @param array<string, mixed> $params Parameters.
	 *
	 * @return array<string, mixed>
	 *
	 * @throws Remote_Exception On failure or a malformed answer.
	 */
	public function json( string $action, array $params = array() ): array {
		$data = json_decode( $this->call( $action, $params ), true );
		if ( ! is_array( $data ) ) {
			throw new Remote_Exception( esc_html__( 'The source site sent a malformed answer.', 'jcore-siirto' ) );
		}

		return $data;
	}

	/**
	 * Builds the URL of a route on the source.
	 *
	 * Uses the `rest_route` query form, which works whatever the source's
	 * permalink settings are.
	 *
	 * @param string $base  Source home URL.
	 * @param string $route REST route.
	 *
	 * @return string
	 */
	private static function endpoint( string $base, string $route ): string {
		return add_query_arg( 'rest_route', rawurlencode( $route ), trailingslashit( $base ) );
	}

	/**
	 * Whether a source URL may be used.
	 *
	 * @param string $url Source home URL.
	 *
	 * @return bool
	 */
	public static function url_allowed( string $url ): bool {
		return 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) || Server::allow_http();
	}
}
