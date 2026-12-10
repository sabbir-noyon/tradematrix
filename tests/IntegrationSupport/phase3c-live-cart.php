<?php
/**
 * Exercise an actual WooCommerce cart across sibling tiers and catalog changes.
 */

use SabbirTechLabs\TradeMatrix\Application\Rules\RuleService;
use SabbirTechLabs\TradeMatrix\Application\Rules\SettingsService;
use SabbirTechLabs\TradeMatrix\Application\Security\Authorization;
use SabbirTechLabs\TradeMatrix\Application\Security\GroupService;
use SabbirTechLabs\TradeMatrix\Infrastructure\Cart\CartPricing;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || getenv( 'TRADEMATRIX_INTEGRATION' ) !== '1'
	|| getenv( 'TRADEMATRIX_PHASE3C_LIVE_CART' ) !== '1' || ! CartPricing::previewEnabled()
	|| ! in_array( [ DB_NAME, home_url() ], [
		[ 'tmx_current', 'http://127.0.0.1:18781' ],
		[ 'tmx_minimum', 'http://127.0.0.1:18782' ],
	], true ) ) {
	throw new RuntimeException( 'Use an explicitly enabled isolated preview lane.' );
}

final class TradeMatrix_Live_Cart_Session extends WC_Session_Handler {
	public function init() {
		$this->_customer_id = (string) get_current_user_id();
	}

	public function save_data( $old_session_key = '' ) {}
	public function destroy_session() {}
	public function set_customer_session_cookie( $set ) {}
}

$check = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};
$admin = get_user_by( 'login', 'lane_admin' );
$shopperId = (int) ( get_option( 'tmx_phase3b_test_fixture_v1', [] )['users']['standard'] ?? 0 );
$shopper = get_userdata( $shopperId );
$check( $admin instanceof WP_User && $shopper instanceof WP_User
	&& preg_match( '/\Aphase3b_standard_[a-f0-9]{8}\z/', $shopper->user_login ), 'Expected the owned synthetic shopper.' );
$actor = $admin->ID;
$groups = new GroupService();
$rules = new RuleService( Authorization::rules(...) );
$settings = new SettingsService( Authorization::settings(...) );
$initial = $settings->get( $actor );
$check( ! $initial['enabled_requested'] && ! $initial['observation_pending']
	&& [ 'currency' => 'USD', 'decimals' => 2 ] === $initial['current_binding']
	&& [] === $rules->snapshot()['rules'], 'Expected disabled USD/2 and no active rules.' );
$membership = $groups->get( $actor, $shopperId );
$check( 'none' === $membership['group'] && ! $membership['pending'], 'Expected a retired synthetic shopper.' );

$change = static function ( array $input ) use ( $settings, $actor ): void {
	$view = $settings->get( $actor );
	$settings->update( $actor, $view['epoch'], wp_generate_uuid4(), $view['revision'], $input );
};
$assign = static function ( string $group ) use ( $groups, $actor, $shopperId ): void {
	$view = $groups->get( $actor, $shopperId );
	$groups->assign( $actor, $shopperId, $view['epoch'], wp_generate_uuid4(), $view['token'], $group );
};

$suffix = 'phase3c-live-' . bin2hex( random_bytes( 5 ) );
$products = [];
$ruleIds = [];
$assigned = false;
$enabled = false;
$originalActor = get_current_user_id();
add_filter( 'woocommerce_persistent_cart_enabled', '__return_false' );
try {
	wp_set_current_user( $actor );
	$category = wp_insert_term( $suffix, 'product_cat', [ 'slug' => $suffix ] );
	$check( ! is_wp_error( $category ), 'Could not create the synthetic category.' );
	$categoryId = (int) $category['term_id'];

	$parent = new WC_Product_Variable();
	$parent->set_name( $suffix );
	$parent->set_sku( $suffix );
	$parent->set_status( 'publish' );
	$parent->set_category_ids( [ $categoryId ] );
	$attribute = new WC_Product_Attribute();
	$attribute->set_name( 'Finish' );
	$attribute->set_options( [ 'Matte', 'Gloss' ] );
	$attribute->set_variation( true );
	$parent->set_attributes( [ $attribute ] );
	$parent->save();
	$products[] = $parent;
	echo 'Owned parent ID ' . $parent->get_id() . ', category ID ' . $categoryId . PHP_EOL;

	$variations = [];
	foreach ( [ 'Matte' => '20.00', 'Gloss' => '30.00' ] as $finish => $price ) {
		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_sku( $suffix . '-' . strtolower( $finish ) );
		$variation->set_status( 'publish' );
		$variation->set_virtual( true );
		$variation->set_attributes( [ 'finish' => $finish ] );
		$variation->set_regular_price( $price );
		$variation->save();
		$products[] = $variation;
		$variations[ $finish ] = $variation;
		echo 'Owned variation ID ' . $variation->get_id() . PHP_EOL;
	}
	WC_Product_Variable::sync( $parent->get_id() );

	$assign( 'standard' );
	$assigned = true;
	if ( $initial['review_required'] ) {
		$change( [ 'acknowledge_binding' => $initial['current_binding'] ] );
	}
	foreach ( [
		[ 'product', $variations['Matte']->get_id(), 3, '25', 300 ],
		[ 'category', $categoryId, 4, '20', 200 ],
	] as [ $type, $id, $threshold, $percent, $priority ] ) {
		$view = $settings->get( $actor );
		$rule = $rules->create( $actor, $view['epoch'], wp_generate_uuid4(), [
			'label' => $suffix . '-' . $type,
			'status' => 'active',
			'priority' => $priority,
			'groups' => [ 'standard' ],
			'target' => [ 'type' => $type, 'ids' => [ (string) $id ] ],
			'mode' => 'tiered',
			'allow_zero' => false,
			'tiers' => [ [ 'min_qty' => $threshold, 'kind' => 'percent', 'value' => $percent ] ],
		] );
		$ruleIds[] = $rule['id'];
		echo 'Owned rule ID ' . $rule['id'] . PHP_EOL;
	}
	$change( [ 'enabled' => true ] );
	$enabled = true;

	wp_set_current_user( $shopperId );
	WC()->session = new TradeMatrix_Live_Cart_Session();
	WC()->session->init();
	WC()->customer = new WC_Customer( $shopperId );
	WC()->cart = new WC_Cart();
	$cart = WC()->cart;
	$keys = [];
	foreach ( [ [ 'Matte', 1 ], [ 'Matte', 2 ], [ 'Gloss', 1 ], [ 'Gloss', 2 ] ] as $index => [ $finish, $qty ] ) {
		$key = $cart->add_to_cart( $parent->get_id(), $qty, $variations[ $finish ]->get_id(),
			[ 'attribute_finish' => $finish ], [ 'tmx_test_line' => $suffix . '-' . $index ] );
		$check( is_string( $key ), 'Adding a sibling split line failed.' );
		$keys[] = $key;
	}
	$expect = static function ( array $expected, string $stage ) use ( $cart, $keys, $check ): void {
		$cart->calculate_totals();
		$lines = $cart->get_cart();
		$actual = array_map( static fn ( string $key ): string => wc_format_decimal( $lines[ $key ]['data']->get_price( 'edit' ), 2 ), $keys );
		$check( $actual === $expected, $stage . ' produced unexpected amounts: ' . wp_json_encode( $actual ) );
		echo $stage . ': ' . wp_json_encode( $actual ) . PHP_EOL;
	};
	$expect( [ '15.00', '15.00', '30.00', '30.00' ], 'Equal quantities, distinct thresholds' );
	$cart->set_quantity( $keys[3], 3, false );
	$expect( [ '15.00', '15.00', '24.00', '24.00' ], 'Gloss threshold reached' );
	$expect( [ '15.00', '15.00', '24.00', '24.00' ], 'Repeated recalculation' );

	$parent = wc_get_product_object( 'variable', $parent->get_id() );
	$parent->set_category_ids( [] );
	$parent->save();
	$expect( [ '15.00', '15.00', '30.00', '30.00' ], 'Parent category removed' );
	$parent = wc_get_product_object( 'variable', $parent->get_id() );
	$parent->set_category_ids( [ $categoryId ] );
	$parent->save();
	$check( [ $categoryId ] === wp_get_object_terms( $parent->get_id(), 'product_cat', [ 'fields' => 'ids' ] ), 'Native parent category restoration did not persist.' );
	$expect( [ '15.00', '15.00', '24.00', '24.00' ], 'Parent category restored' );

	$gloss = wc_get_product_object( 'variation', $variations['Gloss']->get_id() );
	$gloss->set_regular_price( '40.00' );
	$gloss->save();
	$expect( [ '15.00', '15.00', '32.00', '32.00' ], 'Native regular price changed' );
	$starts = time() + 4;
	$ends = $starts + 4;
	$gloss->set_sale_price( '15.00' );
	$gloss->set_date_on_sale_from( $starts );
	$gloss->set_date_on_sale_to( $ends );
	$gloss->save();
	$expect( [ '15.00', '15.00', '32.00', '32.00' ], 'Sale scheduled but inactive' );

	while ( time() < $starts ) {
		usleep( 100000 );
	}
	do_action( 'wc_product_start_scheduled_sale', $gloss->get_id() );
	$expect( [ '15.00', '15.00', '12.00', '12.00' ], 'Native scheduled sale active' );
	$check( '15.00' === wc_format_decimal( wc_get_product_object( 'variation', $gloss->get_id() )->get_price( 'edit' ), 2 ), 'Cart changed the active sale price in catalog storage.' );

	while ( time() <= $ends ) {
		usleep( 100000 );
	}
	do_action( 'wc_product_end_scheduled_sale', $gloss->get_id() );
	$expect( [ '15.00', '15.00', '32.00', '32.00' ], 'Native scheduled sale expired' );

	$matteRule = $rules->get( $actor, $ruleIds[0] );
	$rules->disable( $actor, $matteRule['epoch'], wp_generate_uuid4(), $ruleIds[0], $matteRule['rule']['version'] );
	$expect( [ '20.00', '20.00', '32.00', '32.00' ], 'Exact sibling rule disabled' );
	$matteRule = $rules->get( $actor, $ruleIds[0] );
	$rules->archive( $actor, $matteRule['epoch'], wp_generate_uuid4(), $ruleIds[0], $matteRule['rule']['version'] );
	$expect( [ '20.00', '20.00', '32.00', '32.00' ], 'Exact sibling rule archived' );
	$change( [ 'enabled' => false ] );
	$enabled = false;
	$expect( [ '20.00', '20.00', '40.00', '40.00' ], 'Engine disabled' );
} finally {
	wp_set_current_user( $actor );
	if ( $enabled ) {
		$change( [ 'enabled' => false ] );
	}
	foreach ( $ruleIds as $id ) {
		$view = $rules->get( $actor, $id );
		if ( 'archived' !== $view['rule']['body']['status'] ) {
			$rules->archive( $actor, $view['epoch'], wp_generate_uuid4(), $id, $view['rule']['version'] );
		}
	}
	if ( $assigned ) {
		$assign( 'none' );
	}
	foreach ( array_reverse( $products ) as $product ) {
		$product->set_status( $product instanceof WC_Product_Variation ? 'private' : 'draft' );
		$product->save();
	}
	wp_set_current_user( $originalActor );
	remove_filter( 'woocommerce_persistent_cart_enabled', '__return_false' );
}
echo "Live-cart prerequisite probe passed. Owned rules and products retired.\n";
