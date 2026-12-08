<?php
/**
 * Native WooCommerce product data for one exact purchasable identity.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\WooCommerce;

use WC_Product;

final readonly class CanonicalItem {

	/**
	 * @param WC_Product   $product Independent WooCommerce object, loaded from its data store.
	 * @param bool         $supported Whether this is a supported published item.
	 * @param list<string> $categoryIds Direct categories of the product or variation parent.
	 * @param string|null  $basePrice Active native decimal, or null when unpriced or not requested.
	 */
	public function __construct(
		public WC_Product $product,
		public bool $supported,
		public array $categoryIds,
		public ?string $basePrice
	) {
	}
}
