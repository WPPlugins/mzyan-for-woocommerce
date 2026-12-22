<?php
/**
 * Plugin settings and the encrypted API key.
 *
 * @package MzyanForWooCommerce
 */

namespace Mzyan\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the plugin's options with their defaults, and keeps the API key encrypted at rest.
 *
 * The key can also be defined in wp-config.php (MZYAN_WC_API_KEY), in which case it is never stored in the database.
 */
final class Settings {

	const OPTION_API_KEY = 'mzyan_wc_api_key';

	const OPTION_CONNECTION = 'mzyan_wc_connection';

	const OPTION_META = 'mzyan_wc_meta';

	const OPTION_SETTINGS = 'woocommerce_mzyan_settings';

	/**
	 * Default value of each setting.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults() {
		return array(
			'trigger_statuses'         => array( 'wc-completed' ),
			'issue_mode'               => 'auto',
			'send_email'               => 'no',
			'invoice_note'             => '',
			'exemption_reason'         => '',
			'record_payments'          => 'yes',
			'gateway_methods'          => array(),
			'bank_account'             => '',
			'customer_mode'            => 'per_customer',
			'checkout_ice'             => 'yes',
			'link_products'            => 'yes',
			'create_products'          => 'no',
			'credit_notes'             => 'yes',
			'cancelled_orders'         => 'yes',
			'stock_sync'               => 'no',
			'my_account_download'      => 'yes',
			'debug_log'                => 'no',
			'delete_data_on_uninstall' => 'no',
		);
	}

	/**
	 * One setting, or its default. The settings are those of the WooCommerce integration (WooCommerce > Settings >
	 * Integration > Mzyan), stored together in one option.
	 *
	 * @param string $name Setting name.
	 * @return mixed
	 */
	public static function get( $name ) {
		$defaults = self::defaults();
		$default  = array_key_exists( $name, $defaults ) ? $defaults[ $name ] : null;
		$stored   = get_option( self::OPTION_SETTINGS, array() );
		$value    = is_array( $stored ) && array_key_exists( $name, $stored ) ? $stored[ $name ] : $default;

		if ( is_array( $default ) && ! is_array( $value ) ) {
			return $default;
		}

		return $value;
	}

	/**
	 * A yes/no setting.
	 *
	 * @param string $name Setting name without the prefix.
	 * @return bool
	 */
	public static function enabled( $name ) {
		return 'yes' === self::get( $name );
	}

	/**
	 * Whether the API key comes from wp-config.php.
	 *
	 * @return bool
	 */
	public static function key_from_constant() {
		return defined( 'MZYAN_WC_API_KEY' ) && is_string( MZYAN_WC_API_KEY ) && '' !== MZYAN_WC_API_KEY;
	}

	/**
	 * The API key in clear, or an empty string when none is set or it can no longer be read.
	 *
	 * @return string
	 */
	public static function api_key() {
		if ( self::key_from_constant() ) {
			return trim( (string) MZYAN_WC_API_KEY );
		}

		$stored = get_option( self::OPTION_API_KEY, '' );
		if ( ! is_string( $stored ) || '' === $stored ) {
			return '';
		}

		$plain = self::decrypt( $stored );

		return null === $plain ? '' : $plain;
	}

	/**
	 * Whether a key is set but cannot be decrypted (the site's security keys changed).
	 *
	 * @return bool
	 */
	public static function api_key_unreadable() {
		if ( self::key_from_constant() ) {
			return false;
		}

		$stored = get_option( self::OPTION_API_KEY, '' );

		return is_string( $stored ) && '' !== $stored && null === self::decrypt( $stored );
	}

	/**
	 * Stores a new API key, encrypted. An empty value removes it, with what was learnt about the business.
	 *
	 * @param string $key API key in clear.
	 * @return void
	 */
	public static function save_api_key( $key ) {
		$key = trim( (string) $key );

		if ( '' === $key ) {
			delete_option( self::OPTION_API_KEY );
			self::forget_connection();
			return;
		}

		update_option( self::OPTION_API_KEY, self::encrypt( $key ), false );
	}

	/**
	 * Forgets what was learnt about the connected business.
	 *
	 * @return void
	 */
	public static function forget_connection() {
		delete_option( self::OPTION_CONNECTION );
		delete_option( self::OPTION_META );
	}

	/**
	 * The last 4 characters of the key, to show which key is in use without revealing it.
	 *
	 * @return string
	 */
	public static function api_key_hint() {
		$key = self::api_key();
		if ( strlen( $key ) < 12 ) {
			return '';
		}

		return substr( $key, 0, 8 ) . '…' . substr( $key, -4 );
	}

	/**
	 * Whether a key has the expected shape of a Mzyan API key.
	 *
	 * @param string $key API key.
	 * @return bool
	 */
	public static function looks_like_api_key( $key ) {
		return 1 === preg_match( '/^mz_(live|test)_[A-Za-z0-9_\-]{16,200}$/', (string) $key );
	}

	/**
	 * What the plugin knows about the connected Mzyan business (from GET /me), or an empty array.
	 *
	 * @return array<string, mixed>
	 */
	public static function connection() {
		$value = get_option( self::OPTION_CONNECTION, array() );

		return is_array( $value ) ? $value : array();
	}

	/**
	 * The connected business's id, or an empty string.
	 *
	 * @return string
	 */
	public static function organisation_id() {
		$connection = self::connection();

		return isset( $connection['id'] ) ? (string) $connection['id'] : '';
	}

	/**
	 * Encrypts a secret with the site's own keys (libsodium, shipped with WordPress), stored as hexadecimal text.
	 *
	 * @param string $plain Secret.
	 * @return string
	 */
	private static function encrypt( $plain ) {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = sodium_crypto_secretbox( $plain, $nonce, self::encryption_key() );

		return 'v2:' . sodium_bin2hex( $nonce . $box );
	}

	/**
	 * Decrypts a secret stored by encrypt(). Any other value (altered, or stored in an earlier format) cannot be read.
	 *
	 * @param string $stored Stored value.
	 * @return string|null Null when it cannot be read.
	 */
	private static function decrypt( $stored ) {
		if ( 0 !== strpos( $stored, 'v2:' ) ) {
			return null;
		}

		try {
			$raw = sodium_hex2bin( substr( $stored, 3 ) );
			if ( strlen( $raw ) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
				return null;
			}

			$plain = sodium_crypto_secretbox_open(
				substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				self::encryption_key()
			);
		} catch ( \Throwable $e ) {
			return null;
		}

		return false === $plain ? null : $plain;
	}

	/**
	 * The 32-byte encryption key, derived from the site's secret keys in wp-config.php.
	 *
	 * @return string
	 */
	private static function encryption_key() {
		return hash( 'sha256', wp_salt( 'secure_auth' ) . '|mzyan-for-woocommerce|api-key', true );
	}
}
