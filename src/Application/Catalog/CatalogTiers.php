<?php
/**
 * Project a bounded catalog estimate from the shared pricing evaluator.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Application\Catalog;

use InvalidArgumentException;
use OverflowException;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\Money;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\PricingContext;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\PricingDecision;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\PricingSnapshot;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\RuleEvaluator;

final class CatalogTiers {
	private const MAX_POINTS = 12;

	/**
	 * Return price transitions, with a null amount for a native-price interval.
	 *
	 * @return list<array{minimum: int, amount: ?string}>
	 */
	public function estimate( PricingContext $unitContext, PricingSnapshot $snapshot ): array {
		if ( 1 !== $unitContext->quantity || ! in_array( $unitContext->group, [ 'standard', 'vip' ], true ) ) {
			return [];
		}

		$evaluator = new RuleEvaluator();
		try {
			$unit = $evaluator->evaluate( $unitContext, $snapshot );
			if ( 'rejected' === $unit->outcome || null === $unit->baseMinor || 0 === $unit->baseMinor ) {
				return [];
			}

			$minimums = $this->minimums( $unit, $snapshot );
			$tiers    = [];
			$savings  = false;
			$previous = null;
			foreach ( $minimums as $quantity ) {
				$decision = 1 === $quantity ? $unit : $evaluator->evaluate( self::withQuantity( $unitContext, $quantity ), $snapshot );
				if ( 'rejected' === $decision->outcome ) {
					return [];
				}

				$amount  = 'applied' === $decision->outcome ? Money::format( $decision->effectiveMinor, $unitContext->decimals ) : null;
				$savings = $savings || null !== $amount;
				if ( 1 === $quantity || $previous !== $amount ) {
					$tiers[]  = [ 'minimum' => $quantity, 'amount' => $amount ];
					$previous = $amount;
				}
			}
			return $savings ? $tiers : [];
		} catch ( InvalidArgumentException | OverflowException $error ) {
			return [];
		}
	}

	/** @return list<int> */
	private function minimums( PricingDecision $unit, PricingSnapshot $snapshot ): array {
		$relevant = [];
		foreach ( $unit->candidates as $candidate ) {
			if ( $candidate['eligible'] || 'threshold_not_met' === $candidate['reason'] ) {
				$relevant[ $candidate['rule_id'] ] = true;
			}
		}

		$minimums = [ 1 => true ];
		foreach ( $snapshot->rules as $rule ) {
			if ( ! isset( $relevant[ $rule['id'] ] ) ) {
				continue;
			}

			foreach ( $rule['body']['tiers'] as $tier ) {
				$minimums[ $tier['min_qty'] ] = true;
				if ( count( $minimums ) > self::MAX_POINTS ) {
					return [];
				}
			}
		}
		ksort( $minimums, SORT_NUMERIC );
		return array_keys( $minimums );
	}

	private static function withQuantity( PricingContext $context, int $quantity ): PricingContext {
		return new PricingContext(
			$context->currency,
			$context->decimals,
			$context->group,
			$context->productId,
			$context->variationId,
			$context->categoryIds,
			$context->basePrice,
			$quantity,
			$context->supportedProduct,
			$context->evaluatedAt
		);
	}
}
