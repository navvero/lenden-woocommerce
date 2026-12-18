<?php
/**
 * Removes the plugin's settings when it is deleted. Orders and their notes stay.
 *
 * @package Lenden_WooCommerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'woocommerce_lenden_settings' );

// Order locks left behind by requests that died.
global $wpdb;
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'lenden_wc_lock_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
