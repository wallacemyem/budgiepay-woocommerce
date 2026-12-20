<?php
/**
 * Plugin Name:       BudgiePay for WooCommerce
 * Plugin URI:        https://budgiepay.online/developers
 * Description:       Accept USDT and USDC on TRON, BNB Smart Chain, Polygon and more. Orders are marked paid only once the transfer is final on-chain.
 * Version:           0.3.1
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            BudgiePay
 * Author URI:        https://budgiepay.online
 * License:           MIT
 * Text Domain:       budgiepay
 * WC requires at least: 7.6
 * WC tested up to:   11.3
 * Requires Plugins:  woocommerce
 */

defined( 'ABSPATH' ) || exit;

define( 'BUDGIEPAY_VERSION', '0.3.1' );
define( 'BUDGIEPAY_FILE', __FILE__ );
define( 'BUDGIEPAY_DIR', plugin_dir_path( __FILE__ ) );
define( 'BUDGIEPAY_URL', plugin_dir_url( __FILE__ ) );

require_once BUDGIEPAY_DIR . 'includes/class-budgiepay-api.php';

// Declare compatibility with WooCommerce order storage and the block checkout.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', BUDGIEPAY_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', BUDGIEPAY_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			return;
		}
		require_once BUDGIEPAY_DIR . 'includes/class-wc-gateway-budgiepay.php';
		add_filter(
			'woocommerce_payment_gateways',
			function ( $gateways ) {
				$gateways[] = 'WC_Gateway_BudgiePay';
				return $gateways;
			}
		);
	}
);

add_action(
	'woocommerce_blocks_loaded',
	function () {
		if ( ! class_exists( \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class ) ) {
			return;
		}
		require_once BUDGIEPAY_DIR . 'includes/class-budgiepay-blocks.php';
		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			function ( $registry ) {
				$registry->register( new BudgiePay_Blocks() );
			}
		);
	}
);

// Webhook and order-status endpoints.
add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'budgiepay/v1',
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => 'budgiepay_handle_webhook',
				'permission_callback' => '__return_true', // The signature is the check.
			)
		);
		register_rest_route(
			'budgiepay/v1',
			'/order-status',
			array(
				'methods'             => 'GET',
				'callback'            => 'budgiepay_order_status',
				'permission_callback' => '__return_true', // Needs the order key, like the thank-you page.
			)
		);
	}
);

/** @return WC_Gateway_BudgiePay|null */
function budgiepay_gateway() {
	if ( ! function_exists( 'WC' ) ) {
		return null;
	}
	$gateways = WC()->payment_gateways()->payment_gateways();
	return isset( $gateways['budgiepay'] ) ? $gateways['budgiepay'] : null;
}

function budgiepay_handle_webhook( WP_REST_Request $request ) {
	$gateway = budgiepay_gateway();
	if ( ! $gateway || '' === $gateway->get_option( 'webhook_secret' ) ) {
		return new WP_REST_Response( array( 'error' => 'not configured' ), 500 );
	}
	// Several secrets, comma-separated, while rotating: "new,old".
	$secrets = array_values( array_filter( array_map( 'trim', explode( ',', (string) $gateway->get_option( 'webhook_secret' ) ) ), 'strlen' ) );
	try {
		$event = BudgiePay_Api::verify_webhook(
			$request->get_body(),
			$request->get_header( 'budgie_signature' ),
			$secrets
		);
	} catch ( Exception $e ) {
		return new WP_REST_Response( array( 'error' => $e->getMessage() ), 400 );
	}
	if ( 0 === strpos( (string) $event['type'], 'payment.' ) && ! empty( $event['data']['id'] ) ) {
		$order = $gateway->find_order( $event['data']['id'] );
		if ( $order ) {
			// Answer at once and update the order in the background: marking an
			// order paid sends emails and runs other plugins, which can be slow
			// enough on shared hosting to time out and cause a redelivery.
			// Only what the fallback needs: Action Scheduler limits the size of its arguments.
			$keep = array_intersect_key( $event['data'], array_flip( array( 'id', 'status', 'amount_received', 'decimals', 'symbol' ) ) );
			$args = array( 'order_id' => $order->get_id(), 'payment' => $keep );
			if ( function_exists( 'as_enqueue_async_action' ) ) {
				as_enqueue_async_action( 'budgiepay_process_webhook', $args, 'budgiepay' );
			} else {
				budgiepay_process_webhook( $args['order_id'], $args['payment'] );
			}
		}
	}
	// BudgiePay counts a delivery only with a JSON reply.
	return new WP_REST_Response( array( 'received' => true ), 200 );
}

/** Background half of the webhook (Action Scheduler, bundled with WooCommerce). */
function budgiepay_process_webhook( $order_id, $payment ) {
	$gateway = budgiepay_gateway();
	$order   = wc_get_order( absint( $order_id ) );
	if ( $gateway && $order && is_array( $payment ) ) {
		$gateway->process_webhook( $order, $payment );
	}
}
add_action( 'budgiepay_process_webhook', 'budgiepay_process_webhook', 10, 2 );

function budgiepay_order_status( WP_REST_Request $request ) {
	$order = wc_get_order( absint( $request->get_param( 'order_id' ) ) );
	if ( ! $order || ! hash_equals( $order->get_order_key(), (string) $request->get_param( 'key' ) ) ) {
		return new WP_REST_Response( array( 'error' => 'not found' ), 404 );
	}
	$gateway = budgiepay_gateway();
	if ( $gateway && $order->needs_payment() ) {
		$gateway->sync_order( $order );
	}
	return new WP_REST_Response(
		array(
			'paid'           => ! $order->needs_payment() && ! $order->has_status( array( 'cancelled', 'failed' ) ),
			'status'         => $order->get_status(),
			'payment_status' => $order->get_meta( '_budgiepay_status' ),
		),
		200
	);
}

// Shortcode for sites without WooCommerce: a button to a payment link made in the dashboard.
// [budgiepay_button link="https://budgiepay.online/l/…" label="Pay with USDT"]
add_shortcode(
	'budgiepay_button',
	function ( $atts ) {
		$atts = shortcode_atts(
			array(
				'link'  => '',
				'label' => __( 'Pay with stablecoins', 'budgiepay' ),
			),
			$atts,
			'budgiepay_button'
		);
		$host = wp_parse_url( $atts['link'], PHP_URL_HOST );
		if ( 'budgiepay.online' !== $host ) {
			return '';
		}
		return sprintf(
			'<a class="wp-element-button budgiepay-button" href="%s" target="_blank" rel="noopener">%s</a>',
			esc_url( $atts['link'] ),
			esc_html( $atts['label'] )
		);
	}
);

add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	function ( $links ) {
		array_unshift(
			$links,
			'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=budgiepay' ) ) . '">' . esc_html__( 'Settings', 'budgiepay' ) . '</a>'
		);
		return $links;
	}
);
