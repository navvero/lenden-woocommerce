<?php
/**
 * Plugin Name:       Lenden for WooCommerce
 * Plugin URI:        https://github.com/navvero/lenden-woocommerce
 * Description:       Take bKash, Nagad, Rocket and other mobile wallet payments into your own wallets through your self-hosted Lenden server.
 * Version:           1.0.3
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Navvero
 * Author URI:        https://github.com/navvero
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       lenden-woocommerce
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   11.4
 *
 * @package Lenden_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

define( 'LENDEN_WC_VERSION', '1.0.3' );
define( 'LENDEN_WC_FILE', __FILE__ );
define( 'LENDEN_WC_PATH', plugin_dir_path( __FILE__ ) );
define( 'LENDEN_WC_URL', plugin_dir_url( __FILE__ ) );

// Order storage (HPOS) and Cart & Checkout blocks are both supported.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', LENDEN_WC_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', LENDEN_WC_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			return;
		}
		require_once LENDEN_WC_PATH . 'includes/class-lenden-api.php';
		require_once LENDEN_WC_PATH . 'includes/class-lenden-gateway.php';
		require_once LENDEN_WC_PATH . 'includes/class-lenden-webhook.php';

		add_filter(
			'woocommerce_payment_gateways',
			static function ( $gateways ) {
				$gateways[] = 'Lenden_Gateway';
				return $gateways;
			}
		);

		Lenden_Webhook::init();
		Lenden_Gateway::init_hooks();
	}
);

add_action(
	'woocommerce_blocks_loaded',
	static function () {
		if ( ! class_exists( \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class ) ) {
			return;
		}
		require_once LENDEN_WC_PATH . 'includes/class-lenden-blocks.php';
		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			static function ( \Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $registry ) {
				$registry->register( new Lenden_Blocks() );
			}
		);
	}
);

add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	static function ( $links ) {
		$url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=lenden' );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'lenden-woocommerce' ) . '</a>' );
		return $links;
	}
);
