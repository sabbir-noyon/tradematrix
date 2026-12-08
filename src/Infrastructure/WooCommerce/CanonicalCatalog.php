<?php
/**
 * Shared native catalog inputs for cart pricing and simulation.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\WooCommerce;

use InvalidArgumentException;
use SabbirTechLabs\TradeMatrix\Application\Rules\RuleException;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\Money;
use WC_Product;
use WC_Product_Factory;
use WC_Product_Variation;

final class CanonicalCatalog {

	public function read( string $productId, ?string $variationId, int $scale, bool $readBase = true ): CanonicalItem {
		$type = WC_Product_Factory::get_product_type( (int) $productId );
		if ( ! is_string( $type ) || 'variation' === $type ) {
			throw new RuleException( 'tmx_product_missing', 404, 'The requested product does not exist.' );
		}

		// Construct independently of WooCommerce's product-instance cache and cart objects.
		$product = wc_get_product_object( $type, (int) $productId );
		if ( ! $product instanceof WC_Product || (string) $product->get_id() !== $productId ) {
			throw new RuleException( 'tmx_product_missing', 404, 'The requested product does not exist.' );
		}

		$item      = $product;
		$supported = 'simple' === $type && $product->is_type( 'simple' );
		if ( null !== $variationId ) {
			if ( 'variable' !== $type || ! $product->is_type( 'variable' )
				|| 'variation' !== WC_Product_Factory::get_product_type( (int) $variationId ) ) {
				throw self::invalidVariation();
			}

			$item = wc_get_product_object( 'variation', (int) $variationId );
			if ( ! $item instanceof WC_Product_Variation || (string) $item->get_id() !== $variationId
				|| (string) $item->get_parent_id( 'edit' ) !== $productId ) {
				throw self::invalidVariation();
			}
			$supported = 'publish' === $item->get_status( 'edit' );
		}

		$supported = $supported && 'publish' === $product->get_status( 'edit' );
		return new CanonicalItem(
			$item,
			$supported,
			array_map( 'strval', $product->get_category_ids( 'edit' ) ),
			$supported && $readBase ? $this->catalogPrice( $item, $scale ) : null
		);
	}

	private function catalogPrice( WC_Product $product, int $scale ): ?string {
		// WooCommerce's native sale jobs maintain the active catalog price.
		$price = $product->get_price( 'edit' );
		if ( '' === $price ) {
			return null;
		}
		if ( ! is_string( $price ) ) {
			throw RuleException::unavailable();
		}
		try {
			return Money::format( Money::parse( $price, $scale, true ), $scale );
		} catch ( InvalidArgumentException $error ) {
			// Leave unsupported prices intact for domain rejection without changing the native amount.
			return $price;
		}
	}

	private static function invalidVariation(): RuleException {
		return RuleException::invalid( 'The variation must belong to the selected variable product.' );
	}
}
