<?php
/**
 * Cart & Checkout blocks support.
 *
 * @package Lenden_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Makes Lenden a payment method of the Checkout block. Payment itself runs through
 * Lenden_Gateway::process_payment(), as in the classic checkout.
 */
final class Lenden_Blocks extends AbstractPaymentMethodType {

	/**
	 * Payment method name; the same as the gateway id.
	 *
	 * @var string
	 */
	protected $name = 'lenden';

	/**
	 * Load the gateway settings.
	 */
	public function initialize() {
		$this->settings = get_option( 'woocommerce_lenden_settings', array() );
	}

	/**
	 * Whether the method can show (the gateway decides at checkout too).
	 *
	 * @return bool
	 */
	public function is_active() {
		$gateway = Lenden_Gateway::instance();
		return $gateway ? $gateway->is_available() : false;
	}

	/**
	 * Script that registers the method in the block.
	 *
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		wp_register_script(
			'lenden-wc-blocks',
			LENDEN_WC_URL . 'assets/js/blocks.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			LENDEN_WC_VERSION,
			true
		);
		return array( 'lenden-wc-blocks' );
	}

	/**
	 * Data the script reads.
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		return array(
			'title'       => $this->get_setting( 'title' ),
			'description' => $this->get_setting( 'description' ),
			'icon'        => apply_filters( 'lenden_wc_icon', '' ),
			'supports'    => array( 'products' ),
		);
	}
}
