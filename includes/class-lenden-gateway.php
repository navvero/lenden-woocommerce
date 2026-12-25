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
 * - `_lenden_payment_id`      the Lenden payment the order is waiting for now ('' while it is being replaced).
 * - `_lenden_payment_ids`     every Lenden payment made for the order (webhooks for others are ignored).
 * - `_lenden_paid_payment_id` the payment that paid the order.
 * - `_lenden_extra_paid`      other payments that were paid as well.
 * - `_lenden_short_held`, `_lenden_reversed` the payment the order was already put on hold for, so an
 *   owner who checked and released the order isn't overruled by a repeated webhook.
 */
class Lenden_Gateway extends WC_Payment_Gateway {

	const ID = 'lenden';

	/**
	 * Statuses an order may be paid from.
	 */
	const PAYABLE_STATUSES = array( 'pending', 'on-hold', 'failed', 'cancelled' );

	/**
	 * The email addresses Lenden accepts (stricter than `is_email()`).
	 */
	const EMAIL = "/^(?:[a-z0-9_'+-]+\\.)*[a-z0-9_'+-]*[a-z0-9_+-]@(?:[a-z0-9][a-z0-9-]*\\.)+[a-z]{2,}$/i";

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
	 * The gateway instance WooCommerce loaded; null when a filter removed it.
	 *
	 * @return Lenden_Gateway|null
	 */
	public static function instance() {
		return WC()->payment_gateways()->payment_gateways()[ self::ID ] ?? null;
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
	private static function webhook_url() {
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
	 * Tidy the server URL and refuse one that would send the API key unencrypted.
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
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		return 'BDT' === ( $order ? $order->get_currency() : get_woocommerce_currency() );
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

		$payment = $this->api()->create_payment( $this->payment_body( $order ) );
		if ( is_wp_error( $payment ) && 'external_id_conflict' === $payment->get_error_code() ) {
			// The order total changed since its last try: close the old payment and make a new one.
			$payment = $this->replace_payment( $order );
		}
		if ( ! is_wp_error( $payment ) && ! self::belongs_to( $order, $payment ) ) {
			$payment = self::other_store_error();
		}
		if ( is_wp_error( $payment ) ) {
			self::log( sprintf( 'Order %d: creating the payment failed: %s %s', $order->get_id(), $payment->get_error_code(), $payment->get_error_message() ), 'error' );
			return $this->checkout_error( __( 'The payment could not be started. Please try again in a moment.', 'lenden-woocommerce' ) );
		}

		$is_new = ! in_array( $payment['id'], (array) $order->get_meta( '_lenden_payment_ids' ), true );
		$this->remember_payment( $order, $payment['id'] );
		$order->save();
		self::log( sprintf( 'Order %d: payment %s (%s).', $order->get_id(), $payment['id'], $payment['status'] ) );

		if ( 'paid' === $payment['status'] ) {
			self::apply_payment( $order->get_id(), $payment, 'checkout' );
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}
		// A bank or QR payment being checked (review) shows its progress on Lenden's page.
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
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private function payment_body( WC_Order $order ) {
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
		// Lenden refuses the whole payment over an email it can't accept, so only one it can is sent.
		if ( strlen( $email ) <= 120 && preg_match( self::EMAIL, $email ) ) {
			$customer['email'] = $email;
		}

		// Pay-for-order (from the account page) goes back there; the normal checkout goes back to it.
		$cancel_url = is_wc_endpoint_url( 'order-pay' ) ? $order->get_checkout_payment_url() : wc_get_checkout_url();

		$body = array(
			'amount'      => wc_format_decimal( $order->get_total(), 2 ),
			/* translators: %s: order number */
			'description' => mb_substr( sprintf( __( 'Order #%s', 'lenden-woocommerce' ), $order->get_order_number() ), 0, 200 ),
			'externalId'  => (string) $order->get_id(),
			'metadata'    => array(
				'orderId'     => $order->get_id(),
				'orderNumber' => (string) $order->get_order_number(),
				'orderKey'    => $order->get_order_key(),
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
	 * Whether a payment Lenden found for the order's id was really made for this order. Two stores
	 * using one Lenden app would otherwise get each other's payments for the same order number.
	 * Payments made before version 1.0.4 carry no order key.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $payment Payment.
	 * @return bool
	 */
	private static function belongs_to( WC_Order $order, array $payment ) {
		$key = $payment['metadata']['orderKey'] ?? null;
		return ! is_string( $key ) || hash_equals( $order->get_order_key(), $key );
	}

	/**
	 * The error for a payment that belongs to another store.
	 *
	 * @return WP_Error
	 */
	private static function other_store_error() {
		return new WP_Error( 'other_store', __( 'Another store uses the same Lenden app and already has a payment for this order number. Give each store its own app in Lenden.', 'lenden-woocommerce' ) );
	}

	/**
	 * The order's open payment has another amount: if it is still pending, cancel it and start again.
	 *
	 * @param WC_Order $order Order.
	 * @return array|WP_Error
	 */
	private function replace_payment( WC_Order $order ) {
		$api      = $this->api();
		$existing = $api->find_payment( (string) $order->get_id() );
		if ( is_wp_error( $existing ) || in_array( $existing['status'], array( 'paid', 'review' ), true ) ) {
			// Paid or being checked: hand it back as it is, the caller deals with it.
			return $existing;
		}
		if ( ! self::belongs_to( $order, $existing ) ) {
			return self::other_store_error();
		}
		if ( 'pending' === $existing['status'] ) {
			$this->remember_payment( $order, $existing['id'] );
			// Nothing is current while the old payment closes, so its "cancelled" webhook changes nothing.
			$order->update_meta_data( '_lenden_payment_id', '' );
			$order->save();
			$cancelled = $api->cancel_payment( $existing['id'] );
			if ( is_wp_error( $cancelled ) ) {
				// Still open: keep waiting for it.
				$order->update_meta_data( '_lenden_payment_id', $existing['id'] );
				$order->save();
				return $cancelled;
			}
			$order->add_order_note(
				/* translators: %s: Lenden payment id */
				sprintf( __( 'Order total changed: Lenden payment %s was closed.', 'lenden-woocommerce' ), $existing['id'] )
			);
		}
		return $api->create_payment( $this->payment_body( $order ) );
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
	private static function bd_phone( $raw ) {
		$bangla = array( '০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯' );
		$phone  = preg_replace( '/[\s\-().]/', '', str_replace( $bangla, range( 0, 9 ), (string) $raw ) );
		if ( preg_match( '/^(?:\+?880|0)?(1[3-9]\d{8})$/', $phone, $m ) ) {
			return '0' . $m[1];
		}
		return null;
	}

	/**
	 * Bring the order in line with the Lenden payment. Safe to call any number of times; the order is
	 * locked meanwhile, so the webhook, the return page and the checkout can't change it at once.
	 *
	 * @param int    $order_id Order id.
	 * @param array  $payment  Payment as the API returns it.
	 * @param string $source   What asked: checkout, webhook or return.
	 * @return bool False when another request is working on the order, or it couldn't be changed: try again later.
	 */
	public static function apply_payment( $order_id, array $payment, $source ) {
		$applied = true;
		$locked  = self::with_lock(
			$order_id,
			static function () use ( $order_id, $payment, $source, &$applied ) {
				// Read after taking the lock: another request may just have changed it.
				$order = wc_get_order( $order_id );
				if ( $order && in_array( $payment['id'], (array) $order->get_meta( '_lenden_payment_ids' ), true ) ) {
					$applied = self::update_order( $order, $payment );
					self::log( sprintf( 'Order %d: payment %s is %s (%s)%s', $order_id, $payment['id'], $payment['status'], $source, $applied ? '.' : ', but the order could not be updated.' ), $applied ? 'info' : 'error' );
				}
			}
		);
		return $locked && $applied;
	}

	/**
	 * Move the order to match one of its payments.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $payment Payment.
	 * @return bool False when WooCommerce couldn't complete the order.
	 */
	private static function update_order( WC_Order $order, array $payment ) {
		$paid_by = self::paid_by( $order, $payment );
		// An unpaid payment only fails or cancels an order that still waits for it, not one moved to another method.
		$waiting = ! $paid_by && self::ID === $order->get_payment_method() && $order->get_meta( '_lenden_payment_id' ) === $payment['id'];

		switch ( $payment['status'] ) {
			case 'paid':
				if ( ! self::mark_paid( $order, $payment ) ) {
					return false;
				}
				self::sync_refunds( $order, $payment );
				break;

			case 'refunded':
				if ( $paid_by ) {
					self::sync_refunds( $order, $payment );
				} elseif ( $waiting && $order->has_status( array( 'pending', 'on-hold', 'failed' ) ) ) {
					self::set_status( $order, 'cancelled', __( 'The Lenden payment was paid and refunded.', 'lenden-woocommerce' ) );
				}
				break;

			case 'expired':
				if ( $waiting && $order->has_status( array( 'pending', 'on-hold' ) ) ) {
					self::set_status( $order, 'failed', __( 'The Lenden payment expired before the buyer paid.', 'lenden-woocommerce' ) );
				}
				break;

			case 'cancelled':
				if ( $paid_by && ( $order->is_paid() || $order->has_status( 'on-hold' ) ) ) {
					// The owner reversed a payment that was confirmed before its SMS came, and the money never arrived.
					self::hold_once( $order, $payment, '_lenden_reversed', __( 'Lenden reversed this payment: the money never arrived. Do not ship until it is sorted out.', 'lenden-woocommerce' ) );
				} elseif ( $waiting && $order->has_status( array( 'pending', 'on-hold', 'failed' ) ) ) {
					self::set_status( $order, 'cancelled', __( 'The Lenden payment was cancelled.', 'lenden-woocommerce' ) );
				}
				break;
		}
		return true;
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
	 * @return bool False when WooCommerce couldn't complete the order.
	 */
	private static function mark_paid( WC_Order $order, array $payment ) {
		if ( self::paid_by( $order, $payment ) ) {
			// Paid already by this payment; its SMS may have arrived since and shown less money.
			self::hold_if_short( $order, $payment );
			return true;
		}
		if ( ! $order->has_status( self::PAYABLE_STATUSES ) ) {
			$extra = array_filter( (array) $order->get_meta( '_lenden_extra_paid' ) );
			if ( ! in_array( $payment['id'], $extra, true ) ) {
				$extra[] = $payment['id'];
				$order->update_meta_data( '_lenden_extra_paid', $extra );
				$order->save();
				$order->add_order_note(
					/* translators: %s: Lenden payment id */
					sprintf( __( 'Lenden payment %s also paid this order, which was already paid. Refund it in Lenden.', 'lenden-woocommerce' ), $payment['id'] )
				);
			}
			return true;
		}

		$transaction_id = $payment['trxId'] ? $payment['trxId'] : $payment['id'];
		$order->update_meta_data( '_lenden_payment_id', $payment['id'] );

		$total = (float) $order->get_total();
		if ( abs( (float) $payment['amount'] - $total ) > 0.009 ) {
			$order->set_transaction_id( $transaction_id );
			self::hold_once(
				$order,
				$payment,
				'_lenden_paid_payment_id',
				/* translators: 1: Lenden payment id, 2: paid amount, 3: order total */
				sprintf( __( 'Lenden payment %1$s of ৳%2$s does not match the order total ৳%3$s. Check it before shipping.', 'lenden-woocommerce' ), $payment['id'], $payment['amount'], wc_format_decimal( $total, 2 ) )
			);
			return true;
		}

		/* translators: %s: Lenden payment id */
		$note = array( sprintf( __( 'Lenden payment %s is paid.', 'lenden-woocommerce' ), $payment['id'] ) );
		// Bank and QR payments have no wallet or TrxID.
		if ( $payment['provider'] ) {
			/* translators: %s: wallet (bKash, Nagad, ...) */
			$note[] = sprintf( __( 'Wallet: %s.', 'lenden-woocommerce' ), self::provider_name( $payment['provider'] ) );
		}
		if ( $payment['trxId'] ) {
			/* translators: %s: the wallet's transaction id */
			$note[] = sprintf( __( 'TrxID: %s.', 'lenden-woocommerce' ), $payment['trxId'] );
		}
		if ( $payment['payerNumber'] ) {
			/* translators: %s: payer's wallet number */
			$note[] = sprintf( __( 'Payer number: %s.', 'lenden-woocommerce' ), $payment['payerNumber'] );
		}
		if ( (float) $payment['fee'] > 0 ) {
			/* translators: %s: fee in Taka */
			$note[] = sprintf( __( 'The buyer also paid a ৳%s fee.', 'lenden-woocommerce' ), $payment['fee'] );
		}
		if ( ! $payment['smsConfirmed'] ) {
			$note[] = __( 'Confirmed before its SMS arrived; Lenden can still reverse it if the money never comes.', 'lenden-woocommerce' );
		}

		$order->update_meta_data( '_lenden_paid_payment_id', $payment['id'] );
		if ( ! $order->payment_complete( $transaction_id ) ) {
			// WooCommerce logged why. The order isn't paid here yet, so the next webhook tries again.
			$order->delete_meta_data( '_lenden_paid_payment_id' );
			$order->save();
			return false;
		}
		$order->add_order_note( implode( ' ', $note ) );
		self::hold_if_short( $order, $payment );
		return true;
	}

	/**
	 * Hold a paid order when Lenden recorded less money than the payment asked for.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $payment Payment.
	 */
	private static function hold_if_short( WC_Order $order, array $payment ) {
		$asked = (float) $payment['amount'] + (float) $payment['fee'];
		if ( null === $payment['paidAmount'] || (float) $payment['paidAmount'] + 0.009 >= $asked || ! $order->is_paid() ) {
			return;
		}
		self::hold_once(
			$order,
			$payment,
			'_lenden_short_held',
			/* translators: 1: amount that arrived, 2: amount asked (payment amount plus fee) */
			sprintf( __( 'Lenden recorded only ৳%1$s of the ৳%2$s asked. Check before shipping.', 'lenden-woocommerce' ), $payment['paidAmount'], wc_format_decimal( $asked, 2 ) )
		);
	}

	/**
	 * Put the order on hold with a note, once per payment and reason.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $payment Payment.
	 * @param string   $meta    Order meta that remembers the payment it was held for.
	 * @param string   $note    Note.
	 */
	private static function hold_once( WC_Order $order, array $payment, $meta, $note ) {
		if ( $order->get_meta( $meta ) === $payment['id'] ) {
			return;
		}
		$order->update_meta_data( $meta, $payment['id'] );
		if ( $order->has_status( 'on-hold' ) ) {
			// WooCommerce drops the note of a status change that changes nothing.
			$order->save();
			$order->add_order_note( $note );
		} else {
			self::set_status( $order, 'on-hold', $note );
		}
	}

	/**
	 * Add WooCommerce refunds for money refunded in Lenden (never more than the order total). Money
	 * the buyer sent on top of what was asked goes back first: that part was never the order's.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $payment Payment.
	 */
	private static function sync_refunds( WC_Order $order, array $payment ) {
		if ( ! self::paid_by( $order, $payment ) ) {
			return;
		}
		$extra    = null === $payment['paidAmount'] ? 0.0 : max( 0.0, (float) $payment['paidAmount'] - (float) $payment['amount'] - (float) $payment['fee'] );
		$refunded = min( max( 0.0, (float) $payment['refundedAmount'] - $extra ), (float) $order->get_total() );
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
			self::log( sprintf( 'Order %d: refund of %s failed: %s', $order->get_id(), $missing, $refund->get_error_message() ), 'error' );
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
		if ( ! is_order_received_page() ) {
			return;
		}
		$order_id = absint( get_query_var( 'order-received' ) );
		$key      = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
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
			self::log( sprintf( 'Order %d: checking payment %s failed: %s', $order->get_id(), $payment_id, $payment->get_error_message() ), 'error' );
			return;
		}
		self::apply_payment( $order_id, $payment, 'return' );
	}

	/**
	 * When the order is cancelled in the store, close its pending Lenden payment.
	 *
	 * @param int      $order_id Order id.
	 * @param WC_Order $order    Order.
	 */
	public static function cancel_lenden_payment( $order_id, $order ) {
		if ( self::$syncing || self::ID !== $order->get_payment_method() ) {
			return;
		}
		$payment_id = (string) $order->get_meta( '_lenden_payment_id' );
		$gateway    = self::instance();
		if ( '' === $payment_id || ! $gateway || self::paid_by( $order, array( 'id' => $payment_id ) ) ) {
			return;
		}
		$result = $gateway->api()->cancel_payment( $payment_id );
		if ( is_wp_error( $result ) && 'not_pending' !== $result->get_error_code() ) {
			self::log( sprintf( 'Order %d: cancelling payment %s failed: %s', $order_id, $payment_id, $result->get_error_message() ), 'error' );
		}
	}

	/**
	 * Run $callback while holding a short lock for the order. Returns false when another request holds it.
	 *
	 * @param int      $order_id Order id.
	 * @param callable $callback Work.
	 * @return bool
	 */
	private static function with_lock( $order_id, callable $callback ) {
		global $wpdb;
		$name  = 'lenden_wc_lock_' . absint( $order_id );
		$now   = time();
		$token = wp_generate_uuid4() . '|' . $now;
		// One atomic statement straight on the table (no object cache): take the lock if it is free
		// or stale (older than 60 seconds, from a request that died), otherwise leave it alone.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off') ON DUPLICATE KEY UPDATE option_value = IF(CAST(SUBSTRING_INDEX(option_value, '|', -1) AS UNSIGNED) < %d, %s, option_value)",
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
	private static function provider_name( $slug ) {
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
		// A wallet Lenden adds later shows by its slug.
		return $names[ $slug ] ?? $slug;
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
	 * Write to the WooCommerce log: warnings and errors always, the rest when the debug log is on.
	 *
	 * @param string $message Message.
	 * @param string $level   Level.
	 */
	public static function log( $message, $level = 'info' ) {
		$gateway = self::instance();
		if ( 'info' !== $level || ( $gateway && 'yes' === $gateway->get_option( 'debug' ) ) ) {
			wc_get_logger()->log( $level, $message, array( 'source' => 'lenden' ) );
		}
	}
}
