<?php
/**
 * Prepare whole-cart decisions without mutating WooCommerce objects.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Application\Cart;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\Money;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\PricingContext;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\PricingSnapshot;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\Quantity;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\RuleEvaluator;
use SabbirTechLabs\TradeMatrix\Domain\RuleDefinition;
use SabbirTechLabs\TradeMatrix\Infrastructure\WooCommerce\CanonicalCatalog;

final class CartPlan {

	public function __construct( private readonly CanonicalCatalog $catalog = new CanonicalCatalog() ) {}

	public function native( array $lines, int $scale ): array {
		$items = [];
		foreach ( $lines as $key => $line ) {
			$product   = RuleDefinition::positiveId( (string) ( $line['product_id'] ?? '' ) );
			$variation = empty( $line['variation_id'] ) ? null : RuleDefinition::positiveId( (string) $line['variation_id'] );
			$id        = $variation ?? $product;
			if ( ! isset( $items[ $id ] ) ) {
				$items[ $id ] = [
					'parent'     => $product,
					'variation'  => $variation,
					'native'     => $this->catalog->read( $product, $variation, $scale ),
					'quantities' => [],
				];
			}
			if ( $items[ $id ]['parent'] !== $product || $items[ $id ]['variation'] !== $variation ) {
				throw new InvalidArgumentException( 'Inconsistent purchasable item identity.' );
			}
			$items[ $id ]['quantities'][ $key ] = $line['quantity'] ?? null;
		}
		return $items;
	}

	public function decide( array $items, array $shopper, PricingSnapshot $snapshot ): array {
		$clock     = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$evaluator = new RuleEvaluator();
		$decisions = [];
		$total     = 0;
		$native    = 0;
		foreach ( $items as $id => $item ) {
			$quantity = Quantity::aggregate( $item['quantities'] );
			$product  = $item['native'];
			$context  = new PricingContext(
				$snapshot->currency,
				$snapshot->decimals,
				$shopper['group'],
				$item['parent'],
				$item['variation'],
				$product->categoryIds,
				$product->basePrice,
				$quantity,
				$product->supported,
				$clock
			);
			$decision = $evaluator->evaluate( $context, $snapshot );
			if ( 'rejected' === $decision->outcome ) {
				throw new InvalidArgumentException( 'An item could not be evaluated for wholesale pricing.' );
			}
			$native           = Money::checkedAdd( $native, $decision->baseExtendedMinor ?? 0 );
			$total            = Money::checkedAdd( $total, $decision->effectiveExtendedMinor ?? 0 );
			$decisions[ $id ] = $decision;
		}
		return $decisions;
	}
}
