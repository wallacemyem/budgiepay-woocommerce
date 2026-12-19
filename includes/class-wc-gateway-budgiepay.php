<?php
/**
 * WooCommerce payment gateway for BudgiePay.
 */

defined( 'ABSPATH' ) || exit;

class WC_Gateway_BudgiePay extends WC_Payment_Gateway {

	const CORE_ASSETS = array( 'USDT:tron', 'USDT:bsc', 'USDC:polygon' );

	public function __construct() {
		$this->id                 = 'budgiepay';
		$this->method_title       = __( 'BudgiePay (USDT, USDC)', 'budgiepay' );
		$this->method_description = __( 'Accept USDT and USDC. An order is marked paid only once the transfer is final on its blockchain.', 'budgiepay' );
		$this->has_fields         = true;
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'thankyou_page' ) );
		add_action( 'woocommerce_view_order', array( $this, 'view_order_page' ), 5 );
	}

	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'        => array(
				'title'   => __( 'Enable', 'budgiepay' ),
				'type'    => 'checkbox',
				'label'   => __( 'Accept payments with BudgiePay', 'budgiepay' ),
				'default' => 'no',
			),
			'title'          => array(
				'title'   => __( 'Title', 'budgiepay' ),
				'type'    => 'text',
				'default' => __( 'Pay with USDT or USDC', 'budgiepay' ),
			),
			'description'    => array(
				'title'   => __( 'Description', 'budgiepay' ),
				'type'    => 'textarea',
				'default' => __( 'Choose a coin and network. After placing the order you get a payment page with the exact amount and a QR code.', 'budgiepay' ),
			),
			'api_key'        => array(
				'title'       => __( 'API key', 'budgiepay' ),
				'type'        => 'password',
				'description' => __( 'Create one in the BudgiePay dashboard under API keys & webhooks with the payments:read and payments:write scopes. To test your store without real money, use a Demo key (bk_test_): its payment page has buttons to mark the payment paid or expired.', 'budgiepay' ),
			),
			'webhook_secret' => array(
				'title'       => __( 'Webhook signing secret', 'budgiepay' ),
				'type'        => 'password',
				'description' => sprintf(
					/* translators: %s: webhook URL */
					__( 'In the dashboard, add a webhook endpoint with this URL and the payment events, then paste its signing secret here (while rotating, both secrets, comma-separated): %s', 'budgiepay' ),
					'<code>' . esc_html( rest_url( 'budgiepay/v1/webhook' ) ) . '</code>'
				),
			),
			'assets'         => array(
				'title'       => __( 'Coins and networks', 'budgiepay' ),
				'type'        => 'multiselect',
				'class'       => 'wc-enhanced-select',
				'options'     => $this->asset_options(),
				'default'     => self::CORE_ASSETS,
				'description' => __( 'Offered at checkout. Additional networks must also be turned on in your BudgiePay payment settings.', 'budgiepay' ),
			),
			'expires'        => array(
				'title'             => __( 'Payment window (minutes)', 'budgiepay' ),
				'type'              => 'number',
				'default'           => '60',
				'custom_attributes' => array(
					'min' => 15,
					'max' => 10080,
				),
			),
		);
	}

	/** @return array<string,string> "USDT:tron" => "USDT on tron" */
	private function asset_options() {
		$options = array();
		try {
			foreach ( BudgiePay_Api::enabled_assets() as $key => $a ) {
				$options[ $key ] = sprintf( '%s on %s', $a['symbol'], self::network_name( $a['network'] ) );
			}
		} catch ( Exception $e ) {
			foreach ( self::CORE_ASSETS as $key ) {
				list( $symbol, $network ) = explode( ':', $key );
				$options[ $key ]          = sprintf( '%s on %s', $symbol, self::network_name( $network ) );
			}
		}
		return $options;
	}

	public static function network_name( $network ) {
		$names = array(
			'tron'      => 'TRON',
			'bsc'       => 'BNB Smart Chain',
			'polygon'   => 'Polygon',
			'ethereum'  => 'Ethereum',
			'arbitrum'  => 'Arbitrum',
			'base'      => 'Base',
			'avalanche' => 'Avalanche',
		);
		return isset( $names[ $network ] ) ? $names[ $network ] : ucfirst( $network );
	}

	/** Coins offered at checkout, as "USDT:tron" => "USDT on TRON". */
	public function offered_assets() {
		$all      = $this->asset_options();
		$selected = (array) $this->get_option( 'assets', self::CORE_ASSETS );
		return array_intersect_key( $all, array_flip( $selected ) );
	}

	/**
	 * Stablecoins are charged 1:1, with no exchange rate, so prices must be in US dollars
	 * (or a USDT/USDC store currency). Filter `budgiepay_supported_currencies` to change.
	 */
	public function is_available() {
		if ( ! parent::is_available() || '' === $this->get_option( 'api_key' ) ) {
			return false;
		}
		$currencies = apply_filters( 'budgiepay_supported_currencies', array( 'USD', 'USDT', 'USDC' ) );
		return in_array( get_woocommerce_currency(), $currencies, true ) && ! empty( $this->offered_assets() );
	}

	public function payment_fields() {
		if ( $this->description ) {
			echo wpautop( wp_kses_post( $this->description ) );
		}
		$first = true;
		echo '<fieldset class="budgiepay-assets"><legend class="screen-reader-text">' . esc_html__( 'Coin and network', 'budgiepay' ) . '</legend>';
		foreach ( $this->offered_assets() as $key => $label ) {
			printf(
				'<label style="display:block;margin:.25em 0"><input type="radio" name="budgiepay_asset" value="%s" %s> %s</label>',
				esc_attr( $key ),
				checked( $first, true, false ),
				esc_html( $label )
			);
			$first = false;
		}
		echo '</fieldset>';
	}

	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce.
		$choice  = isset( $_POST['budgiepay_asset'] ) ? sanitize_text_field( wp_unslash( $_POST['budgiepay_asset'] ) ) : '';
		$offered = $this->offered_assets();
		if ( ! isset( $offered[ $choice ] ) ) {
			$choice = (string) key( $offered );
		}

		try {
			$assets = BudgiePay_Api::enabled_assets();
			if ( ! isset( $assets[ $choice ] ) ) {
				throw new Exception( __( 'That coin and network is not available right now.', 'budgiepay' ) );
			}
			$asset   = $assets[ $choice ];
			$amount  = BudgiePay_Api::to_base_units( wc_format_decimal( $order->get_total(), wc_get_price_decimals() ), (int) $asset['decimals'] );
			$api     = new BudgiePay_Api( $this->get_option( 'api_key' ) );
			$payment = $api->create_payment(
				array(
					'asset_id'           => $asset['id'],
					'amount'             => $amount,
					'reference'          => 'wc-' . $order->get_order_number() . '-' . $choice,
					/* translators: 1: order number, 2: site name */
					'description'        => sprintf( __( 'Order #%1$s at %2$s', 'budgiepay' ), $order->get_order_number(), get_bloginfo( 'name' ) ),
					'expires_in_minutes' => max( 15, min( 10080, (int) $this->get_option( 'expires', 60 ) ) ),
				),
				'wc-' . $order->get_id() . '-' . $order->get_order_key() . '-' . $choice
			);
		} catch ( Exception $e ) {
			wc_get_logger()->error( 'BudgiePay: ' . $e->getMessage(), array( 'source' => 'budgiepay' ) );
			wc_add_notice( __( 'We could not start the stablecoin payment. Please try again or choose another method.', 'budgiepay' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$order->update_meta_data( '_budgiepay_payment_id', $payment['id'] );
		$order->update_meta_data( '_budgiepay_checkout_url', BudgiePay_Api::checkout_url( $payment ) );
		$order->update_meta_data( '_budgiepay_asset', $choice );
		$order->update_meta_data( '_budgiepay_amount', BudgiePay_Api::from_base_units( $payment['amount'], (int) $payment['decimals'] ) . ' ' . $payment['symbol'] );
		$order->update_meta_data( '_budgiepay_status', $payment['status'] );
		$order->set_transaction_id( $payment['id'] );
		$order->update_status( 'pending', __( 'Waiting for the stablecoin payment.', 'budgiepay' ) );
		$order->save();
		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}

		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}

	/** Find the order for a BudgiePay payment id. */
	public function find_order( $payment_id ) {
		$orders = wc_get_orders(
			array(
				'limit'        => 1,
				'meta_key'     => '_budgiepay_payment_id', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'   => $payment_id, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_compare' => '=',
			)
		);
		return $orders ? $orders[0] : null;
	}

	/** Ask the API for the payment's state (used when webhooks are late or not set up). */
	public function sync_order( WC_Order $order ) {
		$id = $order->get_meta( '_budgiepay_payment_id' );
		if ( ! $id || get_transient( 'budgiepay_sync_' . $order->get_id() ) ) {
			return;
		}
		set_transient( 'budgiepay_sync_' . $order->get_id(), 1, 10 );
		try {
			$api = new BudgiePay_Api( $this->get_option( 'api_key' ) );
			$this->apply_payment( $order, $api->get_payment( $id ) );
		} catch ( Exception $e ) {
			wc_get_logger()->warning( 'BudgiePay sync: ' . $e->getMessage(), array( 'source' => 'budgiepay' ) );
		}
	}

	/**
	 * After a verified webhook: fetch the payment and apply its current state,
	 * so an older event arriving after a newer one changes nothing. If the API
	 * cannot be reached, the event's own copy is applied instead (still only
	 * moving the order forward).
	 */
	public function process_webhook( WC_Order $order, array $event_payment ) {
		$id = $order->get_meta( '_budgiepay_payment_id' );
		try {
			$api     = new BudgiePay_Api( $this->get_option( 'api_key' ) );
			$payment = $api->get_payment( $id );
		} catch ( Exception $e ) {
			wc_get_logger()->warning( 'BudgiePay webhook: could not fetch the payment, using the event: ' . $e->getMessage(), array( 'source' => 'budgiepay' ) );
			$payment = $event_payment;
		}
		$this->apply_payment( $order, $payment );
	}

	/** Paid and not waiting on anything: no later event may move it back. */
	public static function is_paid_order( WC_Order $order ) {
		return ! $order->needs_payment() && ! $order->has_status( array( 'on-hold', 'cancelled', 'failed' ) );
	}

	/** Move the order to match a payment's state. Safe to call repeatedly; only moves forward. */
	public function apply_payment( WC_Order $order, array $payment ) {
		if ( $order->get_meta( '_budgiepay_payment_id' ) !== $payment['id'] ) {
			return;
		}
		// A paid order never goes back to unpaid, on hold or cancelled.
		if ( self::is_paid_order( $order ) && ! BudgiePay_Api::is_final( $payment ) ) {
			return;
		}
		$status   = (string) $payment['status'];
		$previous = $order->get_meta( '_budgiepay_status' );
		if ( $previous === $status ) {
			return;
		}
		$order->update_meta_data( '_budgiepay_status', $status );
		$received = isset( $payment['amount_received'], $payment['decimals'] )
			? BudgiePay_Api::from_base_units( $payment['amount_received'], (int) $payment['decimals'] ) . ' ' . $payment['symbol']
			: '';

		if ( BudgiePay_Api::is_final( $payment ) ) {
			if ( $order->needs_payment() || $order->has_status( array( 'on-hold', 'cancelled', 'failed' ) ) ) {
				/* translators: %s: amount received */
				$order->add_order_note( sprintf( __( 'Stablecoin payment final on-chain. Received %s.', 'budgiepay' ), $received ) );
				if ( 'overpaid' === $status ) {
					$order->add_order_note( __( 'The customer paid more than the order total.', 'budgiepay' ) );
				}
				if ( isset( $payment['livemode'] ) && false === $payment['livemode'] ) {
					$order->add_order_note( __( 'Demo payment: no real money was received. Do not ship this order.', 'budgiepay' ) );
				}
				$order->payment_complete( $payment['id'] );
			}
		} elseif ( 'underpaid' === $status ) {
			/* translators: %s: amount received */
			$order->update_status( 'on-hold', sprintf( __( 'Underpaid: received %s before the payment expired. Contact the customer.', 'budgiepay' ), $received ) );
		} elseif ( in_array( $status, array( 'expired', 'canceled' ), true ) ) {
			if ( $order->needs_payment() ) {
				$order->update_status( 'cancelled', __( 'The stablecoin payment expired without being paid.', 'budgiepay' ) );
			}
		} elseif ( 'confirming' === $status ) {
			$order->add_order_note( __( 'A transfer arrived and is waiting to become final on-chain.', 'budgiepay' ) );
		}
		$order->save();
	}

	public function view_order_page( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order && $order->get_payment_method() === $this->id ) {
			$this->payment_box( $order );
		}
	}

	public function thankyou_page( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order ) {
			if ( $order->needs_payment() ) {
				$this->sync_order( $order );
			}
			$this->payment_box( $order );
		}
	}

	private function payment_box( WC_Order $order ) {
		$url = $order->get_meta( '_budgiepay_checkout_url' );
		if ( ! $url ) {
			return;
		}
		echo '<section class="budgiepay-box" style="margin:1.5em 0;padding:1.25em;border:1px solid rgba(0,0,0,.12);border-radius:12px">';
		if ( ! $order->needs_payment() && ! $order->has_status( array( 'cancelled', 'failed' ) ) ) {
			echo '<p><strong>' . esc_html__( 'Payment received.', 'budgiepay' ) . '</strong> ';
			printf( '<a href="%s" target="_blank" rel="noopener">%s</a></p>', esc_url( $url ), esc_html__( 'View the receipt', 'budgiepay' ) );
		} elseif ( $order->has_status( 'cancelled' ) ) {
			echo '<p>' . esc_html__( 'This payment expired. Place the order again to get a new payment page.', 'budgiepay' ) . '</p>';
		} elseif ( $order->has_status( 'on-hold' ) ) {
			echo '<p>' . esc_html__( 'We received less than the order total. The store will contact you.', 'budgiepay' ) . '</p>';
		} else {
			$asset = (string) $order->get_meta( '_budgiepay_asset' );
			$parts = explode( ':', $asset );
			$net   = isset( $parts[1] ) ? self::network_name( $parts[1] ) : '';
			/* translators: 1: amount and coin, 2: network */
			echo '<p>' . esc_html( sprintf( __( 'Pay %1$s on %2$s to complete your order.', 'budgiepay' ), $order->get_meta( '_budgiepay_amount' ), $net ) ) . '</p>';
			printf(
				'<p><a class="button wp-element-button" href="%s" target="_blank" rel="noopener">%s</a></p>',
				esc_url( $url ),
				esc_html__( 'Open the payment page', 'budgiepay' )
			);
			echo '<p class="budgiepay-status" aria-live="polite" style="opacity:.75">' . esc_html__( 'This page updates when the payment is final on-chain.', 'budgiepay' ) . '</p>';
			wp_enqueue_script( 'budgiepay-thankyou', BUDGIEPAY_URL . 'assets/thankyou.js', array(), BUDGIEPAY_VERSION, true );
			wp_localize_script(
				'budgiepay-thankyou',
				'budgiepayOrder',
				array(
					'url'        => esc_url_raw( add_query_arg( array( 'order_id' => $order->get_id(), 'key' => $order->get_order_key() ), rest_url( 'budgiepay/v1/order-status' ) ) ),
					'confirming' => __( 'Transfer seen. Waiting for it to become final…', 'budgiepay' ),
				)
			);
		}
		echo '</section>';
	}
}
