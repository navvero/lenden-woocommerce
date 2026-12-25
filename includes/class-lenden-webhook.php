<?php
/**
 * Webhook endpoint: POST /wp-json/lenden/v1/webhook.
 *
 * @package Lenden_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Checks the signature, then reads the payment fresh from Lenden and applies it to its order.
 * Reading it fresh (instead of trusting the event body) keeps retried or late events from moving
 * an order backwards, so every event can be handled any number of times.
 */
class Lenden_Webhook {

	/**
	 * Oldest signature accepted, in seconds.
	 */
	const TOLERANCE = 300;

	/**
	 * Register the route.
	 */
	public static function init() {
		add_action(
			'rest_api_init',
			static function () {
				register_rest_route(
					'lenden/v1',
					'/webhook',
					array(
						'methods'             => 'POST',
						'callback'            => array( __CLASS__, 'handle' ),
						// Anyone may call it; the HMAC signature is the check.
						'permission_callback' => '__return_true',
					)
				);
			}
		);
	}

	/**
	 * Whether `t=<unix>,v1=<hex>` signs the body with the secret and is recent.
	 *
	 * @param string $body   Raw body.
	 * @param string $header X-Lenden-Signature header.
	 * @param string $secret Webhook secret.
	 * @param int    $now    Current time.
	 * @return bool
	 */
	private static function verify( $body, $header, $secret, $now ) {
		if ( '' === $secret || '' === $header ) {
			return false;
		}
		$t  = null;
		$v1 = array();
		foreach ( explode( ',', $header ) as $part ) {
			$pair = explode( '=', trim( $part ), 2 );
			if ( 2 !== count( $pair ) ) {
				continue;
			}
			if ( 't' === $pair[0] && ctype_digit( $pair[1] ) ) {
				$t = (int) $pair[1];
			} elseif ( 'v1' === $pair[0] ) {
				$v1[] = $pair[1];
			}
		}
		if ( null === $t || ! $v1 || abs( $now - $t ) > self::TOLERANCE ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $t . '.' . $body, $secret );
		foreach ( $v1 as $signature ) {
			if ( hash_equals( $expected, strtolower( $signature ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Handle one delivery. 2xx means done; anything else makes Lenden try again later.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function handle( WP_REST_Request $request ) {
		$gateway = Lenden_Gateway::instance();
		if ( ! $gateway ) {
			return self::reply( 503, 'gateway_unavailable' );
		}
		$body = $request->get_body();
		if ( ! self::verify( $body, (string) $request->get_header( 'x_lenden_signature' ), (string) $gateway->get_option( 'webhook_secret' ), time() ) ) {
			Lenden_Gateway::log( 'Webhook with a missing, wrong or old signature refused.' );
			return self::reply( 401, 'invalid_signature' );
		}

		$event = json_decode( $body, true );
		$type  = $event['event'] ?? '';
		if ( 'ping' === $type ) {
			Lenden_Gateway::log( 'Webhook ping received.' );
			return self::reply( 200, 'pong' );
		}
		$payment_id = $event['data']['payment']['id'] ?? '';
		// The externalId is the order id.
		$order = wc_get_order( absint( $event['data']['payment']['externalId'] ?? 0 ) );
		// Not one of this store's payments (another app or store sharing the secret): nothing to do.
		if ( ! $order || ! in_array( $payment_id, (array) $order->get_meta( '_lenden_payment_ids' ), true ) ) {
			Lenden_Gateway::log( sprintf( 'Webhook %s for payment %s ignored: no matching order.', $type, $payment_id ) );
			return self::reply( 200, 'ignored' );
		}
		if ( Lenden_Gateway::ID !== $order->get_payment_method() ) {
			// The buyer switched to another method after starting this payment; money may still have come.
			Lenden_Gateway::log( sprintf( 'Webhook %s: payment %s belongs to order %d, which now uses the payment method "%s". Applying it anyway.', $type, $payment_id, $order->get_id(), $order->get_payment_method() ), 'warning' );
		}

		// Lenden waits 10 seconds for this answer and retries later, so reading the payment must be quick.
		$payment = $gateway->api()->get_payment( $payment_id, 5 );
		if ( is_wp_error( $payment ) ) {
			Lenden_Gateway::log( sprintf( 'Webhook %s: reading payment %s failed: %s', $type, $payment_id, $payment->get_error_message() ), 'error' );
			return self::reply( 503, 'lenden_unreachable' );
		}

		if ( ! Lenden_Gateway::apply_payment( $order->get_id(), $payment, 'webhook' ) ) {
			return self::reply( 409, 'busy' );
		}
		return self::reply( 200, 'ok' );
	}

	/**
	 * JSON answer.
	 *
	 * @param int    $status HTTP status.
	 * @param string $result Short result code.
	 * @return WP_REST_Response
	 */
	private static function reply( $status, $result ) {
		return new WP_REST_Response( array( 'result' => $result ), $status );
	}
}
