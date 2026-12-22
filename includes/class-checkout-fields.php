<?php
/**
 * The ICE field at checkout.
 *
 * @package MzyanForWooCommerce
 */

namespace Mzyan\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Lets a business customer give its ICE (Identifiant Commun de l'Entreprise, 15 digits), which a Moroccan invoice
 * to a business must show. Optional; checked for its 15 digits. Works with the classic checkout and the Checkout
 * block. Offered only once the shop is connected to Mzyan and the setting is on.
 */
final class Checkout_Fields {

	const BLOCK_FIELD = 'mzyan/ice';

	const CLASSIC_FIELD = 'billing_mzyan_ice';

	/**
	 * Whether the field of the Checkout block was registered in this request.
	 *
	 * @var bool
	 */
	private static $block_registered = false;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function register() {
		// The order screen shows the ICE of an order, and lets the merchant correct it, in every case.
		add_filter( 'woocommerce_admin_billing_fields', array( __CLASS__, 'admin_field' ), 10, 2 );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( __CLASS__, 'show_in_admin' ) );

		if ( ! self::offered() ) {
			return;
		}

		add_filter( 'woocommerce_billing_fields', array( __CLASS__, 'classic_field' ) );
		add_filter( 'woocommerce_process_checkout_field_' . self::CLASSIC_FIELD, array( __CLASS__, 'clean' ) );
		add_filter( 'woocommerce_process_myaccount_field_' . self::CLASSIC_FIELD, array( __CLASS__, 'clean' ) );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate_classic' ), 10, 2 );
		add_action( 'woocommerce_after_save_address_validation', array( __CLASS__, 'validate_address' ), 10, 4 );
		add_action( 'woocommerce_init', array( __CLASS__, 'block_field' ) );
	}

	/**
	 * Whether customers are asked for their ICE: the setting is on and the shop is connected to Mzyan.
	 *
	 * @return bool
	 */
	private static function offered() {
		return Settings::enabled( 'checkout_ice' ) && Account::is_connected();
	}

	/**
	 * Label of the field.
	 *
	 * @return string
	 */
	private static function label() {
		return __( 'ICE (businesses only)', 'mzyan-for-woocommerce' );
	}

	/**
	 * Adds the field after "Company name" on the classic checkout and in My account > Addresses.
	 *
	 * @param array<string, array<string, mixed>> $fields Billing fields.
	 * @return array<string, array<string, mixed>>
	 */
	public static function classic_field( $fields ) {
		$fields[ self::CLASSIC_FIELD ] = array(
			'label'             => self::label(),
			'required'          => false,
			'class'             => array( 'form-row-wide' ),
			'priority'          => 31,
			'autocomplete'      => 'off',
			'custom_attributes' => array(
				'inputmode' => 'numeric',
				'maxlength' => '19',
			),
		);

		return $fields;
	}

	/**
	 * The value typed, as it is kept: the 15 digits of an ICE without its spaces, dots or dashes. Any other value stays
	 * wrong, so that the validation refuses it: its characters other than digits, spaces, dots and dashes become "?",
	 * because WooCommerce cleans the value again before validating it (tags, %xx and entities removed), which could
	 * otherwise turn a wrong value into a valid ICE.
	 *
	 * @param mixed $value Typed value.
	 * @return string
	 */
	public static function clean( $value ) {
		$value = is_array( $value ) ? '?' : (string) $value;
		$ice   = self::normalise( $value );

		return '' !== $ice ? $ice : (string) preg_replace( '/[^0-9\s.\-]/', '?', $value );
	}

	/**
	 * Checks the ICE given on the classic checkout, as it was typed.
	 *
	 * @param array<string, mixed> $data   Posted checkout data.
	 * @param \WP_Error            $errors Errors.
	 * @return void
	 */
	public static function validate_classic( $data, $errors ) {
		$value = self::as_typed( self::CLASSIC_FIELD, isset( $data[ self::CLASSIC_FIELD ] ) ? $data[ self::CLASSIC_FIELD ] : '' );

		if ( '' !== trim( $value ) && '' === self::normalise( $value ) ) {
			$errors->add( 'validation', self::invalid_message() );
		}
	}

	/**
	 * Checks the ICE given in My account > Addresses, as it was typed (WooCommerce checked the form's nonce and set the
	 * value on the customer before this hook; an error notice stops the save).
	 *
	 * @param int          $user_id      User id.
	 * @param string       $address_type "billing" or "shipping".
	 * @param array<mixed> $address      Address fields.
	 * @param \WC_Customer $customer     Customer being saved.
	 * @return void
	 */
	public static function validate_address( $user_id, $address_type, $address, $customer ) {
		unset( $user_id, $address );

		if ( 'billing' !== $address_type || ! $customer instanceof \WC_Customer ) {
			return;
		}

		$value = self::as_typed( self::CLASSIC_FIELD, $customer->get_meta( self::CLASSIC_FIELD ) );
		if ( '' !== trim( $value ) && '' === self::normalise( $value ) ) {
			wc_add_notice( self::invalid_message(), 'error', array( 'id' => self::CLASSIC_FIELD ) );
		}
	}

	/**
	 * The ICE as the customer typed it in a form of the shop (classic checkout, My account): WooCommerce passes it
	 * cleaned (tags and %xx removed), which can turn a wrong value into a valid ICE. The value given when the form did
	 * not send the field.
	 *
	 * @param string $key   Name of the posted field.
	 * @param mixed  $value Value WooCommerce gave.
	 * @return string
	 */
	private static function as_typed( $key, $value ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only called while WooCommerce handles its own form, after it checked the form's nonce.
		if ( ! isset( $_POST[ $key ] ) ) {
			return is_scalar( $value ) ? (string) $value : '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- See above; only compared with the ICE pattern, never stored or shown.
		$typed = wp_unslash( $_POST[ $key ] );

		return is_string( $typed ) ? $typed : '?';
	}

	/**
	 * Registers the field of the Checkout block.
	 *
	 * @return void
	 */
	public static function block_field() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}

		try {
			woocommerce_register_additional_checkout_field(
				array(
					'id'                => self::BLOCK_FIELD,
					'label'             => self::label(),
					'optionalLabel'     => self::label(),
					'location'          => 'contact',
					'type'              => 'text',
					'required'          => false,
					// Only these attributes are allowed here (no "inputmode", unlike the classic field).
					'attributes'        => array(
						'autocomplete' => 'off',
						'maxLength'    => 19,
					),
					// Runs before the validation: keeps a wrong value wrong, so that it is refused, not altered.
					'sanitize_callback' => array( __CLASS__, 'clean' ),
					'validate_callback' => static function ( $value ) {
						// My account > Account details: WooCommerce cleans the posted value before the plugin sees it.
						if ( doing_action( 'woocommerce_save_account_details' ) ) {
							$value = self::as_typed( '_wc_other/' . self::BLOCK_FIELD, $value );
						}

						if ( '' !== trim( (string) $value ) && '' === self::normalise( (string) $value ) ) {
							return new \WP_Error( 'mzyan_invalid_ice', self::invalid_message() );
						}
						return true;
					},
				)
			);
			self::$block_registered = true;
		} catch ( \Exception $error ) {
			// WooCommerce refused the field (an id already taken, an option a later version no longer accepts): the
			// checkout goes on without it.
			Logger::error( 'The ICE field of the Checkout block could not be registered: ' . $error->getMessage() );
		}
	}

	/**
	 * The ICE in the billing details of the order screen, shown and editable, for orders that do not come from the
	 * Checkout block (WooCommerce shows the block's own field).
	 *
	 * @param array<string, array<string, mixed>> $fields Billing fields of the order screen.
	 * @param \WC_Order|false|null                $order  Order.
	 * @return array<string, array<string, mixed>>
	 */
	public static function admin_field( $fields, $order = null ) {
		if ( ! $order instanceof \WC_Order || '' !== self::block_value( $order ) ) {
			return $fields;
		}

		if ( '' === (string) $order->get_meta( '_' . self::CLASSIC_FIELD ) && ! self::offered() ) {
			return $fields;
		}

		$fields['mzyan_ice'] = array(
			'label'           => __( 'ICE', 'mzyan-for-woocommerce' ),
			'show'            => true,
			'wrapper_class'   => 'form-field-wide',
			'update_callback' => array( __CLASS__, 'save_admin_field' ),
		);

		return $fields;
	}

	/**
	 * Saves the ICE corrected on the order screen (WooCommerce checked its nonce and the right to edit the order):
	 * its 15 digits, or nothing. A wrong ICE is not saved.
	 *
	 * @param string    $field_id Field id.
	 * @param string    $value    Value typed.
	 * @param \WC_Order $order    Order.
	 * @return void
	 */
	public static function save_admin_field( $field_id, $value, $order ) {
		unset( $field_id );

		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$value = trim( (string) $value );
		$ice   = self::normalise( $value );

		if ( '' !== $value && '' === $ice ) {
			if ( class_exists( 'WC_Admin_Meta_Boxes' ) ) {
				\WC_Admin_Meta_Boxes::add_error( __( 'The ICE was not changed: an ICE has 15 digits.', 'mzyan-for-woocommerce' ) );
			}
			return;
		}

		$order->update_meta_data( '_' . self::CLASSIC_FIELD, $ice );
	}

	/**
	 * Shows the ICE of an order placed with the Checkout block when its field is no longer registered (setting turned
	 * off, shop disconnected): WooCommerce then no longer shows it.
	 *
	 * @param \WC_Order $order Order.
	 * @return void
	 */
	public static function show_in_admin( $order ) {
		if ( ! $order instanceof \WC_Order || self::$block_registered ) {
			return;
		}

		$ice = self::normalise( self::block_value( $order ) );
		if ( '' === $ice ) {
			return;
		}

		printf(
			'<p><strong>%1$s</strong><br>%2$s</p>',
			esc_html__( 'ICE', 'mzyan-for-woocommerce' ),
			esc_html( $ice )
		);
	}

	/**
	 * ICE of an order (15 digits), or an empty string.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	public static function ice_of( \WC_Order $order ) {
		$candidates = array(
			self::block_value( $order ),
			(string) $order->get_meta( '_' . self::CLASSIC_FIELD ),
		);

		foreach ( $candidates as $value ) {
			$ice = self::normalise( $value );
			if ( '' !== $ice ) {
				return $ice;
			}
		}

		return '';
	}

	/**
	 * The value given in the Checkout block's field, as stored on the order.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	private static function block_value( \WC_Order $order ) {
		return (string) $order->get_meta( '_wc_other/' . self::BLOCK_FIELD );
	}

	/**
	 * The 15 digits of an ICE, or an empty string when it is not one.
	 *
	 * @param string $value Typed value.
	 * @return string
	 */
	public static function normalise( $value ) {
		$digits = preg_replace( '/[\s.\-]/', '', (string) $value );

		return 1 === preg_match( '/^\d{15}$/', (string) $digits ) ? (string) $digits : '';
	}

	/**
	 * Message for a wrong ICE.
	 *
	 * @return string
	 */
	private static function invalid_message() {
		return __( 'The ICE has 15 digits. Check it, or leave the field empty if you are not ordering for a business.', 'mzyan-for-woocommerce' );
	}
}
