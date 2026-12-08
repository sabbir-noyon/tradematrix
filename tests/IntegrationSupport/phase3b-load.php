<?php
/**
 * Local WooCommerce cart benchmark with 100 distinct items and matched rules.
 *
 * Run with: wp eval-file <this-file> run <evidence-directory> <synthetic-shopper>
 * Recover interrupted fixtures: wp eval-file <this-file> retire <evidence-directory>
 */

use SabbirTechLabs\TradeMatrix\Application\Cart\CartPlan;
use SabbirTechLabs\TradeMatrix\Application\Rules\RuleService;
use SabbirTechLabs\TradeMatrix\Application\Security\Authorization;
use SabbirTechLabs\TradeMatrix\Application\Security\Roles;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\PricingSnapshot;
use SabbirTechLabs\TradeMatrix\Infrastructure\Cart\CartPricing;

$lane = [
	'tmx_current' => [ 'current', 'http://127.0.0.1:18781' ],
	'tmx_minimum' => [ 'minimum', 'http://127.0.0.1:18782' ],
][ DB_NAME ] ?? [];
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || '1' !== getenv( 'TRADEMATRIX_INTEGRATION' )
	|| '1' !== getenv( 'TRADEMATRIX_PHASE3B_LOAD_FIXTURE' ) || ! CartPricing::previewEnabled()
	|| ! $lane || home_url() !== $lane[1] ) {
	throw new RuntimeException( 'Use an explicitly enabled isolated preview lane.' );
}

$mode = $args[0] ?? '';
$directory = realpath( $args[1] ?? '' );
$runtime = realpath( dirname( ABSPATH, 2 ) );
if ( ! in_array( $mode, [ 'run', 'retire' ], true ) || ! $directory || ! $runtime
	|| dirname( $directory ) !== $runtime . DIRECTORY_SEPARATOR . 'evidence'
	|| ! preg_match( '/\Aphase-03b-load-' . $lane[0] . '-([0-9a-f]{8})\z/', basename( $directory ), $identity ) ) {
	throw new RuntimeException( 'Use a dedicated benchmark evidence directory for the selected lane.' );
}

$count = 100;
$prefix = 'tmx-load-' . $lane[0] . '-' . $identity[1] . '-';
$manifest = $directory . DIRECTORY_SEPARATOR . 'fixture.json';
$admin = get_user_by( 'login', 'lane_admin' );
$rules = new RuleService( Authorization::rules(...) );
$assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};
$assert( $admin instanceof WP_User && Authorization::rules( $admin->ID ), 'Fixture administrator unavailable.' );
$retire = static function () use ( $count, $prefix, $admin, $rules, $assert ): void {
	$catalog = [];
	for ( $index = 1; $index <= $count; ++$index ) {
		$sku = $prefix . $index;
		$id = wc_get_product_id_by_sku( $sku );
		if ( $id ) {
			$product = wc_get_product_object( 'simple', $id );
			$assert( $product instanceof WC_Product_Simple && $product->get_sku( 'edit' ) === $sku
				&& $product->get_name( 'edit' ) === $sku, 'Unexpected product ownership during retirement.' );
			$catalog[ (string) $id ] = $product;
		}
	}

	$listing = $rules->list( $admin->ID, 1, $count, null, $prefix );
	$assert( (int) $listing['total'] === count( $listing['rules'] ), 'Unexpected benchmark rule inventory.' );
	$archived = 0;
	foreach ( $listing['rules'] as $summary ) {
		$rule = $rules->get( $admin->ID, $summary['id'] )['rule'];
		$target = $rule['body']['target'];
		$product = $catalog[ $target['ids'][0] ?? '' ] ?? null;
		$assert( 'product' === $target['type'] && 1 === count( $target['ids'] ) && $product instanceof WC_Product_Simple
			&& $product->get_sku( 'edit' ) === $rule['body']['label'], 'Unexpected rule ownership during retirement.' );
		if ( 'archived' !== $summary['status'] ) {
			$rules->archive( $admin->ID, $listing['epoch'], wp_generate_uuid4(), $summary['id'], $summary['version'] );
			++$archived;
		}
	}
	$drafted = 0;
	foreach ( $catalog as $product ) {
		if ( 'draft' !== $product->get_status( 'edit' ) ) {
			$product->set_status( 'draft' );
			$product->save();
			++$drafted;
		}
	}
	echo wp_json_encode( [ 'archived' => $archived, 'retired_catalog_products' => $drafted ] ), PHP_EOL;
};

if ( 'retire' === $mode ) {
	$owned = json_decode( file_get_contents( $manifest ) ?: '{}', true, flags: JSON_THROW_ON_ERROR );
	$assert( $owned === [ 'lane' => $lane[0], 'fixture_prefix' => $prefix ], 'Benchmark recovery requires its matching original manifest.' );
	$retire();
	return;
}

$shopper = get_user_by( 'login', $args[2] ?? '' );
$assert( $shopper instanceof WP_User && preg_match( '/\Aphase3b_(?:standard|vip)_[0-9a-f]{8}\z/', $shopper->user_login )
	&& Authorization::eligible( $shopper ) && array_intersect( [ Roles::STANDARD, Roles::VIP ], $shopper->roles ), 'Synthetic eligible shopper unavailable.' );
$group = in_array( Roles::VIP, $shopper->roles, true ) ? 'vip' : 'standard';
$baseline = $rules->snapshot();
$assert( $baseline['enabled'] && ! $baseline['review_required'] && count( $baseline['rules'] ) <= 400
	&& [ 'currency' => 'USD', 'decimals' => 2 ] === $baseline['binding'], 'An enabled, acknowledged USD/2 fixture is required.' );
$assert( ! file_exists( $manifest ) && '0' === $rules->list( $admin->ID, 1, 1, null, $prefix )['total'], 'Fixture identity is already in use.' );
for ( $index = 1; $index <= $count; ++$index ) {
	$assert( ! wc_get_product_id_by_sku( $prefix . $index ), 'Fixture SKU is already in use.' );
}
$assert( false !== file_put_contents( $manifest, wp_json_encode( [ 'lane' => $lane[0], 'fixture_prefix' => $prefix ] ), LOCK_EX ),
	'Fixture manifest could not be persisted.' );

wp_set_current_user( $admin->ID );
try {
	$expected = [];
	for ( $index = 1; $index <= $count; ++$index ) {
		$sku = $prefix . $index;
		$base = 12 + 4 * ( $index % 7 );
		$product = new WC_Product_Simple();
		$product->set_name( $sku );
		$product->set_sku( $sku );
		$product->set_status( 'publish' );
		$product->set_regular_price( (string) $base . '.00' );
		$product->set_virtual( true );
		$id = $product->save();
		$assert( $id > 0 && wc_get_product_id_by_sku( $sku ) === $id, 'Benchmark product could not be stored.' );
		$rules->create( $admin->ID, $baseline['epoch'], wp_generate_uuid4(), [
			'label' => $sku, 'status' => 'active', 'priority' => 32767,
			'groups' => 'all', 'target' => [ 'type' => 'product', 'ids' => [ (string) $id ] ],
			'mode' => 'flat', 'allow_zero' => false,
			'tiers' => [ [ 'min_qty' => 1, 'kind' => 'percent', 'value' => '25' ] ],
		] );
		$expected[ $id ] = [ 'base' => $base . '.00', 'effective' => intdiv( $base * 3, 4 ) . '.00' ];
	}

	global $wpdb;
	$start = hrtime( true );
	$snapshot = PricingSnapshot::fromStorage( $rules->snapshot() );
	$snapshotMs = ( hrtime( true ) - $start ) / 1e6;
	$assert( $snapshot->enabled && ! $snapshot->reviewRequired && count( $snapshot->rules ) === count( $baseline['rules'] ) + $count,
		'The live snapshot did not contain the full fixture dataset.' );
	wp_set_current_user( $shopper->ID );
	$session = new WC_Session_Handler();
	$session->init_session_cookie();
	$assert( (string) $shopper->ID === (string) $session->get_customer_id(), 'Woo session owner mismatch.' );
	WC()->session = $session;
	WC()->customer = new WC_Customer( $shopper->ID );
	WC()->cart = new WC_Cart();
	$cart = WC()->cart;
	foreach ( [ 'cart', 'cart_totals', 'applied_coupons', 'tmx_cart_preview_v1', 'tmx_cart_quantity_unverified_v1' ] as $key ) {
		$session->set( $key, null );
	}
	$cart->get_cart();
	$plan = new CartPlan();
	foreach ( [ 1, 20 ] as $lines ) {
		$subset = array_slice( $expected, 0, $lines, true );
		$contents = [];
		foreach ( array_keys( $subset ) as $id ) {
			$key = md5( $prefix . $id );
			$contents[ $key ] = [
				'key' => $key, 'product_id' => $id, 'variation_id' => 0,
				'variation' => [], 'quantity' => 1, 'data' => wc_get_product( $id ),
			];
		}
		$start = hrtime( true );
		$native = $plan->native( $contents, 2 );
		$canonicalMs = ( hrtime( true ) - $start ) / 1e6;
		$start = hrtime( true );
		$plan->decide( $native, [ 'group' => $group ], $snapshot );
		$evaluatorMs = ( hrtime( true ) - $start ) / 1e6;

		$cart->set_cart_contents( $contents );
		$cart->calculate_totals();
		$queries = $wpdb->num_queries;
		$before = mysqli_get_client_stats();
		$start = hrtime( true );
		for ( $pass = 0; $pass < 5; ++$pass ) {
			$cart->calculate_totals();
			foreach ( $cart->get_cart_contents() as $line ) {
				$assert( $line['data']->get_price( 'edit' ) === $subset[ $line['product_id'] ]['effective'], 'Wholesale amount changed on repeated calculation.' );
			}
		}
		$ms = ( hrtime( true ) - $start ) / 1e6;
		$after = mysqli_get_client_stats();
		echo wp_json_encode( [
			'catalog_fixtures' => count( $expected ), 'active_rules' => count( $snapshot->rules ),
			'lines' => $lines, 'distinct_items' => count( $native ), 'passes' => 5,
			'elapsed_ms' => round( $ms, 3 ), 'wp_queries' => $wpdb->num_queries - $queries,
			'mysqlnd_queries' => $after['com_query'] - $before['com_query'],
			'mysqlnd_prepares' => $after['com_stmt_prepare'] - $before['com_stmt_prepare'],
			'mysqlnd_executes' => $after['com_stmt_execute'] - $before['com_stmt_execute'],
			'diagnostic_snapshot_ms' => round( $snapshotMs, 3 ),
			'diagnostic_canonical_ms' => round( $canonicalMs, 3 ),
			'diagnostic_evaluator_ms' => round( $evaluatorMs, 3 ),
			'peak_process_mib' => memory_get_peak_usage( true ) / 1048576,
		] ), PHP_EOL;
	}
	foreach ( $expected as $id => $prices ) {
		$assert( wc_get_product_object( 'simple', $id )->get_price( 'edit' ) === $prices['base'], 'Catalog price changed during cart benchmark.' );
	}
} finally {
	wp_set_current_user( $admin->ID );
	$retire();
}
