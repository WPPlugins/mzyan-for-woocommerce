<?php
/**
 * An error returned by the Mzyan API, or met on the way to it.
 *
 * @package MzyanForWooCommerce
 */

namespace Mzyan\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * A failed API call, with what is needed to decide whether to retry it and what to tell the merchant.
 */
final class Api_Error extends \Exception {

	/**
	 * HTTP status, or 0 when the server could not be reached.
	 *
	 * @var int
	 */
	private $status;

	/**
	 * Stable error code (Problem Details "code"), e.g. validation_failed.
	 *
	 * @var string
	 */
	private $error_code;

	/**
	 * Field errors: field => list of messages.
	 *
	 * @var array<string, array<int, string>>
	 */
	private $field_errors;

	/**
	 * Request id returned by the API, to quote to the Mzyan support.
	 *
	 * @var string
	 */
	private $request_id;

	/**
	 * Seconds to wait before retrying, when the API says so.
	 *
	 * @var int
	 */
	private $retry_after;

	/**
	 * The rest of the problem document (warnings, confirm_with…).
	 *
	 * @var array<string, mixed>
	 */
	private $extra;

	/**
	 * Constructor.
	 *
	 * @param string                            $message      Human readable message.
	 * @param int                               $status       HTTP status, 0 for a network failure.
	 * @param string                            $error_code   Stable error code.
	 * @param array<string, array<int, string>> $field_errors Field errors.
	 * @param string                            $request_id   Request id.
	 * @param int                               $retry_after  Seconds before a retry.
	 * @param array<string, mixed>              $extra        Other members of the problem document.
	 */
	public function __construct( $message, $status = 0, $error_code = '', array $field_errors = array(), $request_id = '', $retry_after = 0, array $extra = array() ) {
		parent::__construct( (string) $message );
		$this->status       = (int) $status;
		$this->error_code   = (string) $error_code;
		$this->field_errors = $field_errors;
		$this->request_id   = (string) $request_id;
		$this->retry_after  = max( 0, (int) $retry_after );
		$this->extra        = $extra;
	}

	/**
	 * Builds the error of a failed response.
	 *
	 * @param int    $status       HTTP status.
	 * @param string $content_type Content-Type header.
	 * @param string $raw_body     Response body.
	 * @param string $request_id   X-Request-Id header.
	 * @param int    $retry_after  Retry-After header, in seconds.
	 * @return self
	 */
	public static function from_response( $status, $content_type, $raw_body, $request_id, $retry_after ) {
		$problem = false !== stripos( $content_type, 'json' ) ? json_decode( $raw_body, true ) : null;

		if ( ! is_array( $problem ) ) {
			// Not an answer of the API itself: a proxy or the server's firewall stopped the request before it.
			Logger::error( sprintf( 'Non-JSON answer from the Mzyan server (HTTP %d).', $status ) );

			return new self(
				/* translators: %d: HTTP status code. */
				sprintf( __( 'The Mzyan server refused the request before it reached the API (HTTP %d). Try again later; if it persists, contact Mzyan support.', 'mzyan-for-woocommerce' ), $status ),
				$status,
				'non_json_response',
				array(),
				$request_id,
				$retry_after
			);
		}

		$detail = '';
		foreach ( array( 'detail', 'title' ) as $member ) {
			if ( isset( $problem[ $member ] ) && is_string( $problem[ $member ] ) && '' !== trim( $problem[ $member ] ) ) {
				$detail = trim( $problem[ $member ] );
				break;
			}
		}
		if ( '' === $detail ) {
			/* translators: %d: HTTP status code. */
			$detail = sprintf( __( 'Mzyan refused the request (HTTP %d).', 'mzyan-for-woocommerce' ), $status );
		}

		$errors = array();
		if ( isset( $problem['errors'] ) && is_array( $problem['errors'] ) ) {
			foreach ( $problem['errors'] as $field => $messages ) {
				$errors[ (string) $field ] = array_values( array_filter( array_map( 'strval', (array) $messages ), array( __CLASS__, 'is_text' ) ) );
			}
		}

		$code = isset( $problem['code'] ) && is_string( $problem['code'] ) ? $problem['code'] : '';
		if ( '' === $request_id && isset( $problem['request_id'] ) && is_string( $problem['request_id'] ) ) {
			$request_id = $problem['request_id'];
		}

		$extra = array_diff_key( $problem, array_flip( array( 'type', 'title', 'status', 'detail', 'code', 'errors', 'request_id', 'instance' ) ) );

		return new self( $detail, $status, $code, $errors, $request_id, $retry_after, $extra );
	}

	/**
	 * HTTP status (0: not reached).
	 *
	 * @return int
	 */
	public function status() {
		return $this->status;
	}

	/**
	 * Stable error code.
	 *
	 * @return string
	 */
	public function error_code() {
		return $this->error_code;
	}

	/**
	 * Field errors.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function field_errors() {
		return $this->field_errors;
	}

	/**
	 * Request id.
	 *
	 * @return string
	 */
	public function request_id() {
		return $this->request_id;
	}

	/**
	 * Seconds to wait before retrying.
	 *
	 * @return int
	 */
	public function retry_after() {
		return $this->retry_after;
	}

	/**
	 * Another member of the problem document.
	 *
	 * @param string $name Member name.
	 * @return mixed
	 */
	public function extra( $name ) {
		return isset( $this->extra[ $name ] ) ? $this->extra[ $name ] : null;
	}

	/**
	 * Whether trying again later can succeed without anybody changing anything.
	 *
	 * @return bool
	 */
	public function is_temporary() {
		if ( 0 === $this->status || $this->status >= 500 ) {
			return true;
		}

		// A page of a firewall or proxy in front of the API (often a 403): the request never reached Mzyan, and such a
		// block is usually lifted, or fixed by the host. Retried at spaced intervals, then an error if it lasts.
		if ( 'non_json_response' === $this->error_code ) {
			return true;
		}

		if ( in_array( $this->status, array( 408, 425, 429 ), true ) ) {
			return true;
		}

		return 409 === $this->status && 'idempotency_in_progress' === $this->error_code;
	}

	/**
	 * Whether Mzyan refuses every call made with this key, whatever it asks: the key is missing, refused or revoked
	 * (401), its user is blocked or no longer a member of the business, the business is suspended, or the key is
	 * limited to other IP addresses. A missing right (scope_missing, forbidden) only refuses one kind of call.
	 *
	 * @return bool
	 */
	public function is_authentication_problem() {
		if ( 401 === $this->status ) {
			// A 401 page of a proxy in front of the API says nothing about the key.
			return 'non_json_response' !== $this->error_code;
		}

		return in_array( $this->error_code, array( 'account_blocked', 'membership_inactive', 'organisation_suspended', 'ip_not_allowed' ), true );
	}

	/**
	 * The message with its field errors, as one plain sentence list (to escape on output).
	 *
	 * @return string
	 */
	public function full_message() {
		$parts = array( $this->getMessage() );
		foreach ( $this->field_errors as $field => $messages ) {
			foreach ( (array) $messages as $text ) {
				$parts[] = sprintf( '%1$s: %2$s', $field, $text );
			}
		}

		$warnings = $this->extra( 'warnings' );
		if ( is_array( $warnings ) ) {
			foreach ( $warnings as $warning ) {
				if ( is_string( $warning ) ) {
					$parts[] = $warning;
				} elseif ( is_array( $warning ) && isset( $warning['message'] ) && is_string( $warning['message'] ) ) {
					$parts[] = $warning['message'];
				}
			}
		}

		if ( '' !== $this->request_id ) {
			/* translators: %s: request identifier returned by the Mzyan API. */
			$parts[] = sprintf( __( 'Request id: %s', 'mzyan-for-woocommerce' ), $this->request_id );
		}

		return implode( ' — ', array_unique( array_filter( $parts, array( __CLASS__, 'is_text' ) ) ) );
	}

	/**
	 * Whether a text is not empty (for array_filter()).
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	private static function is_text( $text ) {
		return '' !== $text;
	}
}
