<?php
/**
 * The connected Mzyan business.
 *
 * @package MzyanForWooCommerce
 */

namespace Mzyan\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Checks an API key and remembers what the invoices depend on: the business's VAT status, rounding rule, currencies
 * and VAT rates. Refreshed at most every 6 hours, so that a change made in Mzyan is followed.
 *
 * The connection also keeps the site's address and environment type when it was made (a copy of the site on a staging
 * server must not invoice in the business's name), a fingerprint of the key it was made with, and the refusal of the
 * key met by a sync: all are read with it, without a query of their own.
 */
final class Account {

	const MAX_AGE = 6 * HOUR_IN_SECONDS;

	/**
	 * After a refresh that failed, the details known are used this long before trying again.
	 */
	const RETRY_REFRESH = 15 * MINUTE_IN_SECONDS;

	const OPTION_SINCE = 'mzyan_wc_connected_since';

	/**
	 * Permissions of the Mzyan role that the plugin needs: see the documents it made (without it, Mzyan answers that
	 * they do not exist), prepare and issue them, find and create clients.
	 *
	 * @var array<int, string>
	 */
	const NEEDED_PERMISSIONS = array( 'documents.view', 'documents.create', 'documents.issue', 'contacts.view', 'contacts.manage' );

	/**
	 * Checks a key against the API and stores what it gives access to.
	 *
	 * @param string|null $api_key Key to check; the saved one when null.
	 * @param bool        $probe   Also check the key's reading rights (when the merchant saves it).
	 * @return array<string, mixed> The connection details.
	 * @throws Api_Error When the key is refused or Mzyan cannot be reached.
	 */
	public static function connect( $api_key = null, $probe = false ) {
		$tag    = self::key_tag( null === $api_key ? Settings::api_key() : trim( (string) $api_key ) );
		$client = new Api_Client( $api_key );
		$me     = $client->get( '/me' );
		$data   = isset( $me['data'] ) && is_array( $me['data'] ) ? $me['data'] : array();
		$org    = isset( $data['organisation'] ) && is_array( $data['organisation'] ) ? $data['organisation'] : array();

		if ( empty( $org['id'] ) ) {
			throw new Api_Error( __( 'Mzyan did not say which business this key belongs to.', 'mzyan-for-woocommerce' ), 502, 'invalid_me' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
		}

		$bank_accounts = array();
		if ( isset( $org['bank_accounts'] ) && is_array( $org['bank_accounts'] ) ) {
			foreach ( $org['bank_accounts'] as $account ) {
				if ( is_array( $account ) && ! empty( $account['id'] ) ) {
					$bank_accounts[] = array(
						'id'         => (string) $account['id'],
						'title'      => isset( $account['title'] ) ? (string) $account['title'] : '',
						'bank_name'  => isset( $account['bank_name'] ) ? (string) $account['bank_name'] : '',
						'is_default' => ! empty( $account['is_default'] ),
					);
				}
			}
		}

		$previous    = Settings::connection();
		$permissions = isset( $data['permissions'] ) && is_array( $data['permissions'] ) ? array_map( 'strval', $data['permissions'] ) : array();

		$connection = array(
			'id'                => (string) $org['id'],
			'name'              => isset( $org['name'] ) ? (string) $org['name'] : '',
			'legal_name'        => isset( $org['legal_name'] ) ? (string) $org['legal_name'] : '',
			'ice'               => isset( $org['ice'] ) ? (string) $org['ice'] : '',
			'currency'          => isset( $org['currency'] ) ? strtoupper( (string) $org['currency'] ) : 'MAD',
			'timezone'          => isset( $org['timezone'] ) ? (string) $org['timezone'] : 'Africa/Casablanca',
			'charges_tva'       => ! empty( $org['charges_tva'] ),
			'default_tva_rate'  => isset( $org['default_tva_rate'] ) ? (int) $org['default_tva_rate'] : 2000,
			'rounding_policy'   => isset( $org['rounding_policy'] ) ? (string) $org['rounding_policy'] : 'half_up',
			'bank_accounts'     => $bank_accounts,
			'exemption_default' => isset( $org['exemption_default']['code'] ) ? (string) $org['exemption_default']['code'] : '',
			'exemption_options' => isset( $org['exemption_options'] ) && is_array( $org['exemption_options'] ) ? array_map( 'strval', $org['exemption_options'] ) : array(),
			'missing_rights'    => array_values( array_diff( self::NEEDED_PERMISSIONS, $permissions ) ),
			'missing_scopes'    => $probe ? self::missing_read_scopes( $client ) : ( isset( $previous['missing_scopes'] ) && is_array( $previous['missing_scopes'] ) ? $previous['missing_scopes'] : array() ),
			// The address and environment type of the connection: a refresh keeps them, so that a copy of the site still
			// shows as one.
			'site'              => $probe || empty( $previous['site'] ) ? self::site_address() : (string) $previous['site'],
			'environment'       => $probe || empty( $previous['environment'] ) ? wp_get_environment_type() : (string) $previous['environment'],
			// The key these details were read with: they are not used with another one.
			'key_tag'           => $tag,
			'checked_at'        => time(),
		);

		// /me also answers for a suspended business: only another call shows that the suspension is over, for the key
		// it was met with.
		if ( ! $probe && isset( $previous['auth_problem'] ) && 'organisation_suspended' === $previous['auth_problem'] && ( ! isset( $previous['auth_key_tag'] ) || $tag === $previous['auth_key_tag'] ) ) {
			$connection['auth_problem'] = 'organisation_suspended';
			$connection['auth_key_tag'] = $tag;
		}

		$meta    = $client->get( '/meta' );
		$meta    = isset( $meta['data'] ) && is_array( $meta['data'] ) ? $meta['data'] : array();
		$reasons = array();

		if ( isset( $meta['exemption_reasons'] ) && is_array( $meta['exemption_reasons'] ) ) {
			foreach ( $meta['exemption_reasons'] as $reason ) {
				if ( is_array( $reason ) && ! empty( $reason['code'] ) ) {
					$reasons[ (string) $reason['code'] ] = array(
						'label'            => isset( $reason['label'] ) ? (string) $reason['label'] : (string) $reason['code'],
						'mention'          => isset( $reason['mention'] ) ? (string) $reason['mention'] : '',
						'requires_article' => ! empty( $reason['requires_article'] ),
					);
				}
			}
		}

		$meta_store = array(
			'tva_rates'         => isset( $meta['tva_rates'] ) && is_array( $meta['tva_rates'] ) ? array_map( 'intval', $meta['tva_rates'] ) : array( 0, 1000, 2000 ),
			'exemption_reasons' => $reasons,
		);

		update_option( Settings::OPTION_CONNECTION, $connection, false );
		update_option( Settings::OPTION_META, $meta_store, false );

		$since = get_option( self::OPTION_SINCE, array() );
		$since = is_array( $since ) ? $since : array();
		if ( empty( $since[ $connection['id'] ] ) ) {
			$since[ $connection['id'] ] = time();
			update_option( self::OPTION_SINCE, $since, false );
		}

		// The orders left waiting (a refused key, Mzyan out of reach) go again.
		Plugin::schedule_resume();

		return $connection;
	}

	/**
	 * Reading rights the key lacks, found by reading one row of what the plugin reads. Writing rights cannot be
	 * checked without writing: Mzyan names a missing one when it is first needed.
	 *
	 * @param Api_Client $client Client with the key to check.
	 * @return array<int, string> Missing scopes.
	 * @throws Api_Error When Mzyan cannot be reached, or refuses the key as a whole.
	 */
	private static function missing_read_scopes( Api_Client $client ) {
		$missing = array();

		foreach ( array(
			'/clients'  => 'clients:read',
			'/products' => 'products:read',
			'/invoices' => 'documents:read',
		) as $path => $scope ) {
			try {
				$client->get( $path, array( 'limit' => 1 ) );
			} catch ( Api_Error $error ) {
				if ( 'scope_missing' === $error->error_code() ) {
					$required  = $error->extra( 'required_scope' );
					$missing[] = is_string( $required ) && '' !== $required ? $required : $scope;
					continue;
				}

				// A permission of the user's role, already listed in missing_rights (from /me).
				if ( 'forbidden' === $error->error_code() ) {
					continue;
				}

				throw $error;
			}
		}

		return array_values( array_unique( $missing ) );
	}

	/**
	 * The connection details, refreshed when older than MAX_AGE, or at once when the key changed (a new key in
	 * wp-config.php may belong to another business). A connection made before the key was noted is kept until its
	 * refresh.
	 *
	 * @return array<string, mixed>
	 * @throws Api_Error When the key is refused or Mzyan cannot be reached and nothing is known yet.
	 */
	public static function current() {
		$connection = Settings::connection();
		$same_key   = ! isset( $connection['key_tag'] ) || self::key_tag( Settings::api_key() ) === $connection['key_tag'];
		$fresh      = $same_key && ! empty( $connection['checked_at'] ) && ( time() - (int) $connection['checked_at'] ) < self::MAX_AGE;

		if ( $fresh && ! empty( $connection['id'] ) ) {
			return $connection;
		}

		try {
			return self::connect();
		} catch ( Api_Error $error ) {
			// A temporary failure while what we know is still usable (same key): keep going with it, and try again in 15
			// minutes rather than at every job (each try can wait for a timeout).
			if ( $same_key && ! empty( $connection['id'] ) && $error->is_temporary() ) {
				$connection['checked_at'] = time() - self::MAX_AGE + self::RETRY_REFRESH;
				update_option( Settings::OPTION_CONNECTION, $connection, false );

				return $connection;
			}
			throw $error;
		}
	}

	/**
	 * Public vocabulary of the API (VAT rates, exemption reasons).
	 *
	 * @return array<string, mixed>
	 */
	public static function meta() {
		$meta = get_option( Settings::OPTION_META, array() );

		return is_array( $meta ) ? $meta : array();
	}

	/**
	 * When the shop was first connected to a Mzyan business (orders before that are not the plugin's).
	 *
	 * @param string $organisation_id Business id; the connected one when empty.
	 * @return int Unix time, or 0 when unknown.
	 */
	public static function connected_since( $organisation_id = '' ) {
		$organisation_id = '' !== (string) $organisation_id ? (string) $organisation_id : Settings::organisation_id();
		$since           = get_option( self::OPTION_SINCE, array() );

		return '' !== $organisation_id && is_array( $since ) && ! empty( $since[ $organisation_id ] ) ? (int) $since[ $organisation_id ] : 0;
	}

	/**
	 * Whether a key is saved and the connection was checked.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return '' !== Settings::api_key() && '' !== Settings::organisation_id();
	}

	/**
	 * Whether a key is set (in wp-config.php or saved), even one that can no longer be read.
	 *
	 * @return bool
	 */
	public static function has_key() {
		if ( Settings::key_from_constant() ) {
			return true;
		}

		$stored = get_option( Settings::OPTION_API_KEY, '' );

		return is_string( $stored ) && '' !== $stored;
	}

	/**
	 * Whether a key is saved but can no longer be decrypted (the site's security keys changed).
	 *
	 * @return bool
	 */
	public static function key_unreadable() {
		return Settings::api_key_unreadable();
	}

	/**
	 * Whether the site is no longer the one of the connection: a copy of the site (staging), which must not invoice in
	 * the business's name. Seen by its address, or by its environment type (wp_get_environment_type()) for a copy that
	 * kept the address. A connection made before the address was kept takes the current one; one made before the
	 * environment type was kept is only compared by its address.
	 *
	 * @return bool
	 */
	public static function site_moved() {
		$connection = Settings::connection();
		if ( empty( $connection['id'] ) ) {
			return false;
		}

		if ( empty( $connection['site'] ) || ! is_string( $connection['site'] ) ) {
			self::confirm_site();

			return false;
		}

		if ( self::site_address() !== $connection['site'] ) {
			return true;
		}

		return isset( $connection['environment'] ) && wp_get_environment_type() !== $connection['environment'];
	}

	/**
	 * Keeps the site's current address and environment type as the connection's, and lets the orders left waiting go
	 * again.
	 *
	 * @return void
	 */
	public static function confirm_site() {
		$connection = Settings::connection();
		if ( empty( $connection['id'] ) ) {
			return;
		}

		$moved                     = ! empty( $connection['site'] );
		$connection['site']        = self::site_address();
		$connection['environment'] = wp_get_environment_type();
		update_option( Settings::OPTION_CONNECTION, $connection, false );

		if ( $moved ) {
			Plugin::schedule_resume();
		}
	}

	/**
	 * The refusal that stops the syncs, or '' : unauthenticated (401: key missing, wrong or revoked), account_blocked,
	 * membership_inactive, organisation_suspended or ip_not_allowed. A refusal met with another key than the current one
	 * (since replaced in wp-config.php) no longer counts.
	 *
	 * @return string
	 */
	public static function auth_problem() {
		$connection = Settings::connection();
		if ( empty( $connection['auth_problem'] ) || ! is_string( $connection['auth_problem'] ) ) {
			return '';
		}

		if ( isset( $connection['auth_key_tag'] ) && self::key_tag( Settings::api_key() ) !== $connection['auth_key_tag'] ) {
			return '';
		}

		return $connection['auth_problem'];
	}

	/**
	 * Notes that Mzyan refuses the key as a whole (Api_Error::is_authentication_problem()), with the key it refused;
	 * other errors are ignored. Cleared by a new connection, or by the first call that succeeds.
	 *
	 * @param Api_Error $e Error met.
	 * @return void
	 */
	public static function flag_auth_problem( Api_Error $e ) {
		if ( ! $e->is_authentication_problem() ) {
			return;
		}

		$code       = '' !== $e->error_code() ? $e->error_code() : 'unauthenticated';
		$tag        = self::key_tag( Settings::api_key() );
		$connection = Settings::connection();
		if ( empty( $connection['id'] ) || ( isset( $connection['auth_problem'], $connection['auth_key_tag'] ) && $code === $connection['auth_problem'] && $tag === $connection['auth_key_tag'] ) ) {
			return;
		}

		$connection['auth_problem'] = $code;
		$connection['auth_key_tag'] = $tag;
		update_option( Settings::OPTION_CONNECTION, $connection, false );
		Logger::warning( sprintf( 'Mzyan refuses the API key (%s): no call is made until it is fixed.', $code ) );
	}

	/**
	 * Clears the refusal noted by flag_auth_problem(), once a call made with the saved key succeeds.
	 *
	 * @return void
	 */
	public static function clear_auth_problem() {
		$connection = Settings::connection();
		if ( empty( $connection['auth_problem'] ) ) {
			return;
		}

		unset( $connection['auth_problem'], $connection['auth_key_tag'] );
		update_option( Settings::OPTION_CONNECTION, $connection, false );
		Plugin::schedule_resume();
	}

	/**
	 * What a missing right allows, in words, followed by its code as Mzyan shows it: a permission of the user's role
	 * (documents.view) or a scope of the key (clients:write).
	 *
	 * @param string $code Permission or scope.
	 * @return string
	 */
	public static function permission_label( $code ) {
		$code   = (string) $code;
		$labels = array(
			'documents.view'   => __( 'view invoices and credit notes', 'mzyan-for-woocommerce' ),
			'documents.create' => __( 'prepare invoices and credit notes', 'mzyan-for-woocommerce' ),
			'documents.issue'  => __( 'issue and send invoices, record payments', 'mzyan-for-woocommerce' ),
			'contacts.view'    => __( 'view clients', 'mzyan-for-woocommerce' ),
			'contacts.manage'  => __( 'create and edit clients', 'mzyan-for-woocommerce' ),
			'clients:read'     => __( 'read clients', 'mzyan-for-woocommerce' ),
			'clients:write'    => __( 'create clients', 'mzyan-for-woocommerce' ),
			'products:read'    => __( 'read products', 'mzyan-for-woocommerce' ),
			'products:write'   => __( 'create products', 'mzyan-for-woocommerce' ),
			'documents:read'   => __( 'read documents', 'mzyan-for-woocommerce' ),
			'documents:write'  => __( 'prepare documents', 'mzyan-for-woocommerce' ),
			'documents:issue'  => __( 'issue documents', 'mzyan-for-woocommerce' ),
			'documents:send'   => __( 'send documents by e-mail', 'mzyan-for-woocommerce' ),
			'payments:write'   => __( 'record payments', 'mzyan-for-woocommerce' ),
			'stock:read'       => __( 'read stock levels', 'mzyan-for-woocommerce' ),
			'stock:write'      => __( 'record stock movements', 'mzyan-for-woocommerce' ),
		);

		return isset( $labels[ $code ] ) ? $labels[ $code ] . ' (' . $code . ')' : $code;
	}

	/**
	 * The site's address without its scheme or final slash. Read from the "home" option rather than home_url(), which
	 * translation plugins change from one language to another.
	 *
	 * @return string
	 */
	private static function site_address() {
		$home = (string) preg_replace( '#^[a-z][a-z0-9+.\-]*://#i', '', trim( (string) get_option( 'home' ) ) );

		return strtolower( untrailingslashit( $home ) );
	}

	/**
	 * A short fingerprint of an API key, keyed with the site's secret keys: tells whether the key changed without
	 * keeping it.
	 *
	 * @param string $key API key.
	 * @return string
	 */
	private static function key_tag( $key ) {
		return '' === $key ? '' : substr( hash_hmac( 'sha256', $key, wp_salt( 'auth' ) ), 0, 16 );
	}
}
