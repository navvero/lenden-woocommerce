<?php
/**
 * Small client for the Lenden REST API (v1).
 *
 * @package Lenden_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Calls the Lenden server with the app's API key. Every method returns the decoded `payment`
 * object (an array) or a WP_Error whose code is Lenden's error code (e.g. `external_id_conflict`).
 */
class Lenden_API {

	/**
	 * Lenden server address, without a trailing slash.
	 *
	 * @var string
	 */
	private $server;

	/**
	 * API key (`lak_…`).
	 *
	 * @var string
	 */
	private $api_key;

	/**
	 * Constructor.
	 *
	 * @param string $server  Lenden server address.
	 * @param string $api_key API key of the app.
	 */
	public function __construct( $server, $api_key ) {
		$this->server  = untrailingslashit( trim( (string) $server ) );
		$this->api_key = trim( (string) $api_key );
	}

	/**
	 * Whether the server and key are set.
	 *
	 * @return bool
	 */
	public function is_configured() {
		return '' !== $this->server && '' !== $this->api_key;
	}

	/**
	 * Create a payment (or get the open or paid one for the same externalId).
	 *
	 * @param array $body Request body, see POST /api/v1/payments.
	 * @return array|WP_Error
	 */
	public function create_payment( array $body ) {
		return $this->request( 'POST', '/api/v1/payments', $body );
	}

	/**
	 * One payment by its Lenden id.
	 *
	 * @param string $id      Payment id.
	 * @param int    $timeout Seconds to wait for Lenden.
	 * @return array|WP_Error
	 */
	public function get_payment( $id, $timeout = 20 ) {
		return $this->request( 'GET', '/api/v1/payments/' . rawurlencode( $id ), null, $timeout );
	}

	/**
	 * The latest payment with this externalId.
	 *
	 * @param string $external_id The order's external id.
	 * @return array|WP_Error
	 */
	public function find_payment( $external_id ) {
		return $this->request( 'GET', '/api/v1/payments?externalId=' . rawurlencode( $external_id ) );
	}

	/**
	 * Close a pending payment.
	 *
	 * @param string $id Payment id.
	 * @return array|WP_Error
	 */
	public function cancel_payment( $id ) {
		return $this->request( 'POST', '/api/v1/payments/' . rawurlencode( $id ) . '/cancel' );
	}

	/**
	 * Send one request and unwrap `{ payment }` or `{ error: { code, message } }`.
	 *
	 * @param string     $method  HTTP method.
	 * @param string     $path    Path on the server.
	 * @param array|null $body    JSON body.
	 * @param int        $timeout Seconds to wait for Lenden.
	 * @return array|WP_Error
	 */
	private function request( $method, $path, $body = null, $timeout = 20 ) {
		if ( ! $this->is_configured() ) {
			return new WP_Error( 'not_configured', __( 'Lenden server URL or API key is missing.', 'lenden-woocommerce' ) );
		}
		$args = array(
			'method'      => $method,
			'timeout'     => (int) $timeout,
			// Never follow a redirect: it would carry the API key to another address.
			'redirection' => 0,
			'headers'     => array(
				'Authorization' => 'Bearer ' . $this->api_key,
				'Accept'        => 'application/json',
				'User-Agent'    => 'Lenden-WooCommerce/' . LENDEN_WC_VERSION,
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$response = wp_remote_request( $this->server . $path, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		// Redirects aren't followed (the key must not travel on): say which address to use instead.
		if ( $status >= 300 && $status < 400 ) {
			$location = (string) wp_remote_retrieve_header( $response, 'location' );
			/* translators: %s: the address the server redirects to */
			return new WP_Error( 'server_redirects', sprintf( __( 'The Lenden server URL redirects to %s. Enter the final address (usually with https:// and without or with www.) in the settings.', 'lenden-woocommerce' ), $location ? $location : '?' ), array( 'status' => $status ) );
		}
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $status >= 200 && $status < 300 && is_array( $data ) && isset( $data['payment'] ) && is_array( $data['payment'] ) ) {
			return $data['payment'];
		}
		$code    = isset( $data['error']['code'] ) ? (string) $data['error']['code'] : 'http_' . $status;
		$message = isset( $data['error']['message'] ) ? (string) $data['error']['message'] : sprintf( 'Lenden answered with HTTP %d.', $status );
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
