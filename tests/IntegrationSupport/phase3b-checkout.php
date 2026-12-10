<?php
/**
 * Exercise native checkout callbacks with a priced synthetic wholesale cart.
 *
 * Usage: wp --user=<synthetic member> eval-file phase3b-checkout.php <sku> <quantity> <expected unit price>
 */

use SabbirTechLabs\TradeMatrix\Infrastructure\Cart\CartPricing;

$disabledPreview = ( $args[3] ?? '' ) === 'test-disabled-preview';
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || getenv( 'TRADEMATRIX_INTEGRATION' ) !== '1'
	|| CartPricing::previewEnabled() === $disabledPreview || ! in_array( DB_NAME, [ 'tmx_current', 'tmx_minimum' ], true )
	|| ! in_array( home_url(), [ 'http://127.0.0.1:18781', 'http://127.0.0.1:18782' ], true )
	|| ! has_filter( 'pre_wp_mail' ) || ! has_filter( 'pre_http_request' ) ) {
	throw new RuntimeException( 'Use a guarded TradeMatrix integration lane.' );
}

class TradeMatrix_Checkout_Fixture_Session extends WC_Session_Handler {
	public function init() {
		$this->_customer_id = (string) get_current_user_id();
	}
	public function save_data( $old_session_key = '' ) {}
	public function destroy_session() {}
	public function set_customer_session_cookie( $set ) {}
}

$check = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
};

$sku = $args[0] ?? '';
$quantity = $args[1] ?? '';
$expected = $args[2] ?? '';
$draft = ( $args[3] ?? '' ) === 'test-draft';
$id = wc_get_product_id_by_sku( $sku );
$product = wc_get_product( $id );
$check( get_current_user_id() > 0 && $product instanceof WC_Product_Simple && $product->is_virtual()
	&& preg_match( '/\A[1-9][0-9]{0,3}\z/', $quantity ) && preg_match( '/\A[0-9]+(?:\.[0-9]{1,3})?\z/', $expected ),
	'Missing isolated synthetic checkout prerequisites.' );

add_filter( 'woocommerce_session_handler', static fn () => TradeMatrix_Checkout_Fixture_Session::class );
add_filter( 'woocommerce_persistent_cart_enabled', '__return_false' );
wc_load_cart();
$key = WC()->cart->add_to_cart( $id, (int) $quantity );
$check( is_string( $key ) && [ 'cod' ] === array_keys( WC()->payment_gateways()->get_available_payment_gateways() ),
	'The test requires its synthetic product and isolated native COD configuration.' );
WC()->cart->calculate_totals();
$found = WC()->cart->get_cart_item( $key )['data']->get_price( 'edit' );
$native = wc_format_decimal( $product->get_price( 'edit' ), wc_get_price_decimals() );
$check( wc_format_decimal( $found, wc_get_price_decimals() ) === $expected
	&& ( $disabledPreview ? $native === $expected : $native !== $expected ),
	'The actual synthetic cart did not receive the expected unit price.' );
if ( $disabledPreview ) {
	// Represent the server-owned line marker retained on an affected pre-opt-out cart.
	$contents = WC()->cart->get_cart_contents();
	$contents[ $key ]['tmx_cart_preview_v1'] = '1';
	WC()->cart->set_cart_contents( $contents );
}

$orders = static fn () => wc_get_orders( [
	'limit'   => 1,
	'return'  => 'ids',
	'orderby' => 'ID',
	'order'   => 'DESC',
	'status'  => array_merge( array_keys( wc_get_order_statuses() ), [ 'wc-checkout-draft' ] ),
] );
$before = $orders();
$reached = [];
$unexpected = static function () use ( &$reached ): never {
	$reached[] = current_filter();
	throw new RuntimeException( 'The checkout verification stopped an unexpectedly reached order or payment boundary.' );
};
add_action( 'woocommerce_checkout_create_order', $unexpected, PHP_INT_MAX, 0 );
add_action( 'woocommerce_store_api_checkout_order_created', $unexpected, 0, 0 );
add_action( 'woocommerce_store_api_checkout_order_processed', $unexpected, 0, 0 );
add_action( 'woocommerce_rest_checkout_process_payment_with_context', $unexpected, 0, 0 );

$address = [
	'first_name' => 'Synthetic',
	'last_name'  => 'Checkout',
	'address_1'  => '100 Test St',
	'city'       => 'Los Angeles',
	'state'      => 'CA',
	'postcode'   => '90001',
	'country'    => 'US',
	'email'      => 'phase3b-checkout@example.test',
	'phone'      => '2025550123',
];
$payload = [ 'billing_address' => $address, 'payment_method' => 'cod' ];
$dispatch = static function ( string $route, array $body ): WP_REST_Response {
	$request = new WP_REST_Request( 'POST', $route );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
	$request->set_body( wp_json_encode( $body ) );
	return rest_do_request( $request );
};

$direct = $dispatch( '/wc/store/v1/checkout', $payload );
$check( 409 === $direct->get_status() && 'tmx_cart_checkout_unavailable' === ( $direct->get_data()['code'] ?? null )
	&& 'no-store' === ( $direct->get_headers()['Cache-Control'] ?? null ), 'Direct Store API checkout was not rejected by TradeMatrix.' );
$batch = $dispatch( '/wc/store/v1/batch', [ 'requests' => [ [
	'method'  => 'POST',
	'path'    => '/wc/store/v1/checkout',
	'headers' => [ 'Nonce' => wp_create_nonce( 'wc_store_api' ) ],
	'body'    => $payload,
] ] ] );
$child = $batch->get_data()['responses'][0] ?? [];
$check( 207 === $batch->get_status() && 409 === ( $child['status'] ?? null )
	&& 'tmx_cart_checkout_unavailable' === ( $child['body']['code'] ?? null ), 'Batched Store API checkout was not rejected by TradeMatrix.' );

$_POST = [
	'woocommerce-process-checkout-nonce' => wp_create_nonce( 'woocommerce-process_checkout' ),
	'payment_method' => 'cod',
	'terms'          => '1',
];
foreach ( $address as $field => $value ) {
	$_POST[ 'billing_' . $field ] = $value;
}
$_REQUEST = $_POST;
WC()->cart->cart_context = 'shortcode';
wc_clear_notices();
WC()->checkout()->process_checkout();
$notices = array_column( wc_get_notices( 'error' ), 'notice' );
$check( in_array( 'Checkout is temporarily unavailable for this cart. Please return to your cart.', $notices, true ),
	'Classic checkout did not report the scoped rejection.' );
$check( $before === $orders() && [] === $reached, 'A guarded checkout reached an order or payment boundary.' );

if ( $draft ) {
	// This owned synthetic artifact is retained. Existing orders are never edited by this probe.
	$order = new WC_Order();
	$order->set_customer_id( get_current_user_id() );
	$order->set_status( 'checkout-draft' );
	$order->set_created_via( 'tmx-cart-checkout-probe' );
	$order->set_address( $address, 'billing' );
	$order->add_product( $product, 1 );
	$order->calculate_totals();
	$check( $order->get_id() > 0 && $order->has_status( 'checkout-draft' ) && $order->needs_payment(), 'Could not establish a payable native draft fixture.' );

	$blockedDraft = $dispatch( '/wc/store/v1/checkout/' . $order->get_id(), $payload );
	$check( 400 === $blockedDraft->get_status() && 'invalid_order_update_status' === ( $blockedDraft->get_data()['code'] ?? null ),
		'Store API order payment did not reject the checkout draft.' );

	add_action( 'woocommerce_before_pay_action', $unexpected, 0, 0 );
	global $wp;
	$wp->query_vars['order-pay'] = $order->get_id();
	$_GET = [ 'key' => $order->get_order_key() ];
	$_POST = [ 'woocommerce_pay' => '1', 'woocommerce-pay-nonce' => wp_create_nonce( 'woocommerce-pay' ), 'payment_method' => 'cod' ];
	$_REQUEST = $_POST + $_GET;
	$buffer = ob_get_level();
	try {
		WC_Form_Handler::pay_action();
	} finally {
		while ( ob_get_level() > $buffer ) {
			ob_end_clean();
		}
		unset( $wp->query_vars['order-pay'] );
		$_GET = $_POST = $_REQUEST = [];
	}
	$after = wc_get_order( $order->get_id() );
	$check( $after instanceof WC_Order && 'checkout-draft' === $after->get_status() && $after->get_total() === $order->get_total() && [] === $reached,
		'Pay-order verification changed the draft or reached a payment action.' );
	echo 'Existing-order Classic and Store API denied owned synthetic checkout draft ' . $order->get_id() . ".\n";
	$before = $orders();
}

// Rehydrate using only Woo's shareable cart keys, with no original session or login.
$selectedCart = WC()->session->get( 'cart' );
$couponKeys = WC()->session->get( 'applied_coupons' );
$check( is_array( $selectedCart ) && isset( $selectedCart[ $key ] ), 'Native cart serialization lost the affected line.' );
wp_set_current_user( 0 );
WC()->session = new TradeMatrix_Checkout_Fixture_Session();
WC()->session->init();
WC()->session->set( 'cart', $selectedCart );
WC()->session->set( 'applied_coupons', $couponKeys );
WC()->customer = new WC_Customer( 0, true );
( new WC_Cart_Session( WC()->cart ) )->get_cart_from_session();
$copiedProduct = WC()->cart->get_cart_item( $key )['data'] ?? null;
$check( $copiedProduct instanceof WC_Product && $copiedProduct->get_price( 'edit' ) === $product->get_price( 'edit' ),
	'The copied cart preserved the prior shopper price.' );
$copied = $dispatch( '/wc/store/v1/checkout', $payload );
$check( 409 === $copied->get_status() && 'tmx_cart_checkout_unavailable' === ( $copied->get_data()['code'] ?? null ),
	'The copied cart lost its checkout restriction.' );
$check( $before === $orders() && [] === $reached, 'A guarded checkout reached an order or payment boundary.' );
echo "Native Classic, direct and batched Store API, and a rehydrated cart copy were blocked before order creation or payment.\n";
