<?php
/**
 * Verify order parity using native WooCommerce in-memory CRUD objects.
 */

use SabbirTechLabs\TradeMatrix\Infrastructure\Checkout\OrderParity;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || getenv( 'TRADEMATRIX_INTEGRATION' ) !== '1'
	|| 'local' !== wp_get_environment_type()
	|| ! in_array( DB_NAME, [ 'tmx_current', 'tmx_minimum' ], true ) ) {
	throw new RuntimeException( 'Use a verified isolated CLI lane.' );
}

$cart = new WC_Cart();
$cart->set_cart_contents( [
	'a' => [ 'product_id' => 15, 'variation_id' => 0, 'quantity' => 1, 'line_subtotal' => '12', 'line_total' => '11', 'line_tax_data' => [ 'total' => [], 'subtotal' => [] ] ],
	'b' => [ 'product_id' => 16, 'variation_id' => 17, 'quantity' => 1, 'line_subtotal' => '18', 'line_total' => '8', 'line_tax_data' => [ 'total' => [], 'subtotal' => [] ] ],
] );
$cart->set_totals( [ 'total' => '25.00', 'discount_total' => '11.00', 'shipping_total' => '4.00', 'fee_total' => '2.00' ] );
$cart->set_applied_coupons( [ 'synthetic-parity' ] );
$cart->set_coupon_discount_totals( [ 'synthetic-parity' => '11.00' ] );
$fee = $cart->fees_api()->add_fee( [ 'name' => 'Synthetic fee', 'amount' => '2.00' ] );
$fee->total = '2.00';
$fee->tax_data = [];
$rate = new WC_Shipping_Rate( 'flat_rate:2', 'Synthetic shipping', '4.00', [], 'flat_rate', 2 );
$parity = new OrderParity();
$reviewed = $parity->fromCart( $cart, 'USD', 2, [ $rate ] );

$order = new WC_Order();
$order->set_currency( 'USD' );
$order->set_prices_include_tax( wc_prices_include_tax() );
$order->set_total( '25.00' );
$order->set_discount_total( '11.00' );
$order->set_shipping_total( '4.00' );
$coupon = new WC_Order_Item_Coupon();
$coupon->set_props( [ 'code' => 'synthetic-parity', 'discount' => '11.00', 'discount_tax' => '0.00' ] );
$order->add_item( $coupon );
$feeItem = new WC_Order_Item_Fee();
$feeItem->set_props( [ 'name' => 'Synthetic fee', 'total' => '2.00', 'taxes' => [ 'total' => [] ] ] );
$order->add_item( $feeItem );
$shipping = new WC_Order_Item_Shipping();
$shipping->set_props( [ 'method_id' => 'flat_rate', 'instance_id' => 2, 'total' => '4.00', 'taxes' => [ 'total' => [] ] ] );
$order->add_item( $shipping );
$items = [];
foreach ( array_reverse( $cart->get_cart_contents() ) as $line ) {
	$item = new WC_Order_Item_Product();
	$item->set_props( [
		'product_id' => $line['product_id'], 'variation_id' => $line['variation_id'], 'quantity' => 1,
		'subtotal' => $line['line_subtotal'], 'total' => $line['line_total'],
	] );
	$order->add_item( $item );
	$items[] = $item;
}
$parity->assertMatches( $order, $reviewed, 2 );
$reject = static function () use ( $parity, $order, $reviewed ): void {
	try {
		$parity->assertMatches( $order, $reviewed, 2 );
	} catch ( UnexpectedValueException $expected ) {
		return;
	}
	throw new RuntimeException( 'Changed native order materials were accepted.' );
};
foreach ( [
	[ $shipping, 'set_instance_id', 3, 2 ],
	[ $feeItem, 'set_total', '3.00', '2.00' ],
	[ $coupon, 'set_discount', '10.00', '11.00' ],
] as [ $item, $setter, $changed, $original ] ) {
	$item->$setter( $changed );
	$reject();
	$item->$setter( $original );
}

$items[0]->set_total( '9.00' );
$items[1]->set_total( '10.00' );
$reject();
echo "Native order parity accepted reordered items and rejected offsetting line changes, changed shipping identity, fees and coupons with unchanged payable.\n";
