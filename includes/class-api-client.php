<?php
/**
 * HTTP client of the Mzyan API.
 *
 * @package MzyanForWooCommerce
 */

namespace Mzyan\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Calls https://api.mzyan.com/v1 with the shop's API key.
 *
 * Every write carries an Idempotency-Key, so that a request repeated after a timeout never creates a second invoice,
 * payment or credit note. Requests only ever go to the Mzyan API host, never follow redirects, and always use JSON.
 *
 * When Mzyan cannot be reached (network error, 502, 503, 504), the calls made with the saved key pause for 2 to 5
 * minutes: during the pause they fail at once, as a temporary error that says when to try again, instead of each
 * waiting for its own timeout.
 */
final class Api_Client {

	const DEFAULT_BASE_URL = 'https://api.mzyan.com/v1';

	const TIMEOUT = 20;

	/**
	 * Transient of the pause after Mzyan could not be reached.
	 */
	const PAUSE = 'mzyan_wc_api_pause';

	const PAUSE_MIN = 2 * MINUTE_IN_SECONDS;

	const PAUSE_MAX = 5 * MINUTE_IN_SECONDS;

	/**
	 * Largest answer read: a JSON answer is decoded in memory, a PDF is passed on as it is.
	 */
	const JSON_LIMIT = 2 * MB_IN_BYTES;

	const PDF_LIMIT = 10 * MB_IN_BYTES;

	/**
	 * API key used by this client.
	 *
	 * @var string
	 */
	private $api_key;

	/**
	 * Whether this client uses the saved key (the shop's own calls), rather than a key being checked.
	 *
	 * @var bool
	 */
	private $saved_key;

	/**
	 * Constructor.
	 *
	 * @param string|null $api_key API key; the saved one when null.
	 */
	public function __construct( $api_key = null ) {
		$this->saved_key = null === $api_key;
		$this->api_key   = $this->saved_key ? Settings::api_key() : trim( (string) $api_key );
	}

	/**
	 * Whether a key is available.
	 *
	 * @return bool
	 */
	public function has_key() {
		return '' !== $this->api_key;
	}

	/**
	 * Base URL of the API, without a trailing slash.
	 *
	 * It can only be changed in wp-config.php (MZYAN_WC_API_URL); plain HTTP is only accepted for a server running
	 * on the same machine or on a site declared as a local development site.
	 *
	 * @return string
	 */
	public static function base_url() {
		$url = defined( 'MZYAN_WC_API_URL' ) && is_string( MZYAN_WC_API_URL ) && '' !== MZYAN_WC_API_URL ? MZYAN_WC_API_URL : self::DEFAULT_BASE_URL;
		$url = untrailingslashit( $url );

		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		$host   = (string) wp_parse_url( $url, PHP_URL_HOST );

		if ( 'https' === $scheme && '' !== $host ) {
			return $url;
		}

		// Plain HTTP only towards this computer, or on a site declared as a local development site.
		if ( 'http' === $scheme && '' !== $host && ( in_array( $host, array( 'localhost', '127.0.0.1', '[::1]' ), true ) || 'local' === wp_get_environment_type() ) ) {
			return $url;
		}

		return self::DEFAULT_BASE_URL;
	}

	/**
	 * GET request.
	 *
	 * @param string               $path  Path under /v1, e.g. /invoices/{id}.
	 * @param array<string, mixed> $query Query parameters.
	 * @return array<string, mixed>|null Decoded JSON body.
	 * @throws Api_Error When the call fails.
	 */
	public function get( $path, array $query = array() ) {
		return $this->request( 'GET', $path, null, array( 'query' => $query ) );
	}

	/**
	 * POST request.
	 *
	 * @param string               $path            Path under /v1.
	 * @param array<string, mixed> $body            JSON body.
	 * @param string               $idempotency_key Idempotency key (8 to 255 characters among A-Z a-z 0-9 _ - . :).
	 * @return array<string, mixed>|null
	 * @throws Api_Error When the call fails.
	 */
	public function post( $path, array $body, $idempotency_key ) {
		return $this->request( 'POST', $path, $body, array( 'idempotency_key' => $idempotency_key ) );
	}

	/**
	 * PATCH request.
	 *
	 * @param string               $path            Path under /v1.
	 * @param array<string, mixed> $body            JSON body.
	 * @param string               $idempotency_key Idempotency key.
	 * @param string               $if_match        Version the document must still have (refused with 412 otherwise).
	 * @return array<string, mixed>|null
	 * @throws Api_Error When the call fails.
	 */
	public function patch( $path, array $body, $idempotency_key, $if_match = '' ) {
		return $this->request(
			'PATCH',
			$path,
			$body,
			array(
				'idempotency_key' => $idempotency_key,
				'if_match'        => $if_match,
			)
		);
	}

	/**
	 * DELETE request.
	 *
	 * @param string $path            Path under /v1.
	 * @param string $idempotency_key Idempotency key.
	 * @return array<string, mixed>|null
	 * @throws Api_Error When the call fails.
	 */
	public function delete( $path, $idempotency_key ) {
		return $this->request( 'DELETE', $path, null, array( 'idempotency_key' => $idempotency_key ) );
	}

	/**
	 * Downloads a PDF.
	 *
	 * @param string $path Path under /v1, e.g. /invoices/{id}/pdf.
	 * @return array{body: string, filename: string}
	 * @throws Api_Error When the call fails or does not return a PDF.
	 */
	public function pdf( $path ) {
		$response = $this->request( 'GET', $path, null, array( 'raw' => true ) );
		$body     = isset( $response['body'] ) ? (string) $response['body'] : '';
		$type     = isset( $response['content_type'] ) ? strtolower( (string) $response['content_type'] ) : '';

		if ( 0 !== strpos( $type, 'application/pdf' ) || 0 !== strpos( $body, '%PDF' ) ) {
			throw new Api_Error( __( 'Mzyan did not return a PDF document.', 'mzyan-for-woocommerce' ), 502, 'not_a_pdf' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
		}

		$filename = 'invoice.pdf';
		if ( isset( $response['disposition'] ) && preg_match( '/filename="?([A-Za-z0-9._-]{1,150}\.pdf)"?/i', (string) $response['disposition'], $match ) ) {
			$filename = $match[1];
		}

		return array(
			'body'     => $body,
			'filename' => $filename,
		);
	}

	/**
	 * Performs a request.
	 *
	 * @param string                    $method  HTTP method.
	 * @param string                    $path    Path under /v1.
	 * @param array<string, mixed>|null $body    JSON body.
	 * @param array<string, mixed>      $options query, idempotency_key, if_match, raw.
	 * @return array<string, mixed>|null
	 * @throws Api_Error When the call fails: not made, Mzyan not reached, or an error answer.
	 */
	private function request( $method, $path, $body = null, array $options = array() ) {
		if ( ! $this->has_key() ) {
			throw new Api_Error( __( 'No Mzyan API key is set. Add one in WooCommerce > Settings > Integration > Mzyan.', 'mzyan-for-woocommerce' ), 401, 'missing_key' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
		}

		$wait = $this->saved_key ? self::pause_left() : 0;
		if ( $wait > 0 ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
			throw new Api_Error(
				/* translators: %d: number of seconds. */
				sprintf( __( 'Mzyan could not be reached a moment ago. The plugin waits %d seconds before trying again.', 'mzyan-for-woocommerce' ), $wait ),
				0,
				'api_paused',
				array(),
				'',
				$wait
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$url = self::base_url() . '/' . ltrim( $path, '/' );
		if ( ! empty( $options['query'] ) ) {
			$url = add_query_arg( array_map( 'rawurlencode', array_map( 'strval', $options['query'] ) ), $url );
		}

		$raw     = ! empty( $options['raw'] );
		$limit   = $raw ? self::PDF_LIMIT : self::JSON_LIMIT;
		$headers = array(
			'Authorization' => 'Bearer ' . $this->api_key,
			'Accept'        => $raw ? 'application/pdf' : 'application/json',
		);

		$payload = null;
		if ( null !== $body ) {
			$payload                 = wp_json_encode( empty( $body ) ? new \stdClass() : $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			$headers['Content-Type'] = 'application/json; charset=utf-8';
			if ( false === $payload ) {
				throw new Api_Error( __( 'The data to send to Mzyan could not be encoded.', 'mzyan-for-woocommerce' ), 400, 'encoding_failed' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
			}
		}

		if ( 'GET' !== $method ) {
			$key = isset( $options['idempotency_key'] ) ? (string) $options['idempotency_key'] : '';
			if ( 1 !== preg_match( '/^[A-Za-z0-9_\-.:]{8,255}$/', $key ) ) {
				throw new Api_Error( 'Invalid idempotency key.', 400, 'idempotency_key_invalid' );
			}
			$headers['Idempotency-Key'] = $key;
		}

		if ( ! empty( $options['if_match'] ) && 1 === preg_match( '/^[A-Za-z0-9_\-.:]{1,128}$/', (string) $options['if_match'] ) ) {
			$headers['If-Match'] = '"' . $options['if_match'] . '"';
		}

		$args = array(
			'method'              => $method,
			'headers'             => $headers,
			'timeout'             => $raw ? 45 : self::TIMEOUT,
			'redirection'         => 0,
			'sslverify'           => true,
			'limit_response_size' => $limit,
			// Otherwise WordPress's own User-Agent, which carries the site's address, is used by some transports.
			'user-agent'          => self::user_agent(),
		);
		if ( null !== $payload ) {
			$args['body'] = $payload;
		}

		// The key goes only to the Mzyan API, over a checked connection: what another plugin's filters change for every
		// request (no certificate check, redirects followed) is set back for this one, and for no other.
		$certificates = '';
		$keep_args    = static function ( $parsed, $target ) use ( $url, &$certificates ) {
			if ( $target === $url && is_array( $parsed ) ) {
				$parsed['sslverify']   = true;
				$parsed['redirection'] = 0;
				$certificates          = isset( $parsed['sslcertificates'] ) && is_string( $parsed['sslcertificates'] ) ? $parsed['sslcertificates'] : '';
			}

			return $parsed;
		};
		$keep_verify  = static function ( $verify, $target = '' ) use ( $url, &$certificates ) {
			if ( $target === $url && ! $verify ) {
				return '' !== $certificates ? $certificates : true;
			}

			return $verify;
		};

		add_filter( 'http_request_args', $keep_args, PHP_INT_MAX, 2 );
		add_filter( 'https_ssl_verify', $keep_verify, PHP_INT_MAX, 2 );
		$started = microtime( true );
		try {
			$response = wp_remote_request( $url, $args );
		} finally {
			remove_filter( 'http_request_args', $keep_args, PHP_INT_MAX );
			remove_filter( 'https_ssl_verify', $keep_verify, PHP_INT_MAX );
		}
		$elapsed = (int) round( ( microtime( true ) - $started ) * 1000 );

		if ( is_wp_error( $response ) ) {
			Logger::warning( sprintf( '%s %s: network error after %d ms: %s', $method, $path, $elapsed, $response->get_error_message() ) );
			self::start_pause( 0 );

			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
			throw new Api_Error(
				/* translators: %s: technical reason given by WordPress. */
				sprintf( __( 'Mzyan could not be reached: %s', 'mzyan-for-woocommerce' ), $response->get_error_message() ),
				0,
				'network_error'
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$status       = (int) wp_remote_retrieve_response_code( $response );
		$content_type = self::header( $response, 'content-type' );
		$request_id   = self::header( $response, 'x-request-id' );
		$retry_after  = (int) self::header( $response, 'retry-after' );
		$raw_body     = (string) wp_remote_retrieve_body( $response );

		Logger::debug( sprintf( '%s %s -> %d in %d ms (request %s)', $method, $path, $status, $elapsed, '' !== $request_id ? $request_id : '-' ) );

		if ( in_array( $status, array( 502, 503, 504 ), true ) ) {
			self::start_pause( $retry_after );
		}

		if ( $status >= 200 && $status < 300 ) {
			if ( strlen( $raw_body ) >= $limit ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
				throw new Api_Error(
					/* translators: %d: size limit, in megabytes. */
					sprintf( __( 'The answer of Mzyan is larger than %d MB: it was not read.', 'mzyan-for-woocommerce' ), (int) ( $limit / MB_IN_BYTES ) ),
					$status,
					'response_too_large',
					array(),
					$request_id
				);
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}

			// /meta answers without a key, and /me even for a suspended business: neither proves the key works again.
			if ( $this->saved_key && ! in_array( ltrim( $path, '/' ), array( 'me', 'meta' ), true ) ) {
				Account::clear_auth_problem();
			}

			if ( $raw ) {
				return array(
					'body'         => $raw_body,
					'content_type' => $content_type,
					'disposition'  => self::header( $response, 'content-disposition' ),
				);
			}

			if ( 204 === $status || '' === $raw_body ) {
				return null;
			}

			$decoded = json_decode( $raw_body, true );
			if ( ! is_array( $decoded ) ) {
				throw new Api_Error( __( 'Mzyan returned an unreadable answer.', 'mzyan-for-woocommerce' ), 502, 'invalid_json', array(), $request_id ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
			}

			return $decoded;
		}

		throw Api_Error::from_response( $status, $content_type, $raw_body, $request_id, $retry_after ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
	}

	/**
	 * One header of a response: the first value when it came more than once.
	 *
	 * @param array<string, mixed> $response Response of wp_remote_request().
	 * @param string               $name     Header name.
	 * @return string
	 */
	private static function header( $response, $name ) {
		$value = wp_remote_retrieve_header( $response, $name );
		if ( is_array( $value ) ) {
			$value = reset( $value );
		}

		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * Seconds left in the pause after Mzyan could not be reached (0: no pause).
	 *
	 * @return int
	 */
	private static function pause_left() {
		$pause = get_transient( self::PAUSE );

		// A pause is only for the server that failed (the API address may have changed since).
		if ( ! is_array( $pause ) || ! isset( $pause['until'], $pause['url'] ) || self::base_url() !== $pause['url'] ) {
			return 0;
		}

		return max( 0, min( self::PAUSE_MAX, (int) $pause['until'] - time() ) );
	}

	/**
	 * Pauses the calls to Mzyan for 2 minutes, or as long as Mzyan asked (Retry-After), 5 minutes at most.
	 *
	 * @param int $retry_after Seconds asked by Mzyan, 0 when it said nothing.
	 * @return void
	 */
	private static function start_pause( $retry_after ) {
		$seconds = min( self::PAUSE_MAX, max( self::PAUSE_MIN, (int) $retry_after ) );

		set_transient(
			self::PAUSE,
			array(
				'until' => time() + $seconds,
				'url'   => self::base_url(),
			),
			$seconds
		);
	}

	/**
	 * User-Agent sent to Mzyan: the plugin and platform versions, nothing about the shop.
	 *
	 * @return string
	 */
	private static function user_agent() {
		$wc = defined( 'WC_VERSION' ) ? WC_VERSION : '0';

		return sprintf( 'MzyanForWooCommerce/%1$s (WordPress/%2$s; WooCommerce/%3$s; PHP/%4$s)', MZYAN_WC_VERSION, get_bloginfo( 'version' ), $wc, PHP_VERSION );
	}
}
