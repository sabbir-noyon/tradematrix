<?php
/**
 * Native catalog data for a read-only pricing simulation.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Simulation;

use SabbirTechLabs\TradeMatrix\Infrastructure\WooCommerce\CanonicalCatalog;

final class WooCatalog {

	public function __construct( private readonly CanonicalCatalog $catalog = new CanonicalCatalog() ) {
	}

	public function read( string $productId, ?string $variationId, int $scale, bool $readBase ): array {
		$item = $this->catalog->read( $productId, $variationId, $scale, $readBase );
		return array(
			'supported'    => $item->supported,
			'category_ids' => $item->categoryIds,
			'base_price'   => $item->basePrice,
		);
	}
}
