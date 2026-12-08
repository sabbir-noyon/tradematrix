<?php
/**
 * Independent WooCommerce totals checks for the isolated cart preview.
 *
 * Run through WP-CLI eval-file with <synthetic-shopper-login> <product-SKU>.
 * The fixture needs a native USD 12.00 simple product and a USD 9.00
 * wholesale unit decision at quantity three.
 * Optional precision-matrix mode requires TRADEMATRIX_TOTALS_BINDING_TRANSITIONS=1.
 */

use SabbirTechLabs\TradeMatrix\Infrastructure\Cart\CartPricing;
use SabbirTechLabs\TradeMatrix\Application\Rules\RuleService;
use SabbirTechLabs\TradeMatrix\Application\Rules\SettingsService;
use SabbirTechLabs\TradeMatrix\Application\Security\Authorization;
use SabbirTechLabs\TradeMatrix\Application\Security\Roles;
use SabbirTechLabs\TradeMatrix\Domain\RuleDefinition;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! CartPricing::previewEnabled()
	|| ! in_array( DB_NAME, [ 'tmx_current', 'tmx_minimum' ], true )
	|| ! in_array( home_url(), [ 'http://127.0.0.1:18781', 'http://127.0.0.1:18782' ], true ) ) {
	throw new RuntimeException( 'Run the totals probe in an approved loopback fixture lane.' );
}

$user = get_user_by( 'login', $args[0] ?? '' );
$id   = wc_get_product_id_by_sku( $args[1] ?? '' );
$mode = $args[2] ?? 'totals';
if ( ! in_array( $mode, [ 'totals', 'precision-matrix' ], true )
	|| ( 'precision-matrix' === $mode && '1' !== getenv( 'TRADEMATRIX_TOTALS_BINDING_TRANSITIONS' ) ) ) {
	throw new RuntimeException( 'Monetary setting transitions require an explicit isolated probe opt-in.' );
}
if ( ! $user || ! in_array( Roles::STANDARD, $user->roles, true ) || ! $id
	|| '12.00' !== wc_get_product( $id )->get_price( 'edit' )
	|| 'USD' !== get_woocommerce_currency() || 2 !== wc_get_price_decimals() ) {
	throw new RuntimeException( 'The Standard USD/2 totals fixture is unavailable.' );
}

$assert = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
};

wp_set_current_user( $user->ID );
$session = new WC_Session_Handler();
$session->init_session_cookie();
$assert( (string) $user->ID === (string) $session->get_customer_id(), 'Woo session owner mismatch.' );
// Run native session reads and cart calculations without registering shutdown persistence.
WC()->session  = $session;
WC()->customer = new WC_Customer( $user->ID );
WC()->cart     = new WC_Cart();
$cart          = WC()->cart;
$customer      = WC()->customer;
$address = static function ( string $state ) use ( $customer ): void {
	foreach ( [ 'billing', 'shipping' ] as $kind ) {
		$customer->{'set_' . $kind . '_country'}( 'US' );
		$customer->{'set_' . $kind . '_state'}( $state );
		$customer->{'set_' . $kind . '_postcode'}( 'CA' === $state ? '94105' : '10001' );
		$customer->{'set_' . $kind . '_city'}( 'CA' === $state ? 'San Francisco' : 'New York' );
	}
	$customer->set_calculated_shipping( true );
};
$address( 'CA' );
$session->set( 'cart', [] );
$session->set( 'cart_totals', null );
$session->set( 'applied_coupons', [] );
$session->set( 'tmx_cart_preview_v1', null );
$session->set( 'tmx_cart_quantity_unverified_v1', null );
$cart->get_cart();

$tax      = false;
$included = false;
$shipping = false;
$subtotal = false;
$sale     = false;
$rate     = 20.0;
$coupons  = [
	'tmx-totals-percent' => [ 'discount_type' => 'percent', 'amount' => '10' ],
	'tmx-totals-product' => [ 'discount_type' => 'fixed_product', 'amount' => '2.00', 'product_ids' => [ $id ] ],
	'tmx-totals-cart'    => [ 'discount_type' => 'fixed_cart', 'amount' => '5.25' ],
	'tmx-totals-zero'    => [ 'discount_type' => 'fixed_cart', 'amount' => '27.00' ],
	'tmx-totals-min'     => [ 'discount_type' => 'percent', 'amount' => '10', 'minimum_amount' => '30.00' ],
	'tmx-totals-max'     => [ 'discount_type' => 'percent', 'amount' => '10', 'maximum_amount' => '25.00' ],
	'tmx-totals-sale'    => [ 'discount_type' => 'percent', 'amount' => '10', 'exclude_sale_items' => true ],
	'tmx-totals-thousandth' => [ 'discount_type' => 'fixed_product', 'amount' => '0.001', 'product_ids' => [ $id ] ],
];
add_filter( 'pre_option_woocommerce_calc_taxes', static function () use ( &$tax ) { return $tax ? 'yes' : 'no'; } );
add_filter( 'pre_option_woocommerce_prices_include_tax', static function () use ( &$included ) { return $included ? 'yes' : 'no'; } );
add_filter( 'pre_option_woocommerce_tax_round_at_subtotal', static function () use ( &$subtotal ) { return $subtotal ? 'yes' : 'no'; } );
add_filter( 'pre_option_woocommerce_tax_based_on', static fn () => 'shipping' );
add_filter( 'pre_option_woocommerce_enable_coupons', static fn () => 'yes' );
add_filter( 'woocommerce_get_shop_coupon_data', static fn ( $default, $code ) => $coupons[ $code ] ?? $default, 10, 2 );
add_filter(
	'woocommerce_find_rates',
	static function ( $unused, $location ) use ( &$rate ): array {
		return [ 654321 => [ 'rate' => $rate, 'label' => 'Fixture tax', 'shipping' => 'no', 'compound' => 'no' ] ];
	},
	10,
	2
);
add_filter( 'woocommerce_product_is_on_sale', static function ( $original, $product ) use ( $id, &$sale ) {
	return $product->get_id() === $id && $sale ? true : $original;
}, 10, 2 );
add_filter( 'woocommerce_product_get_virtual', static function ( $original, $product ) use ( $id, &$shipping ) {
	return $product->get_id() === $id && $shipping ? false : $original;
}, 10, 2 );
add_filter( 'pre_option_woocommerce_ship_to_countries', static fn () => '' );
add_filter( 'pre_option_woocommerce_shipping_cost_requires_address', static fn () => 'no' );
add_filter( 'pre_option_woocommerce_shipping_debug_mode', static fn () => 'yes' );
add_filter(
	'pre_transient_wc_shipping_method_count',
	static fn (): array => [ 'version' => WC_Cache_Helper::get_transient_version( 'shipping' ), 'legacy' => 1, 'enabled' => 0, 'disabled' => 0 ]
);
add_filter(
	'woocommerce_package_rates',
	static function ( $unused, $package ): array {
		$cost = 'CA' === $package['destination']['state'] ? '4.00' : '7.00';
		return [ 'tmx_fixture_shipping' => new WC_Shipping_Rate( 'tmx_fixture_shipping', 'Fixture shipping', $cost, [], 'flat_rate' ) ];
	},
	10,
	2
);

$lines = static function ( array $quantities ) use ( $id ): array {
	$result = [];
	foreach ( $quantities as $index => $qty ) {
		$key            = md5( 'tmx-totals-fixture-' . $index );
		$result[ $key ] = [
			'key'          => $key,
			'product_id'   => $id,
			'variation_id' => 0,
			'variation'    => [],
			'quantity'     => $qty,
			'data'         => wc_get_product( $id ),
		];
	}
	return $result;
};
$replace = static function ( array $quantities ) use ( $cart, $lines ): void {
	$cart->set_applied_coupons( [] );
	$cart->set_cart_contents( $lines( $quantities ) );
	$cart->calculate_totals();
};
$read = static function () use ( $cart ): array {
	$scale  = wc_get_price_decimals();
	$format = static fn ( $number ): string => number_format( (float) $number, $scale, '.', '' );
	return array_map(
		$format,
		[
			'subtotal_ex_tax' => $cart->get_subtotal(),
			'discount_ex_tax' => $cart->get_discount_total(),
			'native_tax'      => $cart->get_total_tax(),
			'shipping'        => $cart->get_shipping_total(),
			'payable'         => $cart->get_total( 'edit' ),
		]
	);
};
$check = static function ( string $name, array $expected ) use ( $cart, $read, $assert ): void {
	$actual = $read();
	$assert( array_values( $actual ) === $expected, $name . ' native amounts ' . wp_json_encode( $actual ) );
	$unit = number_format( 9, wc_get_price_decimals(), '.', '' );
	foreach ( $cart->get_cart_contents() as $line ) {
		$assert( $unit === $line['data']->get_price( 'edit' ), $name . ' wholesale unit mismatch.' );
	}
	echo wp_json_encode( [ 'case' => $name ] + $actual ), PHP_EOL;
};

if ( 'precision-matrix' === $mode ) {
	$fixture  = get_option( 'tmx_phase3b_test_fixture_v1', [] );
	$operator = get_user_by( 'login', 'lane_admin' );
	$assert( $operator instanceof WP_User && Authorization::settings( $operator->ID ) && Authorization::rules( $operator->ID )
		&& (int) ( $fixture['users']['standard'] ?? 0 ) === $user->ID
		&& $id === wc_get_product_id_by_sku( 'p0b-simple' ), 'Unexpected precision fixture ownership.' );
	$actor    = $operator->ID;
	$settings = new SettingsService( Authorization::settings(...) );
	$rules    = new RuleService( Authorization::rules(...) );
	$change   = static function ( array $body ) use ( $settings, $actor ): array {
		$current = $settings->get( $actor );
		$settings->update( $actor, $current['epoch'], wp_generate_uuid4(), $current['revision'], $body );
		return $settings->get( $actor );
	};
	$precision = static function ( int $next ) use ( $settings, $actor, $assert ): array {
		$prior = $settings->get( $actor );
		$assert( ! $prior['observation_pending'], 'A monetary observation is still pending.' );
		$shopper = get_current_user_id();
		wp_set_current_user( $actor );
		try {
			$assert( update_option( 'woocommerce_price_num_decimals', (string) $next ), 'Native precision edit did not persist.' );
		} finally {
			wp_set_current_user( $shopper );
		}
		$state = $settings->get( $actor );
		$assert( (int) $state['revision'] === (int) $prior['revision'] + 2
			&& [ 'currency' => 'USD', 'decimals' => $next ] === $state['current_binding']
			&& $state['review_required'] && ! $state['enabled_requested'] && ! $state['observation_pending'],
			'Observer did not settle a latched, disabled precision change.' );
		WC_Tax::init();
		return $state;
	};
	$status = static function ( string $id, bool $enable ) use ( $rules, $actor ): void {
		$record = $rules->get( $actor, $id );
		if ( $enable ) {
			$rules->enable( $actor, $record['epoch'], wp_generate_uuid4(), $id, $record['rule']['version'] );
		} else {
			$rules->disable( $actor, $record['epoch'], wp_generate_uuid4(), $id, $record['rule']['version'] );
		}
	};

	$fixed    = [];
	$standard = false;
	$initial  = $settings->get( $actor );
	$assert( ! $initial['observation_pending'] && $initial['binding'] === $initial['current_binding']
		&& [ 'currency' => 'USD', 'decimals' => 2 ] === $initial['binding'], 'Unexpected starting monetary configuration.' );
	foreach ( $rules->snapshot()['rules'] as $rule ) {
		$assert( in_array( $rule['id'], $fixture['rules'] ?? [], true ), 'Unowned active rule prevents the precision transition.' );
		if ( RuleDefinition::hasFixedAmount( $rule['body'] ) ) {
			$assert( in_array( $rule['body']['label'], [ 'Cart integration vip-simple', 'Cart integration blue-only' ], true ),
				'An unrecognized fixed rule prevents the precision transition.' );
			$fixed[] = $rule['id'];
		} else {
			$standard = $standard || 'Cart integration standard-simple' === $rule['body']['label'];
		}
	}
	$assert( $standard, 'Expected owned Standard percentage rule to be active.' );

	try {
		foreach ( $fixed as $ruleId ) {
			$status( $ruleId, false );
		}
		$state = $precision( 0 );
		$change( [ 'acknowledge_binding' => $state['current_binding'] ] );
		$change( [ 'enabled' => true ] );
		$tax  = true;
		$rate = 20.0;
		$replace( [ 2, 3 ] );
		$check( 'precision_0_tax_exclusive', [ '45', '0', '9', '0', '54' ] );
		$included = true;
		$rate     = 50.0;
		$replace( [ 2, 3 ] );
		$check( 'precision_0_tax_inclusive', [ '30', '0', '15', '0', '45' ] );
		$tax = false;
		$replace( [ 1, 2 ] );
		$assert( $cart->apply_coupon( 'tmx-totals-zero' ), 'Precision-zero coupon was rejected.' );
		$check( 'precision_0_zero_payable', [ '27', '27', '0', '0', '0' ] );

		$state = $precision( 3 );
		$change( [ 'acknowledge_binding' => $state['current_binding'] ] );
		$change( [ 'enabled' => true ] );
		$included = false;
		$replace( [ 1, 2 ] );
		$assert( $cart->apply_coupon( 'tmx-totals-thousandth' ), 'Precision-three coupon was rejected.' );
		$check( 'precision_3_coupon', [ '27.000', '0.003', '0.000', '0.000', '26.997' ] );
		$tax      = true;
		$rate     = 7.25;
		foreach ( [ false, true ] as $subtotal ) {
			WC_Tax::init();
			$replace( [ 1, 1, 1 ] );
			$check(
				$subtotal ? 'precision_3_round_subtotal' : 'precision_3_round_lines',
				$subtotal ? [ '27.000', '0.000', '1.958', '0.000', '28.958' ] : [ '27.000', '0.000', '1.959', '0.000', '28.959' ]
			);
		}
	} finally {
		$state = $settings->get( $actor );
		$assert( ! $state['observation_pending'], 'Pending observation requires explicit drained recovery.' );
		if ( 2 !== ( $state['current_binding']['decimals'] ?? null ) ) {
			$state = $precision( 2 );
		}
		$change( [ 'acknowledge_binding' => $state['current_binding'] ] );
		foreach ( $fixed as $ruleId ) {
			if ( 'disabled' === $rules->get( $actor, $ruleId )['rule']['body']['status'] ) {
				$status( $ruleId, true );
			}
		}
		// Deliberate reversal retains USD/2 without recreating previously approved authority.
		$precision( 3 );
		$final = $precision( 2 );
		$assert( $final['binding'] === $final['current_binding'] && '12.00' === wc_get_product( $id )->get_price( 'edit' ),
			'Final binding or native product price did not match the baseline.' );
		echo wp_json_encode( [ 'case' => 'precision_restored', 'binding' => $final['binding'], 'revision' => $final['revision'],
			'disabled' => ! $final['enabled_requested'], 'review_required' => $final['review_required'] ] ), PHP_EOL;
	}
	return;
}

$replace( [ 1, 2 ] );
$check( 'split_total', [ '27.00', '0.00', '0.00', '0.00', '27.00' ] );
$cart->calculate_totals();
$check( 'repeat_total', [ '27.00', '0.00', '0.00', '0.00', '27.00' ] );
foreach ( [
	'percent' => [ '27.00', '2.70', '0.00', '0.00', '24.30' ],
	'product' => [ '27.00', '6.00', '0.00', '0.00', '21.00' ],
	'cart'    => [ '27.00', '5.25', '0.00', '0.00', '21.75' ],
	'zero'    => [ '27.00', '27.00', '0.00', '0.00', '0.00' ],
] as $case => $totals ) {
	$replace( [ 1, 2 ] );
	$assert( $cart->apply_coupon( 'tmx-totals-' . $case ), 'Coupon was unexpectedly rejected: ' . $case );
	$check( 'coupon_' . $case, $totals );
}

foreach ( [ 'min', 'max', 'sale' ] as $case ) {
	$sale = 'sale' === $case;
	$replace( [ 1, 2 ] );
	$assert( ! $cart->apply_coupon( 'tmx-totals-' . $case ), 'Restricted coupon unexpectedly applied: ' . $case );
	$check( 'coupon_rejection_' . $case, [ '27.00', '0.00', '0.00', '0.00', '27.00' ] );
}
$sale = false;

$tax = true;
$replace( [ 1, 2 ] );
$check( 'tax_exclusive', [ '27.00', '0.00', '5.40', '0.00', '32.40' ] );
$assert( $cart->apply_coupon( 'tmx-totals-percent' ), 'Taxed percent coupon was rejected.' );
$check( 'tax_exclusive_coupon', [ '27.00', '2.70', '4.86', '0.00', '29.16' ] );
$included = true;
$replace( [ 1, 2 ] );
$check( 'tax_inclusive', [ '22.50', '0.00', '4.50', '0.00', '27.00' ] );
$included = false;
$rate     = 7.25;

foreach ( [ false, true ] as $subtotal ) {
	WC_Tax::init();
	$replace( [ 1, 1, 1 ] );
	$check(
		$subtotal ? 'tax_round_subtotal' : 'tax_round_lines',
		$subtotal ? [ '27.00', '0.00', '1.96', '0.00', '28.96' ] : [ '27.00', '0.00', '1.95', '0.00', '28.95' ]
	);
}
$tax      = false;
$shipping = true;
$replace( [ 1, 2 ] );
$check( 'shipping_california', [ '27.00', '0.00', '0.00', '4.00', '31.00' ] );
$address( 'NY' );
$cart->calculate_totals();
$check( 'shipping_new_york', [ '27.00', '0.00', '0.00', '7.00', '34.00' ] );

global $wpdb;
$shipping = false;
foreach ( [ 1 => [ 3 ], 20 => array_fill( 0, 20, 1 ) ] as $count => $quantities ) {
	$replace( $quantities );
	$queries      = $wpdb->num_queries;
	$clientBefore = mysqli_get_client_stats();
	$start        = hrtime( true );
	for ( $run = 0; $run < 5; ++$run ) {
		$cart->calculate_totals();
	}
	$elapsed     = hrtime( true ) - $start;
	$clientAfter = mysqli_get_client_stats();
	echo wp_json_encode( [
		'case'              => 'repeated_native_cart_timing',
		'lines'             => $count,
		'exact_items'       => 1,
		'cart_runs'         => 5,
		'wp_query_count'    => $wpdb->num_queries - $queries,
		'mysqlnd_queries'   => $clientAfter['com_query'] - $clientBefore['com_query'],
		'mysqlnd_prepares'  => $clientAfter['com_stmt_prepare'] - $clientBefore['com_stmt_prepare'],
		'mysqlnd_executes'  => $clientAfter['com_stmt_execute'] - $clientBefore['com_stmt_execute'],
		'elapsed_ms'        => round( $elapsed / 1e6, 3 ),
		'peak_process_mib'   => memory_get_peak_usage( true ) / 1048576,
	] ), PHP_EOL;
}
$assert( '12.00' === wc_get_product( $id )->get_price( 'edit' ), 'Stored native catalog price changed.' );
