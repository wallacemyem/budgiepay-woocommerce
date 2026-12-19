<?php
/**
 * Unit tests that run without WordPress: `php tests/run.php`.
 * WooCommerce classes and functions are replaced by small stand-ins.
 */

define( 'ABSPATH', __DIR__ );
define( 'BUDGIEPAY_VERSION', 'test' );

// The API: null means unreachable, otherwise the payment it returns.
$GLOBALS['fake_api'] = null;
class WP_Error { public function get_error_message() { return 'unreachable'; } }
function is_wp_error( $r ) { return $r instanceof WP_Error; }
function wp_json_encode( $v ) { return json_encode( $v ); }
function wp_remote_request( $url, $args ) {
	return null === $GLOBALS['fake_api'] ? new WP_Error() : array( 'code' => 200, 'body' => json_encode( $GLOBALS['fake_api'] ) );
}
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }

$failures = 0;
function check( $ok, $what ) {
	global $failures;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $what . "\n";
	if ( ! $ok ) {
		$failures++;
	}
}

function __( $s ) { return $s; }
function wc_get_logger() {
	return new class() { public function warning( $m, $c = array() ) {} };
}
class WC_Payment_Gateway {
	public $settings = array();
	public function get_option( $k ) { return isset( $this->settings[ $k ] ) ? $this->settings[ $k ] : ''; }
}
class WC_Order {
	public $status;
	public $meta  = array();
	public $notes = array();
	public $completed = 0;
	public function __construct( $status, $payment_id ) {
		$this->status = $status;
		$this->meta['_budgiepay_payment_id'] = $payment_id;
	}
	public function get_id() { return 7; }
	public function get_meta( $k ) { return isset( $this->meta[ $k ] ) ? $this->meta[ $k ] : ''; }
	public function update_meta_data( $k, $v ) { $this->meta[ $k ] = $v; }
	public function needs_payment() { return in_array( $this->status, array( 'pending', 'failed' ), true ); }
	public function has_status( $s ) { return in_array( $this->status, (array) $s, true ); }
	public function update_status( $s, $note = '' ) { $this->status = $s; $this->notes[] = $note; }
	public function add_order_note( $n ) { $this->notes[] = $n; }
	public function payment_complete( $id ) { $this->status = 'processing'; $this->completed++; }
	public function save() {}
}

require __DIR__ . '/../includes/class-budgiepay-api.php';
require __DIR__ . '/../includes/class-wc-gateway-budgiepay.php';

$gw = ( new ReflectionClass( 'WC_Gateway_BudgiePay' ) )->newInstanceWithoutConstructor();
$p  = function ( $status ) {
	return array( 'id' => 'pi_1', 'status' => $status, 'amount_received' => '25000000', 'decimals' => 6, 'symbol' => 'USDT' );
};

// Forward only.
$o = new WC_Order( 'pending', 'pi_1' );
$gw->apply_payment( $o, $p( 'paid' ) );
check( 'processing' === $o->status && 1 === $o->completed, 'paid completes a pending order' );
foreach ( array( 'underpaid', 'expired', 'confirming', 'canceled' ) as $late ) {
	$gw->apply_payment( $o, $p( $late ) );
	check( 'processing' === $o->status, "a late \"$late\" event leaves a paid order alone" );
}
check( 'paid' === $o->get_meta( '_budgiepay_status' ), 'the stored payment status does not move back either' );
$gw->apply_payment( $o, $p( 'paid' ) );
check( 1 === $o->completed, 'a repeated paid event does not complete the order twice' );

$o = new WC_Order( 'pending', 'pi_1' );
$gw->apply_payment( $o, $p( 'underpaid' ) );
check( 'on-hold' === $o->status, 'underpaid puts an unpaid order on hold' );
$gw->apply_payment( $o, $p( 'overpaid' ) );
check( 'processing' === $o->status, 'a final payment still completes an order on hold' );

$o = new WC_Order( 'pending', 'pi_1' );
$gw->apply_payment( $o, array( 'livemode' => false ) + $p( 'paid' ) );
check( 'processing' === $o->status && in_array( 'Demo payment: no real money was received. Do not ship this order.', $o->notes, true ), 'a demo payment completes the order with a demo note' );
$o = new WC_Order( 'pending', 'pi_1' );
$gw->apply_payment( $o, array( 'livemode' => true ) + $p( 'paid' ) );
check( 1 === count( $o->notes ), 'a live payment gets no demo note' );

$o = new WC_Order( 'pending', 'pi_1' );
$gw->apply_payment( $o, $p( 'expired' ) );
check( 'cancelled' === $o->status, 'expired cancels an unpaid order' );

$o = new WC_Order( 'pending', 'pi_other' );
$gw->apply_payment( $o, $p( 'paid' ) );
check( 'pending' === $o->status, 'an event for another payment is ignored' );

// Webhooks act on the payment's current state from the API, not the event.
$GLOBALS['fake_api'] = $p( 'paid' );
$o = new WC_Order( 'pending', 'pi_1' );
$gw->process_webhook( $o, $p( 'underpaid' ) );
check( 'processing' === $o->status, 'a stale event is overruled by the current state' );
$GLOBALS['fake_api'] = null;
$o = new WC_Order( 'pending', 'pi_1' );
$gw->process_webhook( $o, $p( 'paid' ) );
check( 'processing' === $o->status, 'without the API, the event is applied' );

// Signatures, including secret rotation.
$body = '{"id":"evt_1","type":"payment.paid"}';
$sig  = 't=1700000000,v1=efa51d9ca3a76699a91b6338ee3c81b938c6da8aea8f4080480d00aedf20efab';
$ok   = function ( $header, $secret ) use ( $body ) {
	try {
		BudgiePay_Api::verify_webhook( $body, $header, $secret, 300, 1700000100 );
		return true;
	} catch ( Exception $e ) {
		return false;
	}
};
check( $ok( $sig, 'whsec_test' ), 'a valid signature passes' );
check( ! $ok( $sig, 'wrong' ), 'a wrong secret fails' );
check( $ok( $sig, array( 'whsec_new', 'whsec_test' ) ), 'either secret passes while rotating' );
check( ! $ok( $sig, array() ), 'no secret fails' );
check( $ok( 't=1700000000,v1=' . str_repeat( '0', 64 ) . ',' . substr( $sig, 13 ), 'whsec_test' ), 'any of several v1 signatures may match' );
check( ! $ok( 't=1700000000,v1=' . str_repeat( '0', 64 ), 'whsec_test' ), 'a forged v1 fails' );

echo $failures ? "\n$failures failed\n" : "\nall passed\n";
exit( $failures ? 1 : 0 );
