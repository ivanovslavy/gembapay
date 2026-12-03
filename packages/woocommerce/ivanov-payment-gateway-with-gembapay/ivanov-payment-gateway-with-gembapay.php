<?php
/**
 * Plugin Name: Ivanov Payment Gateway with GembaPay
 * Plugin URI: https://gembapay.com/woocommerce
 * Description: Accept cards, Apple Pay, Google Pay and PayPal in WooCommerce with the GembaPay checkout. Funds settle directly to the merchant; refunds, expired payments and disputes update the order automatically.
 * Version: 1.5.0
 * Author: GEMBA EOOD
 * Author URI: https://gembapay.com
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: ivanov-payment-gateway-with-gembapay
 * Domain Path: /languages
 * Requires Plugins: woocommerce
 * Requires at least: 6.0
 * Tested up to: 7.1
 * Requires PHP: 8.0
 * WC requires at least: 7.0
 * WC tested up to: 11.2
 *
 * @package GembaPay
 */

defined( 'ABSPATH' ) || exit;

define( 'GEMBAPAY_VERSION', '1.5.0' );
define( 'GEMBAPAY_PLUGIN_FILE', __FILE__ );
define( 'GEMBAPAY_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'GEMBAPAY_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'GEMBAPAY_API_URL', 'https://api.gembapay.com' );

/**
 * GembaPay marks an unpaid payment request "expired" this long after its expiresAt
 * (the backend's PAYMENT_EXPIRY_GRACE_MIN, default 35 minutes).
 */
define( 'GEMBAPAY_EXPIRY_GRACE_SEC', 35 * MINUTE_IN_SECONDS );

/**
 * Check if WooCommerce is active.
 *
 * @return bool
 */
function gembapay_check_woocommerce() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'gembapay_woocommerce_missing_notice' );
		return false;
	}
	return true;
}

/**
 * WooCommerce missing notice.
 */
function gembapay_woocommerce_missing_notice() {
	echo '<div class="notice notice-error"><p>' . esc_html__( 'GembaPay requires WooCommerce to be installed and active.', 'ivanov-payment-gateway-with-gembapay' ) . '</p></div>';
}

/**
 * Initialize the plugin.
 */
function gembapay_init() {
	if ( ! gembapay_check_woocommerce() ) {
		return;
	}

	require_once GEMBAPAY_PLUGIN_DIR . 'includes/class-gembapay-api.php';
	require_once GEMBAPAY_PLUGIN_DIR . 'includes/class-gembapay-gateway.php';
	require_once GEMBAPAY_PLUGIN_DIR . 'includes/class-gembapay-webhook.php';

	add_filter( 'woocommerce_payment_gateways', 'gembapay_add_gateway' );

	// Webhook endpoint: /wc-api/gembapay_webhook/ (WooCommerce builds it for pretty and plain permalinks).
	add_action( 'woocommerce_api_gembapay_webhook', array( 'GembaPay_Webhook', 'handle' ) );

	// GembaPay does not send the customer back after paying, and a payment request stays payable for
	// 24 hours (or the time set in the settings). Keep WooCommerce from cancelling the unpaid order (hold-stock timer) before then.
	add_filter( 'woocommerce_cancel_unpaid_order', 'gembapay_keep_unpaid_order_until_expiry', 10, 2 );

	add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'gembapay_plugin_links' );
}
add_action( 'plugins_loaded', 'gembapay_init' );

/**
 * Add the GembaPay gateway to WooCommerce.
 *
 * @param array $gateways Gateways.
 * @return array
 */
function gembapay_add_gateway( $gateways ) {
	$gateways[] = 'GembaPay_Gateway';
	return $gateways;
}

/**
 * Do not auto-cancel a GembaPay order while its payment request can still be paid.
 *
 * @param bool     $cancel Whether WooCommerce wants to cancel it.
 * @param WC_Order $order  Order.
 * @return bool
 */
function gembapay_keep_unpaid_order_until_expiry( $cancel, $order ) {
	if ( ! $cancel || ! $order instanceof WC_Order || 'gembapay' !== $order->get_payment_method() ) {
		return $cancel;
	}
	$expires = (int) $order->get_meta( '_gembapay_expires_at' );
	if ( $expires > 0 && time() < $expires + GEMBAPAY_EXPIRY_GRACE_SEC ) {
		return false;
	}
	return $cancel;
}

/**
 * Add plugin action links.
 *
 * @param array $links Links.
 * @return array
 */
function gembapay_plugin_links( $links ) {
	$plugin_links = array(
		'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=gembapay' ) ) . '">' . esc_html__( 'Settings', 'ivanov-payment-gateway-with-gembapay' ) . '</a>',
		'<a href="' . esc_url( 'https://gembapay.com/docs' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Docs', 'ivanov-payment-gateway-with-gembapay' ) . '</a>',
	);
	return array_merge( $plugin_links, $links );
}

/**
 * Declare HPOS and Cart/Checkout blocks compatibility.
 */
function gembapay_declare_compatibility() {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
	}
}
add_action( 'before_woocommerce_init', 'gembapay_declare_compatibility' );

/**
 * Register the payment method for the block-based Cart and Checkout.
 */
function gembapay_register_blocks() {
	if ( ! class_exists( \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class ) ) {
		return;
	}
	require_once GEMBAPAY_PLUGIN_DIR . 'includes/class-gembapay-blocks.php';
	add_action(
		'woocommerce_blocks_payment_method_type_registration',
		function ( $registry ) {
			$registry->register( new GembaPay_Blocks() );
		}
	);
}
add_action( 'woocommerce_blocks_loaded', 'gembapay_register_blocks' );
