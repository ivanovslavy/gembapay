<?php
/**
 * GembaPay Payment Gateway
 *
 * @package GembaPay
 */

defined( 'ABSPATH' ) || exit;

/**
 * GembaPay Gateway Class
 */
class GembaPay_Gateway extends WC_Payment_Gateway {

	/**
	 * How long a refund started from WooCommerce waits for its own payment.refunded webhook (seconds).
	 * GembaPay sends that webhook before it answers the refund request.
	 */
	const REFUND_PENDING_TTL = 600;

	/**
	 * Secret settings and the wp-config.php constants that can hold them instead (since 1.6.6).
	 */
	const SECRET_CONSTANTS = array(
		'api_key'        => 'GEMBAPAY_API_KEY',
		'test_api_key'   => 'GEMBAPAY_TEST_API_KEY',
		'webhook_secret' => 'GEMBAPAY_WEBHOOK_SECRET',
	);

	/**
	 * API instances by mode.
	 *
	 * @var GembaPay_API[]
	 */
	private $apis = array();

	/**
	 * Live API key (gembapay_live_…).
	 *
	 * @var string
	 */
	public $api_key = '';

	/**
	 * Test API key (gembapay_test_…).
	 *
	 * @var string
	 */
	public $test_api_key = '';

	/**
	 * Test mode on.
	 *
	 * @var bool
	 */
	public $testmode = false;

	/**
	 * Webhook secret (one per GembaPay account, used for test and live).
	 *
	 * @var string
	 */
	public $webhook_secret = '';

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id                 = 'gembapay';
		$this->icon               = GEMBAPAY_PLUGIN_URL . 'assets/images/gembapay-logo.png';
		$this->has_fields         = false;
		$this->method_title       = __( 'GembaPay', 'ivanov-payment-gateway-with-gembapay' );
		$this->method_description = __( 'Accept cards (incl. Apple Pay and Google Pay), Revolut Pay, Bancontact, EPS, BLIK and PayPal with the GembaPay checkout. Refunds can be made from the order screen.', 'ivanov-payment-gateway-with-gembapay' );
		$this->supports           = array(
			'products',
			'refunds',
		);

		$this->init_form_fields();
		$this->init_settings();

		$this->title          = $this->get_option( 'title' );
		$this->description    = $this->get_option( 'description' );
		$this->enabled        = $this->get_option( 'enabled' );
		$this->api_key        = trim( (string) $this->get_option( 'api_key' ) );
		$this->test_api_key   = trim( (string) $this->get_option( 'test_api_key' ) );
		$this->webhook_secret = trim( (string) $this->get_option( 'webhook_secret' ) );

		if ( isset( $this->settings['testmode'] ) ) {
			$this->testmode = 'yes' === $this->settings['testmode'];
		} elseif ( 0 === strpos( $this->api_key, 'gembapay_test_' ) ) {
			// Settings saved by 1.3.x and earlier had one key field; a test key there means test mode.
			// Shown that way on the settings form too, so saving it keeps the key.
			$this->testmode                 = true;
			$this->test_api_key             = $this->api_key;
			$this->api_key                  = '';
			$this->settings['testmode']     = 'yes';
			$this->settings['test_api_key'] = $this->test_api_key;
			$this->settings['api_key']      = '';
		}

		// Keys defined in wp-config.php win over the saved settings (they are then not stored in the database).
		foreach ( self::SECRET_CONSTANTS as $field => $constant ) {
			$value = self::secret_constant( $field );
			if ( '' !== $value ) {
				$this->{$field} = $value;
			}
		}

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'thankyou_page' ) );
		add_action( 'woocommerce_email_before_order_table', array( $this, 'email_instructions' ), 10, 3 );
	}

	/**
	 * Initialize Gateway Settings Form Fields
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'         => array(
				'title'   => __( 'Enable/Disable', 'ivanov-payment-gateway-with-gembapay' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable GembaPay', 'ivanov-payment-gateway-with-gembapay' ),
				'default' => 'no',
			),
			'title'           => array(
				'title'       => __( 'Title', 'ivanov-payment-gateway-with-gembapay' ),
				'type'        => 'text',
				'description' => __( 'Payment method title shown to customers.', 'ivanov-payment-gateway-with-gembapay' ),
				'default'     => __( 'Card, Apple Pay, Google Pay, Revolut Pay & PayPal', 'ivanov-payment-gateway-with-gembapay' ),
				'desc_tip'    => true,
			),
			'description'     => array(
				'title'       => __( 'Description', 'ivanov-payment-gateway-with-gembapay' ),
				'type'        => 'textarea',
				'description' => __( 'Payment method description shown to customers.', 'ivanov-payment-gateway-with-gembapay' ),
				'default'     => __( 'Pay securely with your card, Apple Pay, Google Pay, Revolut Pay or PayPal.', 'ivanov-payment-gateway-with-gembapay' ),
				'desc_tip'    => true,
			),
			'testmode'        => array(
				'title'       => __( 'Test mode', 'ivanov-payment-gateway-with-gembapay' ),
				'type'        => 'checkbox',
				'label'       => __( 'Use the test API key (Stripe and PayPal sandboxes, nothing is charged)', 'ivanov-payment-gateway-with-gembapay' ),
				'default'     => 'no',
				'description' => __( 'Test keys work without KYC. Test card: 4242 4242 4242 4242, any future date, any CVC.', 'ivanov-payment-gateway-with-gembapay' ),
			),
			'test_api_key'    => array(
				'title'       => __( 'Test API key', 'ivanov-payment-gateway-with-gembapay' ),
				'type'        => 'gembapay_secret',
				'description' => __( 'Starts with gembapay_test_. GembaPay dashboard → API Keys.', 'ivanov-payment-gateway-with-gembapay' ),
				'default'     => '',
			),
			'api_key'         => array(
				'title'       => __( 'Live API key', 'ivanov-payment-gateway-with-gembapay' ),
				'type'        => 'gembapay_secret',
				'description' => __( 'Starts with gembapay_live_ and works once your KYC is approved. To refund from WooCommerce, give the key (test and live) the "refunds:write" permission (GembaPay dashboard → API Keys → Permissions).', 'ivanov-payment-gateway-with-gembapay' ),
				'default'     => '',
			),
			'webhook_secret'  => array(
				'title'       => __( 'Webhook secret', 'ivanov-payment-gateway-with-gembapay' ),
				'type'        => 'gembapay_secret',
				'description' => __( 'GembaPay dashboard → Payment Settings → Webhook Settings (Generate; starts with whsec_). Choose the events on the dashboard\'s Webhooks page. The same secret signs test and live webhooks. After you rotate it, GembaPay keeps signing with the old one too for 24 hours — paste the new one here within that time.', 'ivanov-payment-gateway-with-gembapay' ),
				'default'     => '',
			),
			'webhook_url'     => array(
				'title'       => __( 'Webhook URL', 'ivanov-payment-gateway-with-gembapay' ),
				'type'        => 'title',
				'description' => sprintf(
					/* translators: %s: webhook URL */
					__( 'Add this URL to your GembaPay merchant dashboard (Webhooks): %s In the dashboard, also switch on payment.refunded, payment.expired, dispute.created and dispute.closed so refunds, expired payments and disputes show up on the order (payment.completed is always on).', 'ivanov-payment-gateway-with-gembapay' ),
					// WooCommerce builds the right URL for both pretty and plain permalinks.
					'<br><code>' . esc_url( WC()->api_request_url( 'gembapay_webhook' ) ) . '</code><br>'
				),
			),
			'payment_methods' => array(
				'title'       => __( 'Accepted Payment Methods', 'ivanov-payment-gateway-with-gembapay' ),
				'type'        => 'title',
				'description' => __( 'Cards, Apple Pay, Google Pay, Link, Revolut Pay, Bancontact and EPS (EUR) and BLIK (PLN) via Stripe, and PayPal — whatever you connected in the GembaPay dashboard. After paying, the customer sees the GembaPay confirmation page; the order is updated by the webhook and WooCommerce emails the customer.', 'ivanov-payment-gateway-with-gembapay' ),
			),
			'expires_minutes' => array(
				'title'             => __( 'Payment time limit (minutes)', 'ivanov-payment-gateway-with-gembapay' ),
				'type'              => 'number',
				'default'           => '',
				'placeholder'       => '1440',
				'custom_attributes' => array(
					'min'  => '5',
					'max'  => '1440',
					'step' => '1',
				),
				'description'       => __( 'How long the customer can pay an order, 5 to 1440 minutes. Empty = 24 hours.', 'ivanov-payment-gateway-with-gembapay' ),
			),
			'debug'           => array(
				'title'       => __( 'Debug Log', 'ivanov-payment-gateway-with-gembapay' ),
				'type'        => 'checkbox',
				'label'       => __( 'Enable logging', 'ivanov-payment-gateway-with-gembapay' ),
				'default'     => 'no',
				'description' => __( 'Logs GembaPay events to WooCommerce → Status → Logs (source: gembapay).', 'ivanov-payment-gateway-with-gembapay' ),
			),
		);
	}

	/**
	 * Value of the wp-config.php constant for a secret setting, '' when not defined.
	 *
	 * @param string $field Field key (api_key, test_api_key, webhook_secret).
	 * @return string
	 */
	public static function secret_constant( $field ) {
		if ( ! isset( self::SECRET_CONSTANTS[ $field ] ) || ! defined( self::SECRET_CONSTANTS[ $field ] ) ) {
			return '';
		}
		return trim( (string) constant( self::SECRET_CONSTANTS[ $field ] ) );
	}

	/**
	 * Secret field (API keys, webhook secret): the saved value is never printed into the page (since 1.6.6).
	 * The field stays empty; leaving it empty keeps the saved value, typing replaces it, the checkbox removes it.
	 *
	 * @param string $key  Field key.
	 * @param array  $data Field data.
	 * @return string
	 */
	public function generate_gembapay_secret_html( $key, $data ) {
		$field_key = $this->get_field_key( $key );
		$data      = wp_parse_args(
			$data,
			array(
				'title'       => '',
				'description' => '',
				'desc_tip'    => false,
			)
		);
		$constant  = self::secret_constant( $key );
		$saved     = (string) $this->get_option( $key );

		if ( '' !== $constant ) {
			$placeholder = sprintf(
				/* translators: %s: name of the PHP constant */
				__( 'Set in wp-config.php (%s)', 'ivanov-payment-gateway-with-gembapay' ),
				self::SECRET_CONSTANTS[ $key ]
			);
		} elseif ( '' !== $saved ) {
			$placeholder = sprintf(
				/* translators: %s: last four characters of the saved key */
				__( 'Saved (ends in %s). Type a new value to replace it.', 'ivanov-payment-gateway-with-gembapay' ),
				substr( $saved, -4 )
			);
		} else {
			$placeholder = '';
		}

		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="<?php echo esc_attr( $field_key ); ?>"><?php echo wp_kses_post( $data['title'] ); ?> <?php echo $this->get_tooltip_html( $data ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by WooCommerce. ?></label>
			</th>
			<td class="forminp">
				<fieldset>
					<legend class="screen-reader-text"><span><?php echo wp_kses_post( $data['title'] ); ?></span></legend>
					<input class="input-text regular-input" type="password" autocomplete="new-password" name="<?php echo esc_attr( $field_key ); ?>" id="<?php echo esc_attr( $field_key ); ?>" value="" placeholder="<?php echo esc_attr( $placeholder ); ?>" <?php disabled( '' !== $constant ); ?> />
					<?php if ( '' === $constant && '' !== $saved ) : ?>
						<br><label for="<?php echo esc_attr( $field_key . '_clear' ); ?>"><input type="checkbox" name="<?php echo esc_attr( $field_key . '_clear' ); ?>" id="<?php echo esc_attr( $field_key . '_clear' ); ?>" value="1" /> <?php esc_html_e( 'Remove the saved value', 'ivanov-payment-gateway-with-gembapay' ); ?></label>
					<?php endif; ?>
					<?php echo $this->get_description_html( $data ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by WooCommerce. ?>
				</fieldset>
			</td>
		</tr>
		<?php
		return ob_get_clean();
	}

	/**
	 * Posted value of a secret field: empty keeps the saved value, unless "Remove" was ticked.
	 * WooCommerce has checked the settings nonce and manage_woocommerce before it validates the fields.
	 *
	 * @param string $key   Field key.
	 * @param mixed  $value Posted value.
	 * @return string|null The new value, or null to keep the saved one.
	 */
	private function posted_secret( $key, $value ) {
		$value = trim( sanitize_text_field( (string) $value ) );
		if ( '' !== $value ) {
			return $value;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by WooCommerce (WC_Admin_Settings::save).
		if ( ! empty( $_POST[ $this->get_field_key( $key ) . '_clear' ] ) ) {
			return '';
		}
		return null;
	}

	/**
	 * Validate the test key prefix (the backend decides the mode by the prefix).
	 *
	 * @param string $key   Field key.
	 * @param string $value Posted value.
	 * @return string
	 */
	public function validate_test_api_key_field( $key, $value ) {
		$value = $this->posted_secret( $key, $value );
		if ( null === $value ) {
			return (string) $this->get_option( $key );
		}
		if ( '' !== $value && 0 !== strpos( $value, 'gembapay_test_' ) ) {
			WC_Admin_Settings::add_error( __( 'GembaPay: the test API key must start with gembapay_test_. The previous value was kept.', 'ivanov-payment-gateway-with-gembapay' ) );
			return (string) $this->get_option( $key );
		}
		return $value;
	}

	/**
	 * Validate the live key prefix.
	 *
	 * @param string $key   Field key.
	 * @param string $value Posted value.
	 * @return string
	 */
	public function validate_api_key_field( $key, $value ) {
		$value = $this->posted_secret( $key, $value );
		if ( null === $value ) {
			return (string) $this->get_option( $key );
		}
		if ( '' === $value ) {
			return $value;
		}
		if ( 0 === strpos( $value, 'gembapay_test_' ) ) {
			WC_Admin_Settings::add_error( __( 'GembaPay: that is a test key — enter it as the Test API key and switch on Test mode. The live key field was left unchanged.', 'ivanov-payment-gateway-with-gembapay' ) );
			$old = (string) $this->get_option( $key );
			return 0 === strpos( $old, 'gembapay_test_' ) ? '' : $old;
		}
		if ( 0 !== strpos( $value, 'gembapay_' ) ) {
			WC_Admin_Settings::add_error( __( 'GembaPay: the live API key must start with gembapay_live_. The previous value was kept.', 'ivanov-payment-gateway-with-gembapay' ) );
			return (string) $this->get_option( $key );
		}
		return $value;
	}

	/**
	 * Validate the webhook secret.
	 *
	 * @param string $key   Field key.
	 * @param string $value Posted value.
	 * @return string
	 */
	public function validate_webhook_secret_field( $key, $value ) {
		$value = $this->posted_secret( $key, $value );
		return null === $value ? (string) $this->get_option( $key ) : $value;
	}

	/**
	 * Key for a mode.
	 *
	 * @param string|null $mode "test", "live" or null for the current setting.
	 * @return string
	 */
	public function get_api_key_for( $mode = null ) {
		if ( null === $mode ) {
			$mode = $this->testmode ? 'test' : 'live';
		}
		return 'test' === $mode ? $this->test_api_key : $this->api_key;
	}

	/**
	 * API client for a mode.
	 *
	 * @param string|null $mode "test", "live" or null for the current setting.
	 * @return GembaPay_API|null
	 */
	public function get_api( $mode = null ) {
		$key = $this->get_api_key_for( $mode );
		if ( '' === $key ) {
			return null;
		}
		if ( ! isset( $this->apis[ $key ] ) ) {
			$this->apis[ $key ] = new GembaPay_API( $key );
		}
		return $this->apis[ $key ];
	}

	/**
	 * Check if gateway is available
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( 'yes' !== $this->enabled || '' === $this->get_api_key_for() ) {
			return false;
		}
		return parent::is_available();
	}

	/**
	 * Description shown at checkout (with a test-mode hint).
	 *
	 * @return string
	 */
	public function get_checkout_description() {
		$description = (string) $this->get_description();
		if ( $this->testmode ) {
			$description = trim( $description . ' ' . __( 'TEST MODE: use the test card 4242 4242 4242 4242 — nothing is charged.', 'ivanov-payment-gateway-with-gembapay' ) );
		}
		return $description;
	}

	/**
	 * Classic checkout: payment box.
	 */
	public function payment_fields() {
		$description = $this->get_checkout_description();
		if ( '' !== $description ) {
			echo wp_kses_post( wpautop( wptexturize( $description ) ) );
		}
	}

	/**
	 * Process the payment: create the GembaPay payment request and redirect to its checkout.
	 *
	 * @param int $order_id Order ID.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		$mode  = $this->testmode ? 'test' : 'live';
		$api   = $this->get_api( $mode );

		if ( ! $order || ! $api ) {
			wc_add_notice( __( 'This payment method is not available right now. Please choose another one.', 'ivanov-payment-gateway-with-gembapay' ), 'error' );
			return array( 'result' => 'failure' );
		}

		// A fresh GembaPay order id per attempt: GembaPay refuses a reused orderId (409), in test and live.
		$gembapay_order_id = GembaPay_API::generate_order_id( $order_id );

		// Every GembaPay id this order ever had (a customer may start paying more than once).
		$all_ids   = array_filter( (array) $order->get_meta( '_gembapay_order_ids' ) );
		$all_ids[] = $gembapay_order_id;
		$order->update_meta_data( '_gembapay_order_id', $gembapay_order_id );
		$order->update_meta_data( '_gembapay_order_ids', array_slice( array_values( array_unique( $all_ids ) ), -20 ) );
		$order->update_meta_data( '_gembapay_mode', $mode );
		// The mode of every attempt (since 1.6.6): an older test attempt paid after switching to live is recognised.
		$modes                       = array_filter( (array) $order->get_meta( '_gembapay_order_modes' ) );
		$modes[ $gembapay_order_id ] = $mode;
		$order->update_meta_data( '_gembapay_order_modes', array_slice( $modes, -20, null, true ) );
		$order->save();

		/**
		 * Metadata sent with the GembaPay payment request (since 1.6.0): stored with the payment, passed to Stripe
		 * and PayPal, returned in the webhooks, never shown to the customer. Add e.g. an affiliate's code and
		 * commission — 'partnerRef' and 'partnerFeeAmount' feed the GembaPay partner statements. Up to 20 keys
		 * (A-Z a-z 0-9 _), scalar values; anything else is dropped (GembaPay_API::clean_metadata()).
		 *
		 * @param array    $metadata Default: source, wcOrderId, wcOrderNumber.
		 * @param WC_Order $order    The order being paid.
		 */
		$metadata = apply_filters(
			'gembapay_payment_metadata',
			array(
				'source'        => 'woocommerce',
				'wcOrderId'     => (string) $order->get_id(),
				'wcOrderNumber' => (string) $order->get_order_number(),
			),
			$order
		);

		$response = $api->create_payment(
			$gembapay_order_id,
			$order->get_total(),
			$order->get_currency(),
			sprintf(
				/* translators: %s: order number */
				__( 'Order #%s', 'ivanov-payment-gateway-with-gembapay' ),
				$order->get_order_number()
			),
			absint( $this->get_option( 'expires_minutes' ) ),
			$metadata
		);

		if ( is_wp_error( $response ) || empty( $response['paymentUrl'] ) ) {
			$message = is_wp_error( $response ) ? $response->get_error_message() : 'No paymentUrl in the response';
			$data    = is_wp_error( $response ) ? $response->get_error_data() : array();
			$code    = is_array( $data ) && ! empty( $data['code'] ) ? ' [' . $data['code'] . ']' : '';
			$this->log( 'Payment creation failed for order ' . $order_id . ': ' . $message . $code, 'error' );
			$order->add_order_note(
				/* translators: %s: error from GembaPay */
				sprintf( __( 'GembaPay could not create the payment: %s', 'ivanov-payment-gateway-with-gembapay' ), sanitize_text_field( $message . $code ) )
			);
			wc_add_notice( __( 'The payment could not be started. Please try again or choose another payment method.', 'ivanov-payment-gateway-with-gembapay' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$expires = ! empty( $response['expiresAt'] ) ? strtotime( (string) $response['expiresAt'] ) : false;
		$order->update_meta_data( '_gembapay_payment_url', esc_url_raw( $response['paymentUrl'] ) );
		$order->update_meta_data( '_gembapay_amount_usd', isset( $response['amountUsd'] ) ? sanitize_text_field( (string) $response['amountUsd'] ) : '' );
		$order->update_meta_data( '_gembapay_expires_at', $expires ? (int) $expires : time() + DAY_IN_SECONDS );
		$order->save();

		$order->update_status(
			'pending',
			'test' === $mode
				? __( 'Awaiting GembaPay payment (TEST MODE).', 'ivanov-payment-gateway-with-gembapay' )
				: __( 'Awaiting GembaPay payment.', 'ivanov-payment-gateway-with-gembapay' )
		);

		// No cart outside a browser checkout (REST, cron, CLI).
		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}

		$this->log( 'Payment ' . $gembapay_order_id . ' (' . $mode . ') created for order ' . $order_id );

		return array(
			'result'   => 'success',
			'redirect' => esc_url_raw( $response['paymentUrl'] ),
		);
	}

	/**
	 * Refund through the GembaPay API (full or partial). The API key needs "refunds:write".
	 *
	 * GembaPay delivers the payment.refunded webhook for this refund BEFORE it answers this request,
	 * so the refund is announced on the order first (_gembapay_refunds_pending); the webhook handler
	 * recognises it and does not record it a second time.
	 *
	 * Currency (since 1.6.7): GembaPay refunds in the currency the customer was CHARGED in. PayPal charges a currency it does
	 * not take (e.g. RON) in EUR — then the WooCommerce amount (RON) is not the GembaPay amount (EUR). Such an order can be
	 * refunded in full from here (GembaPay refunds everything left); a partial refund is refused with an explanation
	 * instead of refunding the RON figure as EUR. The charge currency is always sent, so GembaPay can refuse a mismatch.
	 *
	 * @param int    $order_id Order ID.
	 * @param float  $amount   Amount to refund (order currency).
	 * @param string $reason   Refund reason.
	 * @return bool|WP_Error
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return new WP_Error( 'gembapay_refund_error', __( 'Order not found.', 'ivanov-payment-gateway-with-gembapay' ) );
		}
		// The payment that was actually completed; older orders only know the last attempt.
		$gembapay_order_id = $order->get_meta( '_gembapay_paid_order_id' );
		if ( ! $gembapay_order_id ) {
			$gembapay_order_id = $order->get_meta( '_gembapay_order_id' );
		}
		if ( ! $gembapay_order_id ) {
			return new WP_Error( 'gembapay_refund_error', __( 'This order has no completed GembaPay payment to refund.', 'ivanov-payment-gateway-with-gembapay' ) );
		}
		// A test payment can only be refunded with the test key, a live one with the live key — the mode of the attempt
		// that was PAID (since 1.6.7; the last attempt may have another mode), else the order's last mode.
		$modes = (array) $order->get_meta( '_gembapay_order_modes' );
		$mode  = isset( $modes[ $gembapay_order_id ] ) ? (string) $modes[ $gembapay_order_id ] : (string) $order->get_meta( '_gembapay_mode' );
		$api   = $this->get_api( $mode ? $mode : null );
		if ( ! $api ) {
			return new WP_Error(
				'gembapay_refund_error',
				'test' === $mode
					? __( 'Enter the GembaPay test API key to refund this test order.', 'ivanov-payment-gateway-with-gembapay' )
					: __( 'Enter the GembaPay live API key to refund this order.', 'ivanov-payment-gateway-with-gembapay' )
			);
		}

		$order_currency  = strtoupper( (string) $order->get_currency() );
		$charge_currency = strtoupper( (string) $order->get_meta( '_gembapay_charge_currency' ) );
		if ( ! preg_match( '/^[A-Z]{3}$/', $charge_currency ) ) {
			// Paid before 1.6.7: the charge currency was not stored. Sending the order currency lets GembaPay refuse the
			// refund (currency_mismatch) if the customer was charged in another currency, instead of guessing.
			$charge_currency = $order_currency;
		}
		$amount_str = null === $amount ? null : wc_format_decimal( $amount, wc_get_price_decimals() );

		if ( $charge_currency !== $order_currency && null !== $amount_str ) {
			// WooCommerce has already added this refund when it calls us, so nothing left = this is the full refund.
			$tolerance = 0.5 * pow( 10, -max( 0, (int) wc_get_price_decimals() ) );
			if ( (float) $order->get_remaining_refund_amount() > $tolerance ) {
				return new WP_Error(
					'gembapay_refund_error',
					sprintf(
						/* translators: 1: charge currency (e.g. EUR), 2: charged amount, 3: order currency (e.g. RON) */
						__( 'This order is in %3$s, but the customer was charged %2$s %1$s (the payment provider does not take %3$s). A partial refund cannot be converted here safely. Refund the full order here, or make the partial refund in the GembaPay dashboard in %1$s and record it on this order with "Refund manually".', 'ivanov-payment-gateway-with-gembapay' ),
						$charge_currency,
						(string) $order->get_meta( '_gembapay_charge_amount' ),
						$order_currency
					)
				);
			}
			$amount_str = null; // everything still refundable, in the charge currency.
		}

		// The Idempotency-Key (since 1.6.7): this site + order + the number of refunds + the amount + a random part. The
		// random part is kept only while the outcome of a request is unknown (no answer / 5xx), so retrying exactly that
		// refund reuses it (GembaPay then returns the first result, never a second refund); after a definite answer a new
		// attempt gets a new key (GembaPay keeps every 4xx answer of a key for 24 hours). Two shops on one GembaPay
		// account never share a key.
		$base     = sprintf( '%d-%d-%s', $order->get_id(), count( $order->get_refunds() ), null === $amount_str ? 'all' : $amount_str );
		$keys     = self::prune_refund_keys( (array) $order->get_meta( '_gembapay_refund_keys' ) );
		$reused   = isset( $keys[ $base ]['key'] ) ? (string) $keys[ $base ]['key'] : '';
		$idem_key = '' !== $reused ? $reused : sprintf( 'wc-%s-%s-%s', substr( md5( home_url() ), 0, 10 ), $base, strtolower( wp_generate_password( 12, false, false ) ) );
		$keys[ $base ] = array(
			'key' => $idem_key,
			'at'  => time(),
		);
		$order->update_meta_data( '_gembapay_refund_keys', $keys );

		$pending              = self::prune_pending_refunds( (array) $order->get_meta( '_gembapay_refunds_pending' ) );
		$pending[ $idem_key ] = array(
			'amount' => null === $amount_str ? null : (float) $amount_str,
			'at'     => time(),
		);
		$order->update_meta_data( '_gembapay_refunds_pending', $pending );
		$order->save();

		$refund = $api->create_refund( $gembapay_order_id, $amount_str, (string) $reason, $idem_key, $charge_currency );

		// Reload: the webhook for this refund was processed by another request in the meantime.
		$order = wc_get_order( $order_id );
		$order->read_meta_data( true );
		$pending = (array) $order->get_meta( '_gembapay_refunds_pending' );
		unset( $pending[ $idem_key ] );
		$order->update_meta_data( '_gembapay_refunds_pending', self::prune_pending_refunds( $pending ) );

		$keys = self::prune_refund_keys( (array) $order->get_meta( '_gembapay_refund_keys' ) );
		if ( ! is_wp_error( $refund ) || ! self::outcome_unknown( $refund ) ) {
			unset( $keys[ $base ] );
		}
		$order->update_meta_data( '_gembapay_refund_keys', $keys );

		if ( is_wp_error( $refund ) ) {
			$order->save();
			$data = $refund->get_error_data();
			$code = is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : '';
			$this->log( 'Refund failed for order ' . $order_id . ': ' . $refund->get_error_message() . ( '' !== $code ? ' [' . $code . ']' : '' ), 'error' );
			if ( 'missing_scope' === $code ) {
				return new WP_Error( 'gembapay_refund_error', __( 'Refund not allowed: give your GembaPay API key the "refunds:write" permission (GembaPay dashboard → API Keys → Permissions), then try again.', 'ivanov-payment-gateway-with-gembapay' ) );
			}
			if ( self::outcome_unknown( $refund ) ) {
				return new WP_Error( 'gembapay_refund_error', __( 'GembaPay did not answer in time, so it is not known whether the refund was made. Check the payment in the GembaPay dashboard before trying again; trying the same refund again here is safe (it is never made twice).', 'ivanov-payment-gateway-with-gembapay' ) );
			}
			/* translators: %s: error message from GembaPay */
			return new WP_Error( 'gembapay_refund_error', sprintf( __( 'GembaPay refund failed: %s', 'ivanov-payment-gateway-with-gembapay' ), $refund->get_error_message() ) );
		}

		$ids = array_filter( (array) $order->get_meta( '_gembapay_refund_ids' ) );
		if ( ! empty( $refund['id'] ) ) {
			$ids[] = sanitize_text_field( $refund['id'] );
			$order->update_meta_data( '_gembapay_refund_ids', array_values( array_unique( $ids ) ) );
		}
		$status = isset( $refund['status'] ) ? sanitize_text_field( (string) $refund['status'] ) : '';
		$order->add_order_note(
			sprintf(
				/* translators: 1: amount, 2: currency, 3: refund status, 4: GembaPay refund id */
				__( 'Refunded %1$s %2$s via GembaPay (status: %3$s, refund ID: %4$s).', 'ivanov-payment-gateway-with-gembapay' ),
				isset( $refund['amount'] ) ? sanitize_text_field( (string) $refund['amount'] ) : $amount_str,
				isset( $refund['currency'] ) ? sanitize_text_field( (string) $refund['currency'] ) : $charge_currency,
				$status,
				isset( $refund['id'] ) ? sanitize_text_field( (string) $refund['id'] ) : ''
			) . ( 'pending' === $status ? ' ' . __( 'The payment provider has not confirmed it yet. If it fails, GembaPay sends payment.refund_failed and a note is added here (switch that webhook on in the GembaPay dashboard).', 'ivanov-payment-gateway-with-gembapay' ) : '' )
		);
		$order->save();
		$this->log( 'Refund ' . ( isset( $refund['id'] ) ? $refund['id'] : '' ) . ' (' . $status . ') created for order ' . $order_id );
		return true;
	}

	/**
	 * A refund request whose outcome is unknown: no HTTP answer, a 5xx, or the same key still being processed.
	 *
	 * @param WP_Error $error Error from GembaPay_API::create_refund().
	 * @return bool
	 */
	private static function outcome_unknown( $error ) {
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
		$code   = is_array( $data ) && isset( $data['code'] ) ? (string) $data['code'] : '';
		return 0 === $status || $status >= 500 || 'idempotency_in_progress' === $code;
	}

	/**
	 * Drop remembered refund Idempotency-Keys older than a day (GembaPay keeps a key for 24 hours).
	 *
	 * @param array $keys Keys by refund base.
	 * @return array
	 */
	public static function prune_refund_keys( $keys ) {
		$now = time();
		return array_filter(
			$keys,
			function ( $k ) use ( $now ) {
				return is_array( $k ) && isset( $k['key'], $k['at'] ) && $now - (int) $k['at'] < DAY_IN_SECONDS;
			}
		);
	}

	/**
	 * Drop announced refunds older than REFUND_PENDING_TTL.
	 *
	 * @param array $pending Pending refunds keyed by idempotency key.
	 * @return array
	 */
	public static function prune_pending_refunds( $pending ) {
		$now = time();
		return array_filter(
			$pending,
			function ( $p ) use ( $now ) {
				return is_array( $p ) && isset( $p['at'] ) && $now - (int) $p['at'] < self::REFUND_PENDING_TTL;
			}
		);
	}

	/**
	 * Human label for the way the customer paid.
	 *
	 * @param WC_Order $order Order object.
	 * @return string
	 */
	public static function payment_method_label( $order ) {
		$labels   = array(
			'card'       => __( 'Card', 'ivanov-payment-gateway-with-gembapay' ),
			'apple_pay'  => 'Apple Pay',
			'google_pay' => 'Google Pay',
			'link'       => 'Link',
			'revolut_pay' => 'Revolut Pay',
			'bancontact' => 'Bancontact',
			'eps'         => 'EPS',
			'blik'        => 'BLIK',
		);
		$method   = $order->get_meta( '_gembapay_payment_method' );
		$provider = $order->get_meta( '_gembapay_provider' );
		if ( 'paypal' === $provider ) {
			return 'PayPal';
		}
		if ( $method && isset( $labels[ $method ] ) ) {
			return $labels[ $method ];
		}
		return $provider ? ucfirst( $provider ) : '';
	}

	/**
	 * Output for the order received page. GembaPay does not redirect back here by itself; a customer
	 * who opens it (e.g. from the order email or "My account") sees the payment details or that the
	 * payment is still being confirmed.
	 *
	 * @param int $order_id Order ID.
	 */
	public function thankyou_page( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$label     = self::payment_method_label( $order );
		$reference = $order->get_meta( '_gembapay_reference' );

		if ( $order->is_paid() && $reference && $label ) {
			echo '<h2>' . esc_html__( 'Payment Details', 'ivanov-payment-gateway-with-gembapay' ) . '</h2>';
			echo '<p><strong>' . esc_html__( 'Paid with:', 'ivanov-payment-gateway-with-gembapay' ) . '</strong> ' . esc_html( $label ) . '</p>';
			echo '<p><strong>' . esc_html__( 'Reference:', 'ivanov-payment-gateway-with-gembapay' ) . '</strong> ' . esc_html( $reference ) . '</p>';
		} elseif ( $order->has_status( 'pending' ) ) {
			echo '<p>' . esc_html__( 'We are waiting for the payment confirmation from GembaPay. You will receive an email as soon as the payment is confirmed.', 'ivanov-payment-gateway-with-gembapay' ) . '</p>';
		}
	}

	/**
	 * Add content to the WC emails
	 *
	 * @param WC_Order $order         Order object.
	 * @param bool     $sent_to_admin Sent to admin.
	 * @param bool     $plain_text    Plain text email.
	 */
	public function email_instructions( $order, $sent_to_admin, $plain_text = false ) {
		if ( ! $order instanceof WC_Order || $order->get_payment_method() !== $this->id ) {
			return;
		}
		$label     = self::payment_method_label( $order );
		$reference = $order->get_meta( '_gembapay_reference' );

		if ( $reference && $label ) {
			if ( $plain_text ) {
				echo "\n" . esc_html__( 'Paid with:', 'ivanov-payment-gateway-with-gembapay' ) . ' ' . esc_html( $label ) . "\n";
				echo esc_html__( 'Reference:', 'ivanov-payment-gateway-with-gembapay' ) . ' ' . esc_html( $reference ) . "\n\n";
			} else {
				echo '<h2>' . esc_html__( 'Payment Details', 'ivanov-payment-gateway-with-gembapay' ) . '</h2>';
				echo '<p><strong>' . esc_html__( 'Paid with:', 'ivanov-payment-gateway-with-gembapay' ) . '</strong> ' . esc_html( $label ) . '</p>';
				echo '<p><strong>' . esc_html__( 'Reference:', 'ivanov-payment-gateway-with-gembapay' ) . '</strong> ' . esc_html( $reference ) . '</p>';
			}
		}
	}

	/**
	 * Log message (never logs keys or secrets).
	 *
	 * @param string $message Message to log.
	 * @param string $level   Log level.
	 */
	public function log( $message, $level = 'info' ) {
		if ( 'yes' === $this->get_option( 'debug' ) ) {
			wc_get_logger()->log( $level, $message, array( 'source' => 'gembapay' ) );
		}
	}

	/**
	 * Get webhook secret
	 *
	 * @return string
	 */
	public function get_webhook_secret() {
		return $this->webhook_secret;
	}
}
