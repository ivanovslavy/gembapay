<?php
/**
 * GembaPay for the block-based Cart and Checkout.
 *
 * @package GembaPay
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Registers the "gembapay" method with WooCommerce Blocks. Payment itself runs through
 * GembaPay_Gateway::process_payment() (the Store API calls it and follows the redirect).
 */
final class GembaPay_Blocks extends AbstractPaymentMethodType {

	/**
	 * Payment method name (must equal the gateway id).
	 *
	 * @var string
	 */
	protected $name = 'gembapay';

	/**
	 * Gateway instance.
	 *
	 * @var GembaPay_Gateway|null
	 */
	private $gateway = null;

	/**
	 * Load settings.
	 */
	public function initialize() {
		$this->settings = get_option( 'woocommerce_gembapay_settings', array() );
		$gateways       = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		$this->gateway  = isset( $gateways['gembapay'] ) ? $gateways['gembapay'] : null;
	}

	/**
	 * Whether the method can be shown.
	 *
	 * @return bool
	 */
	public function is_active() {
		return $this->gateway && $this->gateway->is_available();
	}

	/**
	 * Front-end script.
	 *
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		wp_register_script(
			'gembapay-blocks',
			GEMBAPAY_PLUGIN_URL . 'assets/js/gembapay-blocks.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			GEMBAPAY_VERSION,
			true
		);
		return array( 'gembapay-blocks' );
	}

	/**
	 * Data passed to the script (read with wc.wcSettings.getSetting( 'gembapay_data' )).
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		return array(
			'title'       => $this->gateway ? $this->gateway->get_title() : __( 'GembaPay', 'ivanov-payment-gateway-with-gembapay' ),
			'description' => $this->gateway ? $this->gateway->get_checkout_description() : '',
			'icon'        => GEMBAPAY_PLUGIN_URL . 'assets/images/gembapay-logo.png',
			'supports'    => $this->gateway ? array_values( $this->gateway->supports ) : array( 'products' ),
		);
	}
}
