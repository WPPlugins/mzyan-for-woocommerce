<?php
/**
 * Finds or creates the Mzyan client of an order.
 *
 * @package MzyanForWooCommerce
 */

namespace Mzyan\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * The Mzyan client an order is invoiced to.
 *
 * A business (with its ICE) is always its own client, found by its ICE before anything is created. An individual is,
 * depending on the settings, their own client or the shop's shared "online customers" client. An existing Mzyan client
 * is never modified: the merchant's data stays theirs.
 *
 * What a customer types at checkout proves nothing, and the invoice prints the name, address, ICE and IF of the client
 * it is made out to. So an existing client is used only when it is the customer account's own (created from one of its
 * orders), or when the order says the same: for an individual, the same e-mail, name and address; for a business, the
 * same ICE, name and e-mail. Otherwise an individual gets a new client (Mzyan allows two with one e-mail), and a
 * business, whose ICE cannot be on two clients, is left for a person to check: with another name, the order or the
 * client is to correct; with the same name but another e-mail, a person confirms that the order comes from it.
 *
 * Only the name, e-mail, address and ICE are sent: never the phone number.
 */
final class Client_Resolver {

	const USER_META = '_mzyan_wc_client';

	const OPTION_SHARED = 'mzyan_wc_shared_client';

	/**
	 * Fields Mzyan may refuse for their shape, which the invoice does not need.
	 *
	 * @var array<int, string>
	 */
	const OPTIONAL_FIELDS = array( 'email', 'address.postal_code', 'address.line2', 'postal_code', 'address_line2' );

	/**
	 * Legal forms left out when two business names are compared: "Atlas Distribution S.A.R.L." is "Atlas Distribution".
	 *
	 * @var array<int, string>
	 */
	const LEGAL_FORMS = array( 'sarl', 'sarlau', 'au', 'sa', 'sas', 'sasu', 'snc', 'scs', 'sca', 'gie', 'ste', 'societe' );

	/**
	 * Pages of search results (100 clients each) read at most.
	 */
	const SEARCH_PAGES = 5;

	/**
	 * API client.
	 *
	 * @var Api_Client
	 */
	private $api;

	/**
	 * Connection details.
	 *
	 * @var array<string, mixed>
	 */
	private $connection;

	/**
	 * Constructor.
	 *
	 * @param Api_Client           $api        API client.
	 * @param array<string, mixed> $connection Connection details.
	 */
	public function __construct( Api_Client $api, array $connection ) {
		$this->api        = $api;
		$this->connection = $connection;
	}

	/**
	 * Mzyan client id for an order.
	 *
	 * @param \WC_Order $order     Order.
	 * @param bool      $confirmed A person confirmed that the order comes from the business that has its ICE.
	 * @return string
	 * @throws Api_Error When Mzyan refuses.
	 * @throws Sync_Error When the order lacks what a business invoice requires, its ICE is another client's, or a person
	 *                    must confirm the client found by its ICE (code "ice_to_confirm").
	 */
	public function resolve( \WC_Order $order, $confirmed = false ) {
		$ice = Checkout_Fields::ice_of( $order );

		if ( '' !== $ice ) {
			return $this->company( $order, $ice, $confirmed );
		}

		if ( 'shared' === Settings::get( 'customer_mode' ) ) {
			return $this->shared();
		}

		return $this->individual( $order );
	}

	/**
	 * Forgets a client id that Mzyan no longer knows (archived or deleted there).
	 *
	 * @param \WC_Order $order     Order.
	 * @param string    $client_id Client id.
	 * @return void
	 */
	public function forget( \WC_Order $order, $client_id ) {
		$org      = (string) $this->connection['id'];
		$customer = $order->get_customer_id();

		if ( $customer ) {
			$map = get_user_meta( $customer, self::USER_META, true );
			if ( is_array( $map ) && isset( $map[ $org ] ) && $map[ $org ] === $client_id ) {
				unset( $map[ $org ] );
				update_user_meta( $customer, self::USER_META, $map );
			}
		}

		$shared = get_option( self::OPTION_SHARED, array() );
		if ( is_array( $shared ) && isset( $shared[ $org ] ) && $shared[ $org ] === $client_id ) {
			unset( $shared[ $org ] );
			update_option( self::OPTION_SHARED, $shared, false );
		}
	}

	/**
	 * A business, identified by its ICE.
	 *
	 * @param \WC_Order $order     Order.
	 * @param string    $ice       ICE (15 digits).
	 * @param bool      $confirmed A person confirmed the client found by the ICE.
	 * @return string
	 * @throws Api_Error When Mzyan refuses.
	 * @throws Sync_Error When the ICE is on another client, its client is to confirm, or the billing address is missing.
	 */
	private function company( \WC_Order $order, $ice, $confirmed ) {
		$name = trim( (string) $order->get_billing_company() );
		if ( '' === $name ) {
			$name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		}

		$found = $this->with_ice( $ice );
		if ( null !== $found ) {
			return $this->company_client( $order, $found, $ice, $name, $confirmed );
		}

		$address = $this->address( $order );

		if ( '' === $address['line1'] || '' === $address['city'] ) {
			throw new Sync_Error( 'company_address_missing', __( 'A business invoice needs the billing address and city of the business. Add them to the order, then try again.', 'mzyan-for-woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
		}

		$body = array(
			'is_company' => true,
			'legal_name' => mb_substr( $name, 0, 190 ),
			'ice'        => $ice,
			'email'      => (string) $order->get_billing_email(),
			'address'    => $address,
		);

		try {
			return $this->create( $order, $body );
		} catch ( Api_Error $error ) {
			if ( 422 !== $error->status() || ! array_key_exists( 'ice', $error->field_errors() ) ) {
				throw $error;
			}
		}

		// The ICE is taken: by a client created meanwhile (another order of the same business), or by a record the
		// search of clients does not show (a supplier, a prospect).
		$found = $this->with_ice( $ice );
		if ( null !== $found ) {
			return $this->company_client( $order, $found, $ice, $name, $confirmed );
		}

		$message = sprintf(
			/* translators: %s: ICE number. */
			__( 'The ICE %s is already on a Mzyan record that is not a client (a supplier or a prospect). If it is this customer, make that record a client in Mzyan; otherwise correct the ICE on the order. Then try again.', 'mzyan-for-woocommerce' ),
			$ice
		);
		throw new Sync_Error( 'ice_taken', $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
	}

	/**
	 * The client that has the order's ICE, when the order may be invoiced to it.
	 *
	 * @param \WC_Order            $order     Order.
	 * @param array<string, mixed> $client    Client with the ICE.
	 * @param string               $ice       ICE.
	 * @param string               $name      Business name on the order.
	 * @param bool                 $confirmed A person confirmed that the order comes from this client.
	 * @return string
	 * @throws Sync_Error When the client is inactive, the order does not show it is this business, or a person must
	 *                    confirm it (code "ice_to_confirm").
	 */
	private function company_client( \WC_Order $order, array $client, $ice, $name, $confirmed ) {
		$label = isset( $client['display_name'] ) && is_string( $client['display_name'] ) ? $client['display_name'] : (string) ( $client['name'] ?? '' );

		if ( ! self::usable( $client ) ) {
			$message = sprintf(
				/* translators: 1: ICE number, 2: name of a Mzyan client. */
				__( 'The ICE %1$s belongs to the Mzyan client "%2$s", which is inactive. If it is this customer, reactivate it in Mzyan; otherwise correct the ICE on the order. Then try again.', 'mzyan-for-woocommerce' ),
				$ice,
				$label
			);
			throw new Sync_Error( 'ice_taken', $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
		}

		if ( (string) $client['id'] === $this->linked( $order ) ) {
			return (string) $client['id'];
		}

		// An ICE is public: typed with any name, it would put that business's name, address and IF on the invoice.
		if ( ! self::same_name( $name, array( $client['legal_name'] ?? '', $client['name'] ?? '' ), true ) ) {
			$message = sprintf(
				/* translators: 1: ICE number, 2: name of a Mzyan client. */
				__( 'The ICE %1$s already belongs to the Mzyan client "%2$s", whose name is not the one on the order. Check the order, then correct the client or the ICE, and try again.', 'mzyan-for-woocommerce' ),
				$ice,
				$label
			);
			throw new Sync_Error( 'ice_other_client', $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
		}

		// The same name is public too: the client's own e-mail, or a person, says that the order comes from it.
		$email = wc_strtolower( trim( (string) $order->get_billing_email() ) );
		if ( $confirmed || ( '' !== $email && isset( $client['email'] ) && wc_strtolower( trim( (string) $client['email'] ) ) === $email ) ) {
			return (string) $client['id'];
		}

		$message = sprintf(
			/* translators: 1: ICE number, 2: name of a Mzyan client. */
			__( 'A client with the ICE %1$s already exists in Mzyan ("%2$s"), but neither the customer account nor the e-mail address of this order is the one of that client. Check that this order really comes from this business, then use "Confirm the client": the invoice will be made out to that client.', 'mzyan-for-woocommerce' ),
			$ice,
			$label
		);
		throw new Sync_Error( 'ice_to_confirm', $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
	}

	/**
	 * An individual, their own client.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 * @throws Api_Error When Mzyan refuses.
	 */
	private function individual( \WC_Order $order ) {
		$linked = $this->linked( $order );
		if ( '' !== $linked ) {
			return $linked;
		}

		$email = wc_strtolower( trim( (string) $order->get_billing_email() ) );
		$name  = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		if ( mb_strlen( $name ) < 2 ) {
			$name = '' !== $email ? $email : __( 'Online customer', 'mzyan-for-woocommerce' );
		}
		$address = $this->address( $order );

		if ( '' !== $email ) {
			// The same e-mail is not enough, anyone can type someone else's: a client is used again only when the invoice
			// prints nothing the customer did not type in this order (the name and the address).
			$found = $this->first(
				$email,
				static function ( array $client ) use ( $email, $name, $address ) {
					return empty( $client['is_company'] ) && self::usable( $client )
						&& isset( $client['email'] ) && wc_strtolower( trim( (string) $client['email'] ) ) === $email
						&& self::same_name( $name, array( $client['name'] ?? '', $client['legal_name'] ?? '' ), false )
						&& self::same_address( $address, $client['address'] ?? array() );
				}
			);
			if ( null !== $found ) {
				return (string) $found['id'];
			}
		}

		$body = array(
			'is_company' => false,
			'name'       => mb_substr( $name, 0, 190 ),
			'email'      => $email,
			'address'    => $address,
		);

		$id = $this->create( $order, $body );

		$customer = $order->get_customer_id();
		if ( $customer ) {
			// The account's own client from now on. Never one that was only found by its e-mail.
			$map = get_user_meta( $customer, self::USER_META, true );
			$map = is_array( $map ) ? $map : array();

			$map[ (string) $this->connection['id'] ] = $id;
			update_user_meta( $customer, self::USER_META, $map );
		}

		return $id;
	}

	/**
	 * The shop's shared client for individuals.
	 *
	 * @return string
	 * @throws Api_Error When Mzyan refuses.
	 */
	private function shared() {
		$org    = (string) $this->connection['id'];
		$shared = get_option( self::OPTION_SHARED, array() );
		$shared = is_array( $shared ) ? $shared : array();

		if ( ! empty( $shared[ $org ] ) ) {
			return (string) $shared[ $org ];
		}

		$name  = __( 'Online shop customers', 'mzyan-for-woocommerce' );
		$found = $this->first(
			$name,
			static function ( array $client ) use ( $name ) {
				return empty( $client['is_company'] ) && self::usable( $client ) && isset( $client['name'] ) && $client['name'] === $name;
			}
		);
		if ( null !== $found ) {
			$shared[ $org ] = (string) $found['id'];
			update_option( self::OPTION_SHARED, $shared, false );

			return $shared[ $org ];
		}

		$body     = array(
			'is_company' => false,
			'name'       => $name,
			'address'    => array( 'country' => $this->shop_country() ),
		);
		$response = $this->api->post( '/clients', $body, Keys::for_step( 'shared_client', 0, $body ) );
		$id       = isset( $response['data']['id'] ) ? (string) $response['data']['id'] : '';

		if ( '' === $id ) {
			throw new Api_Error( __( 'Mzyan did not return the new client.', 'mzyan-for-woocommerce' ), 502, 'invalid_response' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
		}

		$shared[ $org ] = $id;
		update_option( self::OPTION_SHARED, $shared, false );

		return $id;
	}

	/**
	 * Creates a client; when Mzyan only refuses the shape of optional fields (an e-mail address or a postal code written
	 * in an unusual way, for instance), creates it once more without them.
	 *
	 * @param \WC_Order            $order Order.
	 * @param array<string, mixed> $body  Client fields.
	 * @return string
	 * @throws Api_Error When Mzyan refuses.
	 */
	private function create( \WC_Order $order, array $body ) {
		$body = $this->without_empty( $body );

		try {
			$response = $this->api->post( '/clients', $body, Keys::for_step( 'client', $order, $body ) );
		} catch ( Api_Error $error ) {
			$fields = array_keys( $error->field_errors() );
			if ( 422 !== $error->status() || empty( $fields ) || array_diff( $fields, self::OPTIONAL_FIELDS ) ) {
				throw $error;
			}

			foreach ( $fields as $field ) {
				if ( 0 === strpos( $field, 'address.' ) ) {
					unset( $body['address'][ substr( $field, 8 ) ] );
				} else {
					unset( $body[ $field ] );
				}
			}
			unset( $body['address']['postal_code'], $body['address']['line2'] );

			Logger::info( sprintf( 'Order %d: client created without the fields Mzyan refused (%s).', $order->get_id(), implode( ', ', $fields ) ) );
			$response = $this->api->post( '/clients', $body, Keys::for_step( 'client_retry', $order, $body ) );
		}

		$id = isset( $response['data']['id'] ) ? (string) $response['data']['id'] : '';
		if ( '' === $id ) {
			throw new Api_Error( __( 'Mzyan did not return the new client.', 'mzyan-for-woocommerce' ), 502, 'invalid_response' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain text, escaped where it is shown.
		}

		return $id;
	}

	/**
	 * The client with an ICE, active or not.
	 *
	 * @param string $ice ICE (15 digits).
	 * @return array<string, mixed>|null
	 * @throws Api_Error When Mzyan refuses.
	 */
	private function with_ice( $ice ) {
		return $this->first(
			$ice,
			static function ( array $client ) use ( $ice ) {
				return isset( $client['ice'] ) && preg_replace( '/\D/', '', (string) $client['ice'] ) === $ice;
			}
		);
	}

	/**
	 * The first client found by a search that meets a condition. Archived clients are not searched.
	 *
	 * @param string   $text  Text searched (ICE, e-mail, name).
	 * @param callable $fits  Condition on a client (array), true when it fits.
	 * @return array<string, mixed>|null
	 * @throws Api_Error When Mzyan refuses.
	 */
	private function first( $text, callable $fits ) {
		$query = array(
			'q'     => mb_substr( $text, 0, 100 ),
			'limit' => 100,
		);

		for ( $page = 0; $page < self::SEARCH_PAGES; $page++ ) {
			$response = $this->api->get( '/clients', $query );
			$rows     = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : array();

			foreach ( $rows as $row ) {
				if ( is_array( $row ) && ! empty( $row['id'] ) && ! empty( $row['is_client'] ) && $fits( $row ) ) {
					return $row;
				}
			}

			$cursor = isset( $response['meta']['next_cursor'] ) && is_string( $response['meta']['next_cursor'] ) ? $response['meta']['next_cursor'] : '';
			if ( '' === $cursor || empty( $response['meta']['has_more'] ) ) {
				break;
			}
			$query['cursor'] = $cursor;
		}

		return null;
	}

	/**
	 * The client created for the order's customer account, or an empty string.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	private function linked( \WC_Order $order ) {
		$customer = $order->get_customer_id();
		$map      = $customer ? get_user_meta( $customer, self::USER_META, true ) : array();
		$org      = (string) $this->connection['id'];

		return is_array( $map ) && ! empty( $map[ $org ] ) ? (string) $map[ $org ] : '';
	}

	/**
	 * Whether an invoice can be made out to a client: neither archived nor inactive.
	 *
	 * @param array<string, mixed> $client Client.
	 * @return bool
	 */
	private static function usable( array $client ) {
		return empty( $client['archived'] ) && ( ! isset( $client['is_active'] ) || ! empty( $client['is_active'] ) );
	}

	/**
	 * Whether a name typed on the order is one of a client's names. Case, accents, punctuation, the order of the words
	 * and, for a business, its legal form do not count.
	 *
	 * @param string            $typed   Name on the order.
	 * @param array<int, mixed> $names   The client's names.
	 * @param bool              $company Whether they are a business's names.
	 * @return bool
	 */
	private static function same_name( $typed, array $names, $company ) {
		$key = self::name_key( $typed, $company );

		foreach ( $names as $name ) {
			if ( '' !== $key && is_string( $name ) && self::name_key( $name, $company ) === $key ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A name reduced to what tells it apart: its words, plain and sorted, without a business's legal form.
	 *
	 * @param string $name    Name.
	 * @param bool   $company Whether it is a business's name.
	 * @return string
	 */
	private static function name_key( $name, $company ) {
		$words = preg_split( '/ /', self::plain( $name ), -1, PREG_SPLIT_NO_EMPTY );
		$words = is_array( $words ) ? $words : array();
		if ( $company ) {
			$words = array_diff( $words, self::LEGAL_FORMS );
		}
		sort( $words );

		return implode( ' ', $words );
	}

	/**
	 * Whether a client's address prints nothing else than the order's: each part it has is the order's, written the
	 * same way or not.
	 *
	 * @param array<string, string> $typed  The order's address, in Mzyan's fields.
	 * @param mixed                 $client The client's address.
	 * @return bool
	 */
	private static function same_address( array $typed, $client ) {
		$client = is_array( $client ) ? $client : array();

		foreach ( $typed as $part => $value ) {
			$printed = isset( $client[ $part ] ) && is_scalar( $client[ $part ] ) ? self::plain( (string) $client[ $part ] ) : '';
			if ( '' !== $printed && self::plain( $value ) !== $printed ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * A text in lower case, without accents, and with single spaces in place of punctuation ("S.A.R.L." is "sarl").
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function plain( $text ) {
		$text = (string) preg_replace( '/\p{Mn}+/u', '', remove_accents( (string) $text ) );
		$text = wc_strtolower( str_replace( '.', '', $text ) );

		return trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $text ) );
	}

	/**
	 * Billing address of an order, in Mzyan's fields.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<string, string>
	 */
	private function address( \WC_Order $order ) {
		$country = strtoupper( (string) $order->get_billing_country() );

		return array(
			'line1'       => mb_substr( trim( (string) $order->get_billing_address_1() ), 0, 190 ),
			'line2'       => mb_substr( trim( (string) $order->get_billing_address_2() ), 0, 190 ),
			'postal_code' => mb_substr( trim( (string) $order->get_billing_postcode() ), 0, 20 ),
			'city'        => mb_substr( trim( (string) $order->get_billing_city() ), 0, 80 ),
			'country'     => 2 === strlen( $country ) ? $country : $this->shop_country(),
		);
	}

	/**
	 * The shop's country.
	 *
	 * @return string
	 */
	private function shop_country() {
		$country = function_exists( 'WC' ) && WC()->countries ? strtoupper( (string) WC()->countries->get_base_country() ) : '';

		return 2 === strlen( $country ) ? $country : 'MA';
	}

	/**
	 * Removes empty values, so that Mzyan keeps its defaults.
	 *
	 * @param array<string, mixed> $body Fields.
	 * @return array<string, mixed>
	 */
	private function without_empty( array $body ) {
		foreach ( $body as $key => $value ) {
			if ( is_array( $value ) ) {
				$body[ $key ] = $this->without_empty( $value );
			} elseif ( '' === $value || null === $value ) {
				unset( $body[ $key ] );
			}
		}

		return $body;
	}
}
