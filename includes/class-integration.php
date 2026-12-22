<?php
/**
 * Settings screen: WooCommerce > Settings > Integration > Mzyan.
 *
 * @package MzyanForWooCommerce
 */

namespace Mzyan\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's settings, as a WooCommerce integration (WooCommerce handles the form, its nonce and the
 * manage_woocommerce capability). Nothing is sent to Mzyan before the merchant saves an API key here.
 */
class Integration extends \WC_Integration {

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = 'mzyan';
		$this->method_title       = __( 'Mzyan', 'mzyan-for-woocommerce' );
		$this->method_description = sprintf(
			/* translators: %s: link to mzyan.com, where an account is created. */
			__( 'Turns your orders into Mzyan invoices and your refunds into credit notes. You need a Mzyan account (create one on %s) and an API key, created in Mzyan under Settings > Integrations.', 'mzyan-for-woocommerce' ),
			'<a href="' . esc_url( 'https://mzyan.com/' ) . '">mzyan.com</a>'
		);

		add_action( 'woocommerce_update_options_integration_' . $this->id, array( $this, 'save' ) );
	}

	/**
	 * Fields, built when the settings screen needs them (never on the shop's pages).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_form_fields() {
		if ( empty( $this->form_fields ) ) {
			$this->init_form_fields();
		}

		return parent::get_form_fields();
	}

	/**
	 * Fields.
	 *
	 * @return void
	 */
	public function init_form_fields() {
		$connection = Settings::connection();
		$meta       = Account::meta();
		$defaults   = Settings::defaults();

		$exemptions = array( '' => __( 'The default reason of your Mzyan business', 'mzyan-for-woocommerce' ) );
		$allowed    = isset( $connection['exemption_options'] ) && is_array( $connection['exemption_options'] ) ? $connection['exemption_options'] : array();
		foreach ( $allowed as $code ) {
			$reason = isset( $meta['exemption_reasons'][ $code ] ) && is_array( $meta['exemption_reasons'][ $code ] ) ? $meta['exemption_reasons'][ $code ] : array();
			// Only a reason Mzyan prints as it is: not "Other", which needs an article of law written by a person.
			if ( isset( $reason['label'] ) && ! empty( $reason['mention'] ) && empty( $reason['requires_article'] ) ) {
				$exemptions[ $code ] = $reason['label'];
			}
		}

		$exemption_help = __( 'Printed on invoices that have a line without VAT.', 'mzyan-for-woocommerce' );
		$saved_reason   = (string) Settings::get( 'exemption_reason' );
		if ( '' !== $saved_reason && ! isset( $exemptions[ $saved_reason ] ) ) {
			$exemption_help .= ' <span class="mzyan-wc-warning">' . esc_html(
				sprintf(
					/* translators: %s: name of the reason saved before. */
					__( 'The saved reason, "%s", cannot be used on an invoice: invoices with a line without VAT will be refused until you choose another reason and save.', 'mzyan-for-woocommerce' ),
					isset( $meta['exemption_reasons'][ $saved_reason ]['label'] ) ? (string) $meta['exemption_reasons'][ $saved_reason ]['label'] : $saved_reason
				)
			) . '</span>';
		}

		$banks = array( '' => __( 'The default account of your Mzyan business', 'mzyan-for-woocommerce' ) );
		if ( isset( $connection['bank_accounts'] ) && is_array( $connection['bank_accounts'] ) ) {
			foreach ( $connection['bank_accounts'] as $account ) {
				$banks[ $account['id'] ] = '' !== $account['title'] ? $account['title'] : $account['bank_name'];
			}
		}

		$this->form_fields = array(
			'connection_title'         => array(
				'title' => __( 'Connection', 'mzyan-for-woocommerce' ),
				'type'  => 'title',
			),
			'connection'               => array(
				'title' => __( 'Mzyan business', 'mzyan-for-woocommerce' ),
				'type'  => 'mzyan_connection',
			),
			'api_key'                  => array(
				'title'       => __( 'API key', 'mzyan-for-woocommerce' ),
				'type'        => 'mzyan_api_key',
				'description' => __( 'Create a key in Mzyan, under Settings > Integrations, with these rights: clients (read, write), products (read), documents (read, write, issue), payments (write); also documents (send) to e-mail invoices, products (write) to create articles and stock (read) to update stock levels. The key is stored encrypted. Safer still: define it in wp-config.php (MZYAN_WC_API_KEY), and in Mzyan limit the key to the IP addresses of your server.', 'mzyan-for-woocommerce' ),
			),

			'invoices_title'           => array(
				'title' => __( 'Invoices', 'mzyan-for-woocommerce' ),
				'type'  => 'title',
			),
			'trigger_statuses'         => array(
				'title'       => __( 'Invoice orders when they become', 'mzyan-for-woocommerce' ),
				'type'        => 'multiselect',
				'class'       => 'wc-enhanced-select',
				'options'     => self::trigger_choices(),
				'default'     => $defaults['trigger_statuses'],
				'description' => __( 'When invoices are issued automatically, an order that is not paid yet (cash on delivery, bank transfer) gets a draft invoice, issued once the order is paid or completed. Leave empty to invoice only with the "Create the invoice" button of each order.', 'mzyan-for-woocommerce' ),
				'desc_tip'    => false,
			),
			'issue_mode'               => array(
				'title'       => __( 'Invoices are', 'mzyan-for-woocommerce' ),
				'type'        => 'select',
				'options'     => array(
					'auto'  => __( 'Issued (final number) and settled when the order is paid', 'mzyan-for-woocommerce' ),
					'draft' => __( 'Left as drafts, to check and issue in Mzyan', 'mzyan-for-woocommerce' ),
				),
				'default'     => $defaults['issue_mode'],
				'description' => __( 'An issued invoice has its final number and can no longer be changed: corrections go through credit notes.', 'mzyan-for-woocommerce' ),
			),
			'send_email'               => array(
				'title'   => __( 'E-mail', 'mzyan-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Have Mzyan e-mail the issued invoice to the customer', 'mzyan-for-woocommerce' ),
				'default' => $defaults['send_email'],
			),
			'invoice_note'             => array(
				'title'       => __( 'Note on the invoice', 'mzyan-for-woocommerce' ),
				'type'        => 'text',
				'placeholder' => __( 'Online order #{order_number}', 'mzyan-for-woocommerce' ),
				'description' => __( 'Available tags: {order_number}, {order_date}.', 'mzyan-for-woocommerce' ),
				'default'     => '',
			),
			'exemption_reason'         => array(
				'title'       => __( 'Reason for 0 % VAT', 'mzyan-for-woocommerce' ),
				'type'        => 'select',
				'options'     => $exemptions,
				'default'     => '',
				'description' => $exemption_help,
			),

			'payments_title'           => array(
				'title' => __( 'Payments', 'mzyan-for-woocommerce' ),
				'type'  => 'title',
			),
			'record_payments'          => array(
				'title'   => __( 'Record payments', 'mzyan-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Record the payment of paid orders on their invoice', 'mzyan-for-woocommerce' ),
				'default' => $defaults['record_payments'],
			),
			'gateway_methods'          => array(
				'title'       => __( 'Payment methods', 'mzyan-for-woocommerce' ),
				'type'        => 'mzyan_gateways',
				'description' => __( 'How each payment method of your shop is recorded in Mzyan.', 'mzyan-for-woocommerce' ),
			),
			'bank_account'             => array(
				'title'   => __( 'Account receiving transfers', 'mzyan-for-woocommerce' ),
				'type'    => 'select',
				'options' => $banks,
				'default' => '',
			),

			'customers_title'          => array(
				'title' => __( 'Customers', 'mzyan-for-woocommerce' ),
				'type'  => 'title',
			),
			'customer_mode'            => array(
				'title'       => __( 'Individual customers', 'mzyan-for-woocommerce' ),
				'type'        => 'select',
				'options'     => array(
					'per_customer' => __( 'One Mzyan client per customer', 'mzyan-for-woocommerce' ),
					'shared'       => __( 'One shared client, "Online shop customers"', 'mzyan-for-woocommerce' ),
				),
				'default'     => $defaults['customer_mode'],
				'description' => __( 'A business that gives its ICE always has its own client in Mzyan.', 'mzyan-for-woocommerce' ),
			),
			'checkout_ice'             => array(
				'title'   => __( 'ICE at checkout', 'mzyan-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Let business customers give their ICE (optional field)', 'mzyan-for-woocommerce' ),
				'default' => $defaults['checkout_ice'],
			),

			'products_title'           => array(
				'title' => __( 'Products', 'mzyan-for-woocommerce' ),
				'type'  => 'title',
			),
			'link_products'            => array(
				'title'   => __( 'Articles', 'mzyan-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Link invoice lines to the Mzyan article whose reference is the product SKU (Mzyan stock follows the sales)', 'mzyan-for-woocommerce' ),
				'default' => $defaults['link_products'],
			),
			'create_products'          => array(
				'title'   => __( 'Missing articles', 'mzyan-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Create the Mzyan article of a product that has a SKU but no article yet', 'mzyan-for-woocommerce' ),
				'default' => $defaults['create_products'],
			),
			'stock_sync'               => array(
				'title'       => __( 'Stock', 'mzyan-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Update the stock of products from Mzyan every 15 minutes', 'mzyan-for-woocommerce' ),
				'default'     => $defaults['stock_sync'],
				'description' => self::stock_status(),
			),

			'refunds_title'            => array(
				'title' => __( 'Refunds and cancellations', 'mzyan-for-woocommerce' ),
				'type'  => 'title',
			),
			'credit_notes'             => array(
				'title'   => __( 'Refunds', 'mzyan-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Turn each refund of an invoiced order into a credit note', 'mzyan-for-woocommerce' ),
				'default' => $defaults['credit_notes'],
			),
			'cancelled_orders'         => array(
				'title'   => __( 'Cancelled orders', 'mzyan-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Delete the draft invoice, or credit the issued invoice, of a cancelled order', 'mzyan-for-woocommerce' ),
				'default' => $defaults['cancelled_orders'],
			),

			'account_title'            => array(
				'title' => __( 'Customer account', 'mzyan-for-woocommerce' ),
				'type'  => 'title',
			),
			'my_account_download'      => array(
				'title'   => __( 'Invoice download', 'mzyan-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Let customers download their invoice (PDF) from My account', 'mzyan-for-woocommerce' ),
				'default' => $defaults['my_account_download'],
			),

			'advanced_title'           => array(
				'title' => __( 'Advanced', 'mzyan-for-woocommerce' ),
				'type'  => 'title',
			),
			'debug_log'                => array(
				'title'       => __( 'Debug log', 'mzyan-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Log every exchange with Mzyan', 'mzyan-for-woocommerce' ),
				'default'     => $defaults['debug_log'],
				'description' => sprintf(
					/* translators: %s: link to the WooCommerce logs screen. */
					__( 'API keys are never logged; e-mail addresses and long numbers (ICE, phone) are masked. Errors are always logged. Logs: %s (source "mzyan-for-woocommerce").', 'mzyan-for-woocommerce' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=wc-status&tab=logs' ) ) . '">' . esc_html__( 'WooCommerce > Status > Logs', 'mzyan-for-woocommerce' ) . '</a>'
				),
			),
			'delete_data_on_uninstall' => array(
				'title'       => __( 'Uninstall', 'mzyan-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Also delete the links between orders and Mzyan invoices when the plugin is deleted', 'mzyan-for-woocommerce' ),
				'default'     => $defaults['delete_data_on_uninstall'],
				'description' => __( 'Settings are always deleted. The invoices themselves stay in Mzyan.', 'mzyan-for-woocommerce' ),
			),
		);
	}

	/**
	 * Order statuses that can trigger an invoice.
	 *
	 * @return array<string, string>
	 */
	private static function trigger_choices() {
		$statuses = wc_get_order_statuses();
		foreach ( array( 'wc-pending', 'wc-failed', 'wc-cancelled', 'wc-refunded', 'wc-checkout-draft' ) as $excluded ) {
			unset( $statuses[ $excluded ] );
		}

		return $statuses;
	}

	/**
	 * Settings screen, with the errors of the last save on top.
	 *
	 * @return void
	 */
	public function admin_options() {
		// A key defined in wp-config.php replaces the one saved here, which is then not kept in the database.
		if ( Settings::key_from_constant() ) {
			delete_option( Settings::OPTION_API_KEY );
		}

		$this->display_errors();
		parent::admin_options();
	}

	/**
	 * The connected business, or what to do to connect one.
	 *
	 * @param string               $key  Field key.
	 * @param array<string, mixed> $data Field.
	 * @return string
	 */
	public function generate_mzyan_connection_html( $key, $data ) {
		$rows = array();

		if ( Settings::api_key_unreadable() ) {
			$rows[] = '<p class="mzyan-wc-warning">' . esc_html__( 'The saved key can no longer be read (the security keys of this site changed). Enter it again.', 'mzyan-for-woocommerce' ) . '</p>';
		} elseif ( '' === Settings::api_key() ) {
			$rows[] = '<p>' . esc_html__( 'Not connected. Enter an API key below, then save.', 'mzyan-for-woocommerce' ) . '</p>';
		} else {
			try {
				$connection = Account::current();
				$name       = '' !== $connection['legal_name'] ? $connection['legal_name'] : $connection['name'];
				$rows[]     = '<p><strong>' . esc_html( $name ) . '</strong>' . ( '' !== $connection['ice'] ? ' · ' . esc_html__( 'ICE', 'mzyan-for-woocommerce' ) . ' ' . esc_html( $connection['ice'] ) : '' ) . '</p>';
				$rows[]     = '<p>' . ( $connection['charges_tva']
					? esc_html__( 'Charges VAT.', 'mzyan-for-woocommerce' )
					: esc_html__( 'Does not charge VAT: invoices are made out without VAT.', 'mzyan-for-woocommerce' ) )
					. ' ' . sprintf(
						/* translators: %s: currency code. */
						esc_html__( 'Books kept in %s.', 'mzyan-for-woocommerce' ),
						esc_html( $connection['currency'] )
					) . '</p>';

				if ( strtoupper( get_woocommerce_currency() ) !== strtoupper( (string) $connection['currency'] ) ) {
					$rows[] = '<p class="mzyan-wc-warning">' . sprintf(
						/* translators: 1: shop currency, 2: currency of the Mzyan business. */
						esc_html__( 'Your shop sells in %1$s and your Mzyan business keeps its books in %2$s: orders in %1$s cannot be invoiced automatically.', 'mzyan-for-woocommerce' ),
						esc_html( get_woocommerce_currency() ),
						esc_html( $connection['currency'] )
					) . '</p>';
				}

				$missing = array_merge( (array) $connection['missing_rights'], isset( $connection['missing_scopes'] ) ? (array) $connection['missing_scopes'] : array() );
				if ( $missing ) {
					$rows[] = '<p class="mzyan-wc-warning">' . sprintf(
						/* translators: %s: list of missing rights. */
						esc_html__( 'This key or its Mzyan user lacks rights the plugin needs: %s.', 'mzyan-for-woocommerce' ),
						esc_html( implode( ', ', array_map( array( Account::class, 'permission_label' ), array_map( 'strval', $missing ) ) ) )
					) . '</p>';
				}

				if ( ! Settings::key_from_constant() ) {
					$rows[] = '<p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=mzyan_wc_disconnect' ), 'mzyan_wc_disconnect' ) ) . '">' . esc_html__( 'Disconnect', 'mzyan-for-woocommerce' ) . '</a></p>';
				}
			} catch ( Api_Error $error ) {
				$rows[] = '<p class="mzyan-wc-warning">' . esc_html( mb_substr( $error->full_message(), 0, 300 ) ) . '</p>';
			}
		}

		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo esc_html( $data['title'] ); ?></th>
			<td class="forminp mzyan-wc-connection"><?php echo wp_kses_post( implode( '', $rows ) ); ?></td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * The API key field: never shows the saved key, only its first and last characters.
	 *
	 * @param string               $key  Field key.
	 * @param array<string, mixed> $data Field.
	 * @return string
	 */
	public function generate_mzyan_api_key_html( $key, $data ) {
		$field_key = $this->get_field_key( $key );
		$hint      = Settings::api_key_hint();

		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="<?php echo esc_attr( $field_key ); ?>"><?php echo esc_html( $data['title'] ); ?></label>
			</th>
			<td class="forminp">
				<?php if ( Settings::key_from_constant() ) : ?>
					<p><?php esc_html_e( 'Defined in wp-config.php (MZYAN_WC_API_KEY).', 'mzyan-for-woocommerce' ); ?> <code><?php echo esc_html( $hint ); ?></code></p>
				<?php else : ?>
					<input class="input-text regular-input" type="password" name="<?php echo esc_attr( $field_key ); ?>" id="<?php echo esc_attr( $field_key ); ?>" value="" autocomplete="off" spellcheck="false" placeholder="<?php echo esc_attr( '' !== $hint ? $hint : 'mz_live_…' ); ?>" />
					<?php if ( '' !== $hint ) : ?>
						<p class="description"><?php esc_html_e( 'Leave empty to keep the current key.', 'mzyan-for-woocommerce' ); ?></p>
					<?php endif; ?>
				<?php endif; ?>
				<p class="description"><?php echo esc_html( $data['description'] ); ?></p>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * One select per payment method of the shop.
	 *
	 * @param string               $key  Field key.
	 * @param array<string, mixed> $data Field.
	 * @return string
	 */
	public function generate_mzyan_gateways_html( $key, $data ) {
		$field_key = $this->get_field_key( $key );
		$choices   = Payment_Methods::choices();
		$gateways  = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();

		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo esc_html( $data['title'] ); ?></th>
			<td class="forminp">
				<table class="mzyan-wc-gateways" role="presentation">
					<?php foreach ( $gateways as $gateway ) : ?>
						<?php $current = Payment_Methods::for_gateway( $gateway->id ); ?>
						<tr>
							<td><label for="<?php echo esc_attr( $field_key . '_' . $gateway->id ); ?>"><?php echo esc_html( wp_strip_all_tags( $gateway->get_method_title() ) ); ?></label></td>
							<td>
								<select name="<?php echo esc_attr( $field_key . '[' . $gateway->id . ']' ); ?>" id="<?php echo esc_attr( $field_key . '_' . $gateway->id ); ?>">
									<?php foreach ( $choices as $value => $label ) : ?>
										<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $current, $value ); ?>><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
					<?php endforeach; ?>
				</table>
				<p class="description"><?php echo esc_html( $data['description'] ); ?></p>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Nothing to save for the connection panel.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Posted value.
	 * @return string
	 */
	public function validate_connection_field( $key, $value ) {
		unset( $key, $value );

		return '';
	}

	/**
	 * Checks a new key with Mzyan before keeping it; never stores it in the settings array.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Posted value.
	 * @return string
	 * @throws \Exception When the key is wrong or refused (shown at the top of the screen, the old key stays).
	 */
	public function validate_api_key_field( $key, $value ) {
		unset( $key );

		$value = is_string( $value ) ? trim( wp_unslash( $value ) ) : '';
		if ( '' === $value || Settings::key_from_constant() ) {
			return '';
		}

		if ( ! Settings::looks_like_api_key( $value ) ) {
			throw new \Exception( esc_html__( 'This is not a Mzyan API key (it starts with mz_live_).', 'mzyan-for-woocommerce' ) );
		}

		try {
			Account::connect( $value, true );
		} catch ( Api_Error $error ) {
			throw new \Exception(
				sprintf(
					/* translators: %s: Mzyan's answer. */
					esc_html__( 'Mzyan refused this key: %s', 'mzyan-for-woocommerce' ),
					esc_html( mb_substr( $error->full_message(), 0, 300 ) )
				)
			);
		}

		Settings::save_api_key( $value );

		return '';
	}

	/**
	 * Trigger statuses: only real ones.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Posted value.
	 * @return array<int, string>
	 */
	public function validate_trigger_statuses_field( $key, $value ) {
		unset( $key );
		$allowed = array_keys( self::trigger_choices() );
		$value   = is_array( $value ) ? array_map( 'sanitize_text_field', wp_unslash( $value ) ) : array();

		return array_values( array_intersect( $value, $allowed ) );
	}

	/**
	 * Payment method of each gateway: only Mzyan's methods.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Posted value.
	 * @return array<string, string>
	 */
	public function validate_gateway_methods_field( $key, $value ) {
		unset( $key );
		$choices = Payment_Methods::choices();
		$clean   = array();

		if ( is_array( $value ) ) {
			foreach ( wp_unslash( $value ) as $gateway_id => $method ) {
				$gateway_id = preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $gateway_id );
				$method     = sanitize_key( (string) $method );
				if ( '' !== $gateway_id && array_key_exists( $method, $choices ) ) {
					$clean[ $gateway_id ] = $method;
				}
			}
		}

		return $clean;
	}

	/**
	 * A select: only one of its options.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Posted value.
	 * @return string
	 */
	public function validate_select_field( $key, $value ) {
		$fields  = $this->get_form_fields();
		$value   = is_string( $value ) ? sanitize_text_field( wp_unslash( $value ) ) : '';
		$options = isset( $fields[ $key ]['options'] ) ? array_map( 'strval', array_keys( $fields[ $key ]['options'] ) ) : array();

		if ( in_array( $value, $options, true ) ) {
			return $value;
		}

		return isset( $fields[ $key ]['default'] ) ? (string) $fields[ $key ]['default'] : '';
	}

	/**
	 * The note template: plain text.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Posted value.
	 * @return string
	 */
	public function validate_invoice_note_field( $key, $value ) {
		unset( $key );

		return is_string( $value ) ? mb_substr( sanitize_text_field( wp_unslash( $value ) ), 0, 500 ) : '';
	}

	/**
	 * Saves the settings screen; then the stock job follows the setting.
	 *
	 * @return void
	 */
	public function save() {
		$this->process_admin_options();
		Stock_Sync::schedule();
	}

	/**
	 * The last stock update, under the stock setting.
	 *
	 * @return string
	 */
	private static function stock_status() {
		$text   = __( 'Only for products that manage their stock and whose SKU is a Mzyan article reference. Orders not yet invoiced in Mzyan are deducted.', 'mzyan-for-woocommerce' );
		$status = get_option( Stock_Sync::OPTION_STATUS, array() );

		if ( is_array( $status ) && ! empty( $status['at'] ) ) {
			$when = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $status['at'] );
			if ( ! empty( $status['error'] ) ) {
				/* translators: 1: date, 2: error. */
				$text .= ' ' . sprintf( __( 'Last update failed on %1$s: %2$s', 'mzyan-for-woocommerce' ), $when, mb_substr( (string) $status['error'], 0, 300 ) );
			} else {
				$updated = isset( $status['updated'] ) ? (int) $status['updated'] : 0;
				/* translators: 1: date, 2: number of products updated. */
				$text .= ' ' . sprintf( _n( 'Last update: %1$s, %2$d product changed.', 'Last update: %1$s, %2$d products changed.', $updated, 'mzyan-for-woocommerce' ), $when, $updated );

				// Only what the merchant can act on. Products left for the next pass (an order placed during the update)
				// and references without a product are normal, and not shown.
				$conflicts = isset( $status['conflicts'] ) ? (int) $status['conflicts'] : 0;
				if ( $conflicts > 0 ) {
					/* translators: %d: number of Mzyan article references. */
					$text .= ' ' . sprintf( _n( '%d Mzyan reference matches more than one product: not updated.', '%d Mzyan references match more than one product: not updated.', $conflicts, 'mzyan-for-woocommerce' ), $conflicts );
				}
			}
		}

		// Shown as a field description (HTML allowed there): the error text from Mzyan is plain text.
		return esc_html( $text );
	}
}
