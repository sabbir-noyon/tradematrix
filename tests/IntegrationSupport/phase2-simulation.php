<?php

use SabbirTechLabs\TradeMatrix\Application\Rules\RuleService;
use SabbirTechLabs\TradeMatrix\Application\Rules\SettingsService;
use SabbirTechLabs\TradeMatrix\Application\Security\Authorization;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || getenv( 'TRADEMATRIX_INTEGRATION' ) !== '1'
	|| wp_get_environment_type() !== 'local' || ! in_array( DB_NAME, [ 'tmx_current', 'tmx_minimum' ], true )
	|| ! in_array( home_url(), [ 'http://127.0.0.1:18781', 'http://127.0.0.1:18782' ], true ) ) {
	throw new RuntimeException( 'Use an approved isolated integration lane.' );
}

$assert = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
};
$admin = get_user_by( 'login', 'lane_admin' );
$customer = get_user_by( 'login', 'phase0b_customer' );
$manager = get_user_by( 'login', 'phase0b_shop_manager' );
$productId = wc_get_product_id_by_sku( 'p0b-simple' );
$variationId = wc_get_product_id_by_sku( 'p0b-blue' );
$parentId = wc_get_product( $variationId )->get_parent_id();
$assert( $admin && $customer && $manager && $productId && $parentId, 'Missing Phase 0B synthetic fixtures.' );
$service = new RuleService( Authorization::rules(...) );
$before = $service->snapshot();
$roles = get_userdata( $customer->ID )->roles;
$price = wc_get_product( $productId )->get_price( 'edit' );
$session = WC()->session;
$cart = WC()->cart;

$request = static function ( int $actor, array $body ): WP_REST_Response {
	wp_set_current_user( $actor );
	$request = new WP_REST_Request( 'POST', '/tradematrix/v1/simulate' );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body( wp_json_encode( $body ) );
	return rest_do_request( $request );
};
$input = [ 'product_id' => (string) $productId, 'qty' => 2, 'mode' => 'catalog', 'group' => 'standard' ];
foreach ( [ 0, $customer->ID, $manager->ID ] as $actor ) {
	$assert( in_array( $request( $actor, $input )->get_status(), [ 401, 403 ], true ), 'Unauthorized simulation accepted.' );
}
$catalog = $request( $admin->ID, $input );
$assert( $catalog->get_status() === 200 && $catalog->get_data()['base_unit_price'] === '12.00', 'Incorrect canonical catalog simulation.' );
$assert( str_contains( $catalog->get_headers()['Cache-Control'] ?? '', 'no-store' ), 'Missing private cache boundary.' );
$fiction = $request( $admin->ID, array_replace( $input, [ 'mode' => 'fictional', 'fictional_base' => '99.01' ] ) );
$assert( $fiction->get_status() === 200 && $fiction->get_data()['base_unit_price'] === '99.01', 'Fictional simulation failed.' );
$variation = $request( $admin->ID, array_replace( $input, [ 'product_id' => (string) $parentId, 'variation_id' => (string) $variationId ] ) );
$assert( $variation->get_status() === 200 && $variation->get_data()['base_unit_price'] === '18.00', 'Native variation simulation failed.' );
foreach ( [ [ 'variation_id' => (string) $variationId ], [ 'qty' => 1.5 ], [ 'unexpected' => true ], [ 'fictional_base' => '0' ], [ 'group' => 'owner' ] ] as $extra ) {
	$assert( $request( $admin->ID, array_replace( $input, $extra ) )->get_status() === 400, 'Invalid input was accepted.' );
}
$specific = $input;
unset( $specific['group'] );
$specific['customer_id'] = (string) $customer->ID;
$assert( $request( $admin->ID, $specific )->get_status() === 200, 'Authorized customer simulation failed.' );
$specific['customer_id'] = (string) $admin->ID;
$assert( $request( $admin->ID, $specific )->get_status() === 403, 'Self/privileged simulation accepted.' );

$grant = static function ( array $caps, array $required, array $args, WP_User $user ) use ( $manager ): array {
	if ( $user->ID === $manager->ID ) {
		$caps['tmx_manage_rules'] = true;
	}
	return $caps;
};
add_filter( 'user_has_cap', $grant, 10, 4 );
try {
	$assert( $request( $manager->ID, $input )->get_status() === 200, 'Scoped shop manager preview failed.' );
	$specific['customer_id'] = (string) $customer->ID;
	$assert( $request( $manager->ID, $specific )->get_status() === 403, 'Rules-only manager accessed customer simulation.' );
} finally {
	remove_filter( 'user_has_cap', $grant, 10 );
}

$assert( $service->snapshot() === $before && get_userdata( $customer->ID )->roles === $roles
	&& wc_get_product( $productId )->get_price( 'edit' ) === $price && WC()->session === $session && WC()->cart === $cart,
	'Simulation changed pricing state, roles, or WooCommerce session/cart objects.' );

if ( getenv( 'TRADEMATRIX_SIMULATION_WRITE_FIXTURE' ) === '1' ) {
	$actor = $admin->ID;
	$settings = new SettingsService( Authorization::settings(...) );
	$initial = $settings->get( $actor );
	$assert( ! $initial['enabled_requested'] && ! $initial['review_required'], 'Expected ready and disabled test configuration.' );
	$rule = $service->create( $actor, $initial['epoch'], wp_generate_uuid4(), [
		'label' => 'Integration simulation fixture', 'status' => 'active', 'priority' => 32767,
		'groups' => 'all', 'target' => [ 'type' => 'product', 'ids' => [ (string) $productId ] ],
		'mode' => 'flat', 'allow_zero' => false,
		'tiers' => [ [ 'min_qty' => 1, 'kind' => 'percent', 'value' => '25' ] ],
	] );
	try {
		$state = $settings->get( $actor );
		$settings->update( $actor, $state['epoch'], wp_generate_uuid4(), $state['revision'], [ 'enabled' => true ] );
		$active = $service->snapshot();
		$simulation = $request( $actor, $input );
		$decision = $simulation->get_data();
		$assert( $simulation->get_status() === 200 && $decision['outcome'] === 'applied'
			&& $decision['winner']['rule_id'] === $rule['id'] && $decision['effective_unit_price'] === '9.00',
			'Persisted active rule did not reach the shared evaluator.' );
		$fictional = $request( $actor, array_replace( $input, [ 'mode' => 'fictional', 'fictional_base' => '20.00' ] ) );
		$assert( $fictional->get_status() === 200 && $fictional->get_data()['effective_unit_price'] === '15.00',
			'Fictional mode did not use the same evaluator.' );
		$assert( $service->snapshot() === $active && wc_get_product( $productId )->get_price( 'edit' ) === $price,
			'Enabled simulation modified persisted rule or native price.' );
		$drift = static fn (): string => 'EUR';
		add_filter( 'pre_option_woocommerce_currency', $drift );
		try {
			$unsafe = $request( $actor, $input );
			$assert( in_array( $unsafe->get_status(), [ 200, 409 ], true )
				&& ( $unsafe->get_status() === 409 || ( $unsafe->get_data()['outcome'] === 'rejected'
					&& $unsafe->get_data()['effective_unit_price'] === null ) ),
				'Changed store binding produced a valid wholesale price.' );
		} finally {
			remove_filter( 'pre_option_woocommerce_currency', $drift );
		}
	} finally {
		$state = $settings->get( $actor );
		if ( $state['enabled_requested'] ) {
			$settings->update( $actor, $state['epoch'], wp_generate_uuid4(), $state['revision'], [ 'enabled' => false ] );
		}
		$service->archive( $actor, $state['epoch'], wp_generate_uuid4(), $rule['id'], $rule['version'] );
	}
	echo "Enabled catalog and fictional decisions, binding drift rejection, and fixture retirement passed.\n";
}
echo "Simulation REST checks passed without changing rule snapshot, roles, native price or session/cart objects.\n";
