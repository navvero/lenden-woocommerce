<?php
/**
 * The Lenden payment gateway.
 *
 * @package Lenden_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sends the buyer to the Lenden checkout and keeps the order in step with the Lenden payment.
 *
 * Order meta:
 * - `_lenden_payment_id`  the Lenden payment the order is waiting for now ('' while it is being replaced).
 * - `_lenden_payment_ids` every Lenden payment made for the order (webhooks for others are ignored).
 */
class Lenden_Gateway extends WC_Payment_Gateway {

	const ID = 'lenden';

	/**
	 * Statuses an order may be paid from.
	 */
	const PAYABLE_STATUSES = array( 'pending', 'on-hold', 'failed', 'cancelled' );

	/**
	 * Set while this plugin itself cancels an order, so the cancel hook doesn't call Lenden back.
	 *
	 * @var bool
	 */
	private static $syncing = false;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = self::ID;
		$this->icon               = apply_filters( 'lenden_wc_icon', '' );
		$this->has_fields         = false;
		$this->method_title       = __( 'Lenden', 'lenden-woocommerce' );
		$this->method_description = __( 'Buyers pay into your own bKash, Nagad, Rocket and other wallets on your Lenden checkout; Lenden confirms the payment from the money-received SMS and tells the store.', 'lenden-woocommerce' );
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * The gateway instance WooCommerce loaded, if any.
	 *
	 * @return Lenden_Gateway|null
	 */
	public static function instance() {
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return null;
		}
		$gateways = WC()->payment_gateways()->payment_gateways();
		return isset( $gateways[ self::ID ] ) && $gateways[ self::ID ] instanceof self ? $gateways[ self::ID ] : null;
	}

	/**
	 * Hooks that don't belong to one instance.
	 */
	public static function init_hooks() {
		add_action( 'template_redirect', array( __CLASS__, 'confirm_on_return' ) );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'cancel_lenden_payment' ), 10, 2 );
	}

	/**
	 * The address Lenden sends webhooks to.
	 *
	 * @return string
	 */
	public static function webhook_url() {
		return rest_url( 'lenden/v1/webhook' );
	}

	/**
	 * Settings fields.
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'        => array(
				'title'   => __( 'Enable/Disable', 'lenden-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable Lenden', 'lenden-woocommerce' ),
				'default' => 'no',
			),
			'title'          => array(
				'title'       => __( 'Title', 'lenden-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'The name buyers see at checkout.', 'lenden-woocommerce' ),
				'default'     => __( 'bKash, Nagad, Rocket & more', 'lenden-woocommerce' ),
				'desc_tip'    => true,
			),
			'description'    => array(
				'title'       => __( 'Description', 'lenden-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'Shown under the title at checkout.', 'lenden-woocommerce' ),
				'default'     => __( 'Pay with bKash, Nagad, Rocket or another mobile wallet. You will be taken to a secure payment page.', 'lenden-woocommerce' ),
				'desc_tip'    => true,
			),
			'connection'     => array(
				'title'       => __( 'Lenden connection', 'lenden-woocommerce' ),
				'type'        => 'title',
				'description' => sprintf(
					/* translators: 1: webhook URL, 2: store host name */
					__( 'In Lenden, open Apps, add an app for this store and copy its API key and webhook secret here. Set the app\'s webhook URL to %1$s and, if it lists allowed domains, add %2$s.', 'lenden-woocommerce' ),
					'<code>' . esc_html( self::webhook_url() ) . '</code>',
					'<code>' . esc_html( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) . '</code>'
				),
			),
			'server_url'     => array(
				'title'       => __( 'Lenden server URL', 'lenden-woocommerce' ),
				'type'        => 'url',
				'description' => __( 'The address of your Lenden server, for example https://pay.example.com.', 'lenden-woocommerce' ),
				'default'     => '',
				'placeholder' => 'https://pay.example.com',
			),
			'api_key'        => array(
				'title'       => __( 'API key', 'lenden-woocommerce' ),
				'type'        => 'password',
				'description' => __( 'Starts with lak_. Lenden shows it once, when the app is made or its key is renewed.', 'lenden-woocommerce' ),
				'default'     => '',
			),
			'webhook_secret' => array(
				'title'       => __( 'Webhook secret', 'lenden-woocommerce' ),
				'type'        => 'password',
				'description' => __( 'Starts with whsec_. Used to check that webhooks really come from your Lenden server.', 'lenden-woocommerce' ),
				'default'     => '',
			),
			'debug'          => array(
				'title'       => __( 'Debug log', 'lenden-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Log Lenden requests and webhooks', 'lenden-woocommerce' ),
				'description' => __( 'Logs go to WooCommerce → Status → Logs (source "lenden"). Keys are never logged.', 'lenden-woocommerce' ),
				'default'     => 'no',
			),
		);
	}

	/**
	 * Keep pasted values tidy.
	 *
	 * @param string $key   Field key.
	 * @param string $value Posted value.
	 * @return string
	 */
	public function validate_server_url_field( $key, $value ) {
		$url = untrailingslashit( esc_url_raw( trim( (string) $value ) ) );
		if ( '' === $url ) {
			return '';
		}
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		// Plain http only for development hosts; the API key must never cross the internet unencrypted.
		$is_dev = in_array( $host, array( 'localhost', '127.0.0.1', '[::1]' ), true ) || (bool) preg_match( '/\.(?:localhost|test)$/', $host );
		if ( '' !== $host && ( 'https' === $scheme || ( 'http' === $scheme && $is_dev ) ) ) {
			return $url;
		}
		if ( class_exists( 'WC_Admin_Settings' ) ) {
			WC_Admin_Settings::add_error( __( 'The Lenden server URL must start with https:// (plain http:// is allowed only for localhost and .test development addresses). The previous URL was kept.', 'lenden-woocommerce' ) );
		}
		return (string) $this->get_option( $key );
	}

	/**
	 * Keep pasted keys tidy.
	 *
	 * @param string $key   Field key.
	 * @param string $value Posted value.
	 * @return string
	 */
	public function validate_password_field( $key, $value ) {
		return trim( wp_unslash( (string) $value ) );
	}

	/**
	 * Warn about missing settings on the settings page.
	 */
	public function admin_options() {
		if ( 'BDT' !== get_woocommerce_currency() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Lenden takes payments in Taka only. It is hidden at checkout while the store currency is not BDT.', 'lenden-woocommerce' ) . '</p></div>';
		}
		if ( 'yes' === $this->enabled && ( ! $this->api()->is_configured() || '' === $this->get_option( 'webhook_secret' ) ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Fill in the Lenden server URL, API key and webhook secret before taking payments.', 'lenden-woocommerce' ) . '</p></div>';
		}
		parent::admin_options();
	}

	/**
	 * API client with the saved settings.
	 *
	 * @return Lenden_API
	 */
	public function api() {
		return new Lenden_API( $this->get_option( 'server_url' ), $this->get_option( 'api_key' ) );
	}

	/**
	 * Only for Taka orders, and only once it is set up.
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( ! parent::is_available() || ! $this->api()->is_configured() ) {
			return false;
		}
		$order_id = absint( get_query_var( 'order-pay' ) );
		$currency = $order_id && ( $order = wc_get_order( $order_id ) ) ? $order->get_currency() : get_woocommerce_currency();
		return 'BDT' === $currency;
	}

	/**
	 * Create (or reuse) the Lenden payment and send the buyer to its checkout.
	 *
	 * @param int $order_id Order id.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return $this->checkout_error( __( 'Order not found.', 'lenden-woocommerce' ) );
		}
		if ( 'BDT' !== $order->get_currency() ) {
			return $this->checkout_error( __( 'This payment method takes Taka (BDT) only.', 'lenden-woocommerce' ) );
		}

		$external_id = (string) $order->get_id();

		$payment = $this->api()->create_payment( $this->payment_body( $order, $external_id ) );
		if ( is_wp_error( $payment ) && 'external_id_conflict' === $payment->get_error_code() ) {
			// The order total changed since its last try: close the old payment and make a new one.
			$payment = $this->replace_payment( $order, $external_id );
		}
		if ( is_wp_error( $payment ) ) {
			$this->log( sprintf( 'Order %d: creating the payment failed: %s %s', $order->get_id(), $payment->get_error_code(), $payment->get_error_message() ), 'error' );
			$order->save();
			return $this->checkout_error( __( 'The payment could not be started. Please try again in a moment.', 'lenden-woocommerce' ) );
		}

		$is_new = ! in_array( $payment['id'], (array) $order->get_meta( '_lenden_payment_ids' ), true );
		$this->remember_payment( $order, $payment['id'] );
		$order->save();
		$this->log( sprintf( 'Order %d: payment %s (%s).', $order->get_id(), $payment['id'], $payment['status'] ) );

		if ( 'paid' === $payment['status'] || 'refunded' === $payment['status'] ) {
			self::apply_payment( $order, $payment, 'checkout' );
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}
		if ( 'pending' !== $payment['status'] ) {
			return $this->checkout_error( __( 'A payment for this order is being checked. Please wait for it to finish.', 'lenden-woocommerce' ) );
		}
		if ( $is_new ) {
			$order->add_order_note(
				/* translators: %s: Lenden payment id */
				sprintf( __( 'Lenden payment %s started; waiting for the buyer to pay.', 'lenden-woocommerce' ), $payment['id'] )
			);
		}
		return array(
			'result'   => 'success',
			'redirect' => $payment['checkoutUrl'],
		);
	}

	/**
	 * Body of POST /api/v1/payments for the order.
	 *
	 * @param WC_Order $order       Order.
	 * @param string   $external_id External id.
	 * @return array
	 */
	private function payment_body( WC_Order $order, $external_id ) {
		$customer = array();
		$name     = trim( $order->get_formatted_billing_full_name() );
		if ( '' !== $name ) {
			$customer['name'] = mb_substr( $name, 0, 80 );
		}
		$phone = self::bd_phone( $order->get_billing_phone() );
		if ( $phone ) {
			$customer['phone'] = $phone;
		}
		$email = $order->get_billing_email();
		if ( $email && is_email( $email ) && strlen( $email ) <= 120 ) {
			$customer['email'] = $email;
		}

		// Pay-for-order (from the account page) goes back there; the normal checkout goes back to it.
		$cancel_url = is_wc_endpoint_url( 'order-pay' ) ? $order->get_checkout_payment_url() : wc_get_checkout_url();

		$body = array(
			'amount'      => wc_format_decimal( $order->get_total(), 2 ),
			/* translators: %s: order number */
			'description' => mb_substr( sprintf( __( 'Order #%s', 'lenden-woocommerce' ), $order->get_order_number() ), 0, 200 ),
			'externalId'  => $external_id,
			'metadata'    => array(
				'orderId'     => $order->get_id(),
				'orderNumber' => (string) $order->get_order_number(),
				'source'      => 'woocommerce',
			),
			'successUrl'  => $this->get_return_url( $order ),
			'cancelUrl'   => $cancel_url,
		);
		if ( $customer ) {
			$body['customer'] = $customer;
		}
		return apply_filters( 'lenden_wc_payment_body', $body, $order );
	}

	/**
	 * The order's open payment has another amount: if it is still pending, cancel it and start again.
	 *
	 * @param WC_Order $order       Order.
	 * @param string   $external_id External id.
	 * @return array|WP_Error
	 */
	private function replace_payment( WC_Order $order, $external_id ) {
		$api      = $this->api();
		$existing = $api->find_payment( $external_id );
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}
		if ( in_array( $existing['status'], array( 'expired', 'cancelled' ), true ) ) {
			// Already closed: there is nothing to cancel, so start a new one.
			return $api->create_payment( $this->payment_body( $order, $external_id ) );
		}
		if ( 'pending' !== $existing['status'] ) {
			// Paid, refunded or being checked: hand it back as it is, the caller deals with it.
			return $existing;
		}
		$this->remember_payment( $order, $existing['id'] );
		// Nothing is current while the old payment closes, so its "cancelled" webhook changes nothing.
		$order->update_meta_data( '_lenden_payment_id', '' );
		$order->save();
		$cancelled = $api->cancel_payment( $existing['id'] );
		if ( is_wp_error( $cancelled ) ) {
			return $cancelled;
		}
		$order->add_order_note(
			/* translators: %s: Lenden payment id */
			sprintf( __( 'Order total changed: Lenden payment %s was closed and a new one made.', 'lenden-woocommerce' ), $existing['id'] )
		);
		return $api->create_payment( $this->payment_body( $order, $external_id ) );
	}

	/**
	 * Make the payment the order's current one (not saved).
	 *
	 * @param WC_Order $order      Order.
	 * @param string   $payment_id Lenden payment id.
	 */
	private function remember_payment( WC_Order $order, $payment_id ) {
		$ids = (array) $order->get_meta( '_lenden_payment_ids' );
		if ( ! in_array( $payment_id, $ids, true ) ) {
			$ids[] = $payment_id;
		}
		$order->update_meta_data( '_lenden_payment_ids', array_values( array_filter( $ids ) ) );
		$order->update_meta_data( '_lenden_payment_id', $payment_id );
	}

	/**
	 * A Bangladeshi mobile number as Lenden accepts it, or null.
	 *
	 * @param string $raw Phone as typed.
	 * @return string|null
	 */
	public static function bd_phone( $raw ) {
		$bangla = array( '০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯' );
		$phone  = preg_replace( '/[\s\-().]/', '', str_replace( $bangla, range( 0, 9 ), (string) $raw ) );
		if ( preg_match( '/^(?:\+?880|0)?(1[3-9]\d{8})$/', $phone, $m ) ) {
			return '0' . $m[1];
		}
		return null;
	}

	/**
	 * Bring the order in line with the Lenden payment. Safe to call any number of times.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $payment Payment as the API returns it.
	 * @param string   $source  What asked: checkout, webhook or return.
	 */
	public static function apply_payment( WC_Order $order, array $payment, $source ) {
		$ids = (array) $order->get_meta( '_lenden_payment_ids' );
		if ( empty( $payment['id'] ) || ! in_array( $payment['id'], $ids, true ) ) {
			return;
		}
		$is_current = $order->get_meta( '_lenden_payment_id' ) === $payment['id'];
		// A closed payment only fails or cancels an order that still waits for Lenden, not one moved to another method.
		$uses_lenden = self::ID === $order->get_payment_method();

		switch ( $payment['status'] ) {
			case 'paid':
				self::mark_paid( $order, $payment );
				self::sync_refunds( $order, $payment );
				break;

			case 'refunded':
				self::sync_refunds( $order, $payment );
				break;

			case 'expired':
				if ( $is_current && $uses_lenden && $order->has_status( array( 'pending', 'on-hold' ) ) ) {
					self::set_status( $order, 'failed', __( 'The Lenden payment expired before the buyer paid.', 'lenden-woocommerce' ) );
				}
				break;

			case 'cancelled':
				if ( ! $is_current ) {
					break;
				}
				if ( $order->is_paid() && self::paid_by( $order, $payment ) ) {
					// The owner reversed a payment that was confirmed before its SMS came, and the money never arrived.
					self::set_status( $order, 'on-hold', __( 'Lenden reversed this payment: the money never arrived. Do not ship until it is sorted out.', 'lenden-woocommerce' ) );
				} elseif ( $uses_lenden && $order->has_status( array( 'pending', 'on-hold', 'failed' ) ) ) {
					self::set_status( $order, 'cancelled', __( 'The Lenden payment was cancelled.', 'lenden-woocommerce' ) );
				}
				break;
		}

		if ( 'checkout' !== $source ) {
			self::log_static( sprintf( 'Order %d: payment %s is %s (%s).', $order->get_id(), $payment['id'], $payment['status'], $source ) );
		}
	}

	/**
	 * Whether the order was paid by this Lenden payment.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $payment Payment.
	 * @return bool
	 */
	private static function paid_by( WC_Order $order, array $payment ) {
		return (string) $order->get_meta( '_lenden_paid_payment_id' ) === $payment['id'];
	}

	/**
	 * Complete the order for a paid payment.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $payment Payment.
	 */
	private static function mark_paid( WC_Order $order, array $payment ) {
		if ( ! $order->has_status( self::PAYABLE_STATUSES ) ) {
			if ( self::paid_by( $order, $payment ) ) {
				// Paid already by this payment; its SMS may have arrived since and shown less money.
				self::hold_if_short( $order, $payment );
			} elseif ( ! in_array( $payment['id'], (array) $order->get_meta( '_lenden_extra_paid' ), true ) ) {
				$extra   = (array) $order->get_meta( '_lenden_extra_paid' );
				$extra[] = $payment['id'];
				$order->update_meta_data( '_lenden_extra_paid', $extra );
				$order->add_order_note(
					/* translators: 1: Lenden payment id, 2: TrxID */
					sprintf( __( 'Lenden payment %1$s (TrxID %2$s) also paid this order, which was already paid. Refund it in Lenden.', 'lenden-woocommerce' ), $payment['id'], (string) $payment['trxId'] )
				);
				$order->save();
			}
			return;
		}
		if ( $order->has_status( 'on-hold' ) && self::paid_by( $order, $payment ) ) {
			// Put on hold by hand or after a reversal: leave it to the owner.
			return;
		}

		$expected = (float) wc_format_decimal( $order->get_total(), 2 );
		if ( abs( (float) $payment['amount'] - $expected ) > 0.009 ) {
			if ( ! $order->has_status( 'on-hold' ) ) {
				self::set_status(
					$order,
					'on-hold',
					/* translators: 1: paid amount, 2: order total */
					sprintf( __( 'Lenden payment amount ৳%1$s does not match the order total ৳%2$s. Check it before shipping.', 'lenden-woocommerce' ), $payment['amount'], wc_format_decimal( $expected, 2 ) )
				);
			}
			return;
		}

		$note = sprintf(
			/* translators: 1: wallet (bKash, Nagad, ...), 2: TrxID, 3: Lenden payment id */
			__( 'Paid with %1$s. TrxID: %2$s. Lenden payment: %3$s.', 'lenden-woocommerce' ),
			self::provider_name( (string) $payment['provider'] ),
			$payment['trxId'] ? $payment['trxId'] : '—',
			$payment['id']
		);
		if ( ! empty( $payment['payerNumber'] ) ) {
			/* translators: %s: payer's wallet number */
			$note .= ' ' . sprintf( __( 'Payer number: %s.', 'lenden-woocommerce' ), $payment['payerNumber'] );
		}
		if ( ! empty( $payment['fee'] ) && (float) $payment['fee'] > 0 ) {
			/* translators: %s: fee in Taka */
			$note .= ' ' . sprintf( __( 'The buyer also paid a ৳%s fee.', 'lenden-woocommerce' ), $payment['fee'] );
		}
		if ( false === $payment['smsConfirmed'] ) {
			$note .= ' ' . __( 'Confirmed before its SMS arrived; Lenden can still reverse it if the money never comes.', 'lenden-woocommerce' );
		}

		$order->update_meta_data( '_lenden_payment_id', $payment['id'] );
		$order->update_meta_data( '_lenden_paid_payment_id', $payment['id'] );
		$order->add_order_note( $note );
		$order->payment_complete( $payment['trxId'] ? $payment['trxId'] : $payment['id'] );
		self::hold_if_short( $order, $payment );
	}

	/**
	 * Put the order on hold (once) when Lenden's SMS shows less money than the payment asked for.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $payment Payment.
	 */
	private static function hold_if_short( WC_Order $order, array $payment ) {
		// Once per payment: an owner who checked it and released the order isn't overruled by a later webhook.
		if ( ! isset( $payment['paidAmount'] ) || '' === (string) $payment['paidAmount'] || $order->has_status( 'on-hold' ) || (string) $order->get_meta( '_lenden_short_held' ) === $payment['id'] ) {
			return;
		}
		$asked = (float) $payment['amount'] + ( isset( $payment['fee'] ) ? (float) $payment['fee'] : 0.0 );
		if ( (float) $payment['paidAmount'] + 0.009 >= $asked ) {
			return;
		}
		$order->update_meta_data( '_lenden_short_held', $payment['id'] );
		self::set_status(
			$order,
			'on-hold',
			/* translators: 1: amount that arrived, 2: amount asked (payment amount plus fee) */
			sprintf( __( 'Lenden\'s SMS shows only ৳%1$s arrived of ৳%2$s asked. Check before shipping.', 'lenden-woocommerce' ), wc_format_decimal( $payment['paidAmount'], 2 ), wc_format_decimal( $asked, 2 ) )
		);
	}

	/**
	 * Add WooCommerce refunds for money refunded in Lenden (never more than the order total).
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $payment Payment.
	 */
	private static function sync_refunds( WC_Order $order, array $payment ) {
		if ( ! self::paid_by( $order, $payment ) ) {
			return;
		}
		$refunded = min( (float) $payment['refundedAmount'], (float) $order->get_total() );
		$missing  = round( $refunded - (float) $order->get_total_refunded(), 2 );
		if ( $missing <= 0 ) {
			return;
		}
		$refund = wc_create_refund(
			array(
				'order_id'       => $order->get_id(),
				'amount'         => wc_format_decimal( $missing, 2 ),
				/* translators: %s: Lenden payment id */
				'reason'         => sprintf( __( 'Refunded in Lenden (payment %s).', 'lenden-woocommerce' ), $payment['id'] ),
				'refund_payment' => false,
				'restock_items'  => false,
			)
		);
		if ( is_wp_error( $refund ) ) {
			self::log_static( sprintf( 'Order %d: refund of %s failed: %s', $order->get_id(), $missing, $refund->get_error_message() ), 'error' );
			$order->add_order_note(
				/* translators: %s: amount in Taka */
				sprintf( __( '৳%s was refunded in Lenden, but the refund could not be added here. Add it by hand.', 'lenden-woocommerce' ), wc_format_decimal( $missing, 2 ) )
			);
		}
	}

	/**
	 * Change the status without calling Lenden back.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $status New status.
	 * @param string   $note   Note.
	 */
	private static function set_status( WC_Order $order, $status, $note ) {
		self::$syncing = true;
		try {
			$order->update_status( $status, $note );
		} finally {
			self::$syncing = false;
		}
	}

	/**
	 * On the order-received page, ask Lenden in case the webhook hasn't come yet.
	 */
	public static function confirm_on_return() {
		if ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() ) {
			return;
		}
		$order_id = absint( get_query_var( 'order-received' ) );
		$key      = isset( $_GET['key'] ) ? wc_clean( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order || self::ID !== $order->get_payment_method() || ! hash_equals( $order->get_order_key(), $key ) || ! $order->has_status( array( 'pending', 'failed' ) ) ) {
			return;
		}
		$payment_id = (string) $order->get_meta( '_lenden_payment_id' );
		$gateway    = self::instance();
		if ( '' === $payment_id || ! $gateway ) {
			return;
		}
		// Short timeout: the buyer is waiting for this page; the webhook catches up if Lenden is slow.
		$payment = $gateway->api()->get_payment( $payment_id, 5 );
		if ( is_wp_error( $payment ) ) {
			self::log_static( sprintf( 'Order %d: checking payment %s failed: %s', $order->get_id(), $payment_id, $payment->get_error_message() ), 'error' );
			return;
		}
		self::with_lock(
			$order->get_id(),
			static function () use ( $order_id, $payment ) {
				$fresh = wc_get_order( $order_id );
				if ( $fresh ) {
					self::apply_payment( $fresh, $payment, 'return' );
				}
			}
		);
	}

	/**
	 * When the order is cancelled in the store, close its pending Lenden payment.
	 *
	 * @param int      $order_id Order id.
	 * @param WC_Order $order    Order.
	 */
	public static function cancel_lenden_payment( $order_id, $order = null ) {
		if ( self::$syncing ) {
			return;
		}
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order || self::ID !== $order->get_payment_method() ) {
			return;
		}
		$payment_id = (string) $order->get_meta( '_lenden_payment_id' );
		$gateway    = self::instance();
		if ( '' === $payment_id || ! $gateway || self::paid_by( $order, array( 'id' => $payment_id ) ) ) {
			return;
		}
		$result = $gateway->api()->cancel_payment( $payment_id );
		if ( is_wp_error( $result ) && 'not_pending' !== $result->get_error_code() ) {
			self::log_static( sprintf( 'Order %d: cancelling payment %s failed: %s', $order->get_id(), $payment_id, $result->get_error_message() ), 'error' );
		}
	}

	/**
	 * Run $callback while holding a short lock for the order, so the webhook and the return page
	 * can't complete the same order at once. Returns false when another request holds it.
	 *
	 * @param int      $order_id Order id.
	 * @param callable $callback Work.
	 * @return bool
	 */
	public static function with_lock( $order_id, callable $callback ) {
		global $wpdb;
		$name  = 'lenden_wc_lock_' . absint( $order_id );
		$now   = time();
		$token = wp_generate_uuid4() . '|' . $now;
		// One atomic statement straight on the table (no object cache): take the lock if it is free
		// or stale (older than 60 seconds, from a request that died), otherwise leave it alone.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = IF(CAST(SUBSTRING_INDEX(option_value, '|', -1) AS UNSIGNED) < %d, %s, option_value)",
				$name,
				$token,
				$now - 60,
				$token
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$holder = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		if ( $holder !== $token ) {
			return false;
		}
		try {
			$callback();
		} finally {
			// Release only our own lock, never one a later request took over.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $token ) );
		}
		return true;
	}

	/**
	 * Wallet name for notes.
	 *
	 * @param string $slug Provider slug from Lenden.
	 * @return string
	 */
	public static function provider_name( $slug ) {
		$names = array(
			'bkash'     => 'bKash',
			'nagad'     => 'Nagad',
			'rocket'    => 'Rocket',
			'upay'      => 'Upay',
			'cellfin'   => 'CellFin',
			'tap'       => 'Tap',
			'okwallet'  => 'OK Wallet',
			'ipay'      => 'iPay',
			'pathaopay' => 'Pathao Pay',
		);
		if ( isset( $names[ $slug ] ) ) {
			return $names[ $slug ];
		}
		return '' !== $slug ? $slug : __( 'a wallet', 'lenden-woocommerce' );
	}

	/**
	 * A checkout error.
	 *
	 * @param string $message Message for the buyer.
	 * @return array
	 */
	private function checkout_error( $message ) {
		wc_add_notice( $message, 'error' );
		return array( 'result' => 'failure' );
	}

	/**
	 * Log when debug logging is on.
	 *
	 * @param string $message Message.
	 * @param string $level   Level.
	 */
	public function log( $message, $level = 'info' ) {
		if ( 'yes' === $this->get_option( 'debug' ) || 'error' === $level ) {
			wc_get_logger()->log( $level, $message, array( 'source' => 'lenden' ) );
		}
	}

	/**
	 * Log through the loaded gateway.
	 *
	 * @param string $message Message.
	 * @param string $level   Level.
	 */
	public static function log_static( $message, $level = 'info' ) {
		$gateway = self::instance();
		if ( $gateway ) {
			$gateway->log( $message, $level );
		} elseif ( 'error' === $level ) {
			wc_get_logger()->log( $level, $message, array( 'source' => 'lenden' ) );
		}
	}
}
