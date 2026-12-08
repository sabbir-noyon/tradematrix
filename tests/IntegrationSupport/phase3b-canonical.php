<?php

use Automattic\WooCommerce\Internal\Caches\ProductCache;
use Automattic\WooCommerce\Utilities\FeaturesUtil;
use SabbirTechLabs\TradeMatrix\Application\Rules\RuleException;
use SabbirTechLabs\TradeMatrix\Infrastructure\WooCommerce\CanonicalCatalog;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || getenv( 'TRADEMATRIX_INTEGRATION' ) !== '1'
	|| wp_get_environment_type() !== 'local' || ! in_array( DB_NAME, [ 'tmx_current', 'tmx_minimum' ], true )
	|| ! in_array( home_url(), [ 'http://127.0.0.1:18781', 'http://127.0.0.1:18782' ], true ) ) {
	throw new RuntimeException( 'Use an approved isolated integration lane.' );
}

$count = 0;
$check = static function ( bool $test, string $message ) use ( &$count ): void {
	if ( ! $test ) {
		throw new RuntimeException( $message );
	}
	++$count;
};
$catalog = new CanonicalCatalog();
$simple = (string) wc_get_product_id_by_sku( 'p0b-simple' );
$parent = (string) wc_get_product_id_by_sku( 'p0b-variable' );
$blue = (string) wc_get_product_id_by_sku( 'p0b-blue' );
$storedPrices = static fn ( string $id ): array => array_map(
	static fn ( string $field ): string => get_post_meta( (int) $id, $field, true ),
	[ '_price', '_regular_price', '_sale_price' ]
);
$existingPrices = [ $storedPrices( $simple ), $storedPrices( $blue ) ];

$cache = wc_get_container()->get( ProductCache::class );
$enable = static fn (): string => 'yes';
add_filter( 'pre_option_woocommerce_feature_product_instance_caching_enabled', $enable );
try {
	$check( FeaturesUtil::feature_is_enabled( 'product_instance_caching' ), 'Native factory caching did not activate in the fixture process.' );
	$factory = wc_get_product( (int) $simple );
	$check( $factory instanceof WC_Product_Simple && $cache->get( (int) $simple ) instanceof WC_Product_Simple, 'Native factory was not warmed.' );
	$factory->set_price( '2.50' );
	$cache->set( $factory );
	$check( '2.50' === wc_get_product( (int) $simple )->get_price( 'edit' ), 'Native factory did not exercise the disturbed object cache.' );
	$item = $catalog->read( $simple, null, 2 );
	$check( $item->supported && '12.00' === $item->basePrice && $item->product !== $factory, 'Canonical read depended on a mutated cached object.' );
	$item->product->set_price( '4.50' );
	$check( '12.00' === $catalog->read( $simple, null, 2 )->basePrice, 'Repeated canonical reads reused mutated line data.' );
} finally {
	remove_filter( 'pre_option_woocommerce_feature_product_instance_caching_enabled', $enable );
	$cache->remove( (int) $simple );
}
$parentItem = $catalog->read( $parent, null, 2 );
$check( ! $parentItem->supported && null === $parentItem->basePrice, 'A variable parent was considered directly supported.' );
$blueItem = $catalog->read( $parent, $blue, 2 );
$check( $blueItem->supported && '18.00' === $blueItem->basePrice && $blueItem->categoryIds === $parentItem->categoryIds, 'Native variation or direct parent categories were resolved incorrectly.' );
try {
	$catalog->read( $simple, $blue, 2 );
	throw new RuntimeException( 'A mismatched variation parent was accepted.' );
} catch ( RuleException $error ) {
	$check( 400 === $error->httpStatus, 'Invalid variation did not retain the established validation result.' );
}
$check( $existingPrices === [ $storedPrices( $simple ), $storedPrices( $blue ) ], 'Independent reads changed established native prices.' );
if ( '1' !== getenv( 'TRADEMATRIX_CANONICAL_WRITE_FIXTURE' ) ) {
	echo "Canonical WooCommerce read-only fixture passed ($count assertions).\n";
	return;
}

$fixtures = [];
$productFixture = static function ( string $sku, string $class ) use ( &$fixtures ): WC_Product {
	$id = wc_get_product_id_by_sku( $sku );
	$product = $id ? wc_get_product( $id ) : new $class();
	if ( ! $product instanceof $class
		|| ( $id && 'phase-3b-canonical' !== $product->get_meta( '_tmx_integration_fixture', true, 'edit' ) ) ) {
		throw new RuntimeException( 'Synthetic product SKU is already owned by another fixture.' );
	}
	$fixtures[] = $product;
	$product->set_sku( $sku );
	$product->set_name( $sku );
	$product->set_status( 'publish' );
	$product->update_meta_data( '_tmx_integration_fixture', 'phase-3b-canonical' );
	return $product;
};
$categoryFixture = static function ( string $slug, int $parentTerm = 0 ): int {
	$term = get_term_by( 'slug', $slug, 'product_cat' );
	if ( ! $term ) {
		$created = wp_insert_term( $slug, 'product_cat', [ 'slug' => $slug, 'parent' => $parentTerm ] );
		if ( is_wp_error( $created ) ) {
			throw new RuntimeException( 'Unable to create dedicated synthetic category.' );
		}
		return (int) $created['term_id'];
	}
	if ( $term->name !== $slug || (int) $term->parent !== $parentTerm ) {
		throw new RuntimeException( 'Synthetic category slug is already owned.' );
	}
	return (int) $term->term_id;
};

try {
	$probe = $productFixture( 'phase-3b-canonical-simple', WC_Product_Simple::class );
	$probe->set_catalog_visibility( 'hidden' );
	$probe->set_virtual( true );
	$probe->set_regular_price( '47.0000' );
	$probe->set_sale_price( '' );
	$probe->set_date_on_sale_from( null );
	$probe->set_date_on_sale_to( null );
	$probe->save();
	$id = (string) $probe->get_id();
	$before = $storedPrices( $id );
	foreach ( [ 0 => '47', 2 => '47.00', 3 => '47.000' ] as $scale => $expected ) {
		$check( $expected === $catalog->read( $id, null, $scale )->basePrice, 'Exact WooCommerce zero padding was not normalized correctly.' );
	}
	$check( $before === $storedPrices( $id ), 'Canonical normalization persisted a price.' );

	foreach ( [ [ '39.50', '39.50' ], [ '47.123', '47.123' ], [ '1000000', '1000000' ], [ '0', '0.00' ], [ '', null ] ] as [ $native, $expected ] ) {
		$probe->set_regular_price( $native );
		$probe->save();
		$check( $expected === $catalog->read( $id, null, 2 )->basePrice, 'Canonical read misclassified a native price change, invalid input, zero or unpriced value.' );
	}

	$starts = time() + 4;
	$ends = $starts + 4;
	$probe->set_regular_price( '47.00' );
	$probe->set_sale_price( '31.00' );
	$probe->set_date_on_sale_from( $starts );
	$probe->set_date_on_sale_to( $ends );
	$probe->save();
	$first = $catalog->read( $id, null, 2 );
	$check( '47.00' === $first->basePrice && ! $first->product->is_on_sale( 'edit' ), 'Scheduled sale changed the actual price before native activation.' );
	while ( time() < $starts ) {
		usleep( 100000 );
	}
	$check( '47.00' === $catalog->read( $id, null, 2 )->basePrice, 'Canonical read derived a sale price instead of respecting the persisted native amount.' );
	do_action( 'wc_product_start_scheduled_sale', (int) $id );
	$sale = $catalog->read( $id, null, 2 );
	$check( '31.00' === $sale->basePrice && $sale->product->is_on_sale( 'edit' ), 'Native sale activation was not reflected in the canonical product.' );
	$sale->product->set_price( '20.00' );
	$check( $sale->product->is_on_sale( 'edit' ) && '47.00' === $sale->product->get_regular_price( 'edit' )
		&& '31.00' === $sale->product->get_sale_price( 'edit' ), 'A temporary active amount changed native coupon sale classification.' );
	while ( time() <= $ends ) {
		usleep( 100000 );
	}
	do_action( 'wc_product_end_scheduled_sale', (int) $id );
	$expired = $catalog->read( $id, null, 2 );
	$check( '47.00' === $expired->basePrice && ! $expired->product->is_on_sale( 'edit' ), 'Native sale expiry did not restore the active catalog amount.' );

	$outer = $categoryFixture( 'phase-3b-canonical-ancestor' );
	$direct = $categoryFixture( 'phase-3b-canonical-direct', $outer );
	$variable = $productFixture( 'phase-3b-canonical-parent', WC_Product_Variable::class );
	$variable->set_catalog_visibility( 'hidden' );
	$variable->set_category_ids( [ $direct ] );
	$attribute = new WC_Product_Attribute();
	$attribute->set_name( 'Finish' );
	$attribute->set_options( [ 'Matte', 'Gloss' ] );
	$attribute->set_variation( true );
	$variable->set_attributes( [ $attribute ] );
	$variable->save();
	foreach ( [ 'Matte' => '18.00', 'Gloss' => '24.00' ] as $finish => $amount ) {
		$variation = $productFixture( 'phase-3b-canonical-' . strtolower( $finish ), WC_Product_Variation::class );
		$variation->set_parent_id( $variable->get_id() );
		$variation->set_regular_price( $amount );
		$variation->set_attributes( [ 'finish' => $finish ] );
		$variation->set_virtual( true );
		$variation->save();
		$item = $catalog->read( (string) $variable->get_id(), (string) $variation->get_id(), 2 );
		$check( $item->supported && $amount === $item->basePrice && [ (string) $direct ] === $item->categoryIds,
			'Distinct variation identity, native price or direct-only parent category failed.' );
	}
	$variable->set_category_ids( [ $outer ] );
	$variable->save();
	$changed = $catalog->read( (string) $variable->get_id(), (string) $variation->get_id(), 2 );
	$check( [ (string) $outer ] === $changed->categoryIds, 'Canonical variation read missed a native category edit.' );
	$check( $existingPrices === [ $storedPrices( $simple ), $storedPrices( $blue ) ], 'The probe modified established products.' );
} finally {
	foreach ( array_reverse( $fixtures ) as $product ) {
		if ( $product->get_id() ) {
			$product->set_status( $product instanceof WC_Product_Variation ? 'private' : 'draft' );
			$product->set_sale_price( '' );
			$product->set_date_on_sale_from( null );
			$product->set_date_on_sale_to( null );
			$product->save();
		}
	}
}

echo "Canonical WooCommerce integration fixture passed ($count assertions).\n";
