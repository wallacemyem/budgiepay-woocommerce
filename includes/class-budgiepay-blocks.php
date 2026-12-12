<?php
/**
 * BudgiePay in the WooCommerce block checkout.
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class BudgiePay_Blocks extends AbstractPaymentMethodType {
	protected $name = 'budgiepay';

	public function initialize() {
		$this->settings = get_option( 'woocommerce_budgiepay_settings', array() );
	}

	public function is_active() {
		$gateway = budgiepay_gateway();
		return $gateway && $gateway->is_available();
	}

	public function get_payment_method_script_handles() {
		wp_register_script(
			'budgiepay-blocks',
			BUDGIEPAY_URL . 'assets/checkout-blocks.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			BUDGIEPAY_VERSION,
			true
		);
		return array( 'budgiepay-blocks' );
	}

	public function get_payment_method_data() {
		$gateway = budgiepay_gateway();
		$assets  = array();
		if ( $gateway ) {
			foreach ( $gateway->offered_assets() as $value => $label ) {
				$assets[] = array(
					'value' => $value,
					'label' => $label,
				);
			}
		}
		return array(
			'title'       => $this->get_setting( 'title' ),
			'description' => $this->get_setting( 'description' ),
			'assets'      => $assets,
			'supports'    => array( 'products' ),
		);
	}
}
