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
	protected $name = Lenden_Gateway::ID;

	/**
	 * Required by WooCommerce; the settings come from the gateway itself.
	 */
	public function initialize() {}

	/**
	 * Whether the method can show (the gateway decides at checkout too).
	 *
	 * @return bool
	 */
	public function is_active() {
		$gateway = Lenden_Gateway::instance();
		return $gateway && $gateway->is_available();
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
		$gateway = Lenden_Gateway::instance();
		return array(
			'title'       => $gateway->get_title(),
			'description' => wp_strip_all_tags( $gateway->get_description() ),
			'icon'        => $gateway->icon,
			'supports'    => $gateway->supports,
		);
	}
}
