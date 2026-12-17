<?php
/**
 * Removes the plugin's settings when it is deleted. Orders and their notes stay.
 *
 * @package Lenden_WooCommerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'woocommerce_lenden_settings' );
