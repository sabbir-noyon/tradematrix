<?php
/**
 * Deterministic pricing for a single exact purchasable item.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Domain\Pricing;

use InvalidArgumentException;

final class RuleEvaluator {

	private const SPECIFICITY = array( null, 'all', 'category', 'product', 'variation' );

	public function evaluate( PricingContext $context, PricingSnapshot $snapshot ): PricingDecision {
		if ( ! Money::supportsScale( $context->decimals ) ) {
			return new PricingDecision( $context, $snapshot, 'rejected', 'unsupported_precision' );
		}

		try {
			$base = null === $context->basePrice ? null : Money::parse( $context->basePrice, $context->decimals );
		} catch ( InvalidArgumentException $error ) {
			return new PricingDecision( $context, $snapshot, 'rejected', 'invalid_base_price' );
		}

		if ( null === $context->quantity ) {
			return new PricingDecision( $context, $snapshot, 'rejected', 'invalid_quantity', $base );
		}
		if ( 'retail' === $context->group ) {
			return new PricingDecision( $context, $snapshot, 'unchanged', 'retail', $base, $base );
		}
		if ( 'unresolved' === $context->group ) {
			return new PricingDecision( $context, $snapshot, 'rejected', 'membership_unresolved', $base );
		}
		if ( 'available' !== $snapshot->state ) {
			$reason = 'unavailable' === $snapshot->state ? 'storage_unavailable' : 'snapshot_incoherent';
			return new PricingDecision( $context, $snapshot, 'rejected', $reason, $base );
		}
		if ( $snapshot->reviewRequired || $snapshot->currency !== $context->currency || $snapshot->decimals !== $context->decimals ) {
			return new PricingDecision( $context, $snapshot, 'rejected', 'binding_review_required', $base );
		}
		if ( ! $snapshot->enabled ) {
			return new PricingDecision( $context, $snapshot, 'unchanged', 'engine_disabled', $base, $base );
		}
		if ( ! $context->supportedProduct || null === $context->productId ) {
			return new PricingDecision( $context, $snapshot, 'rejected', 'unsupported_product', $base );
		}
		if ( null === $base ) {
			return new PricingDecision( $context, $snapshot, 'unchanged', 'unpriced' );
		}

		$candidates = self::candidates( $context, $snapshot );
		if ( array() === $candidates || ! $candidates[0]['eligible'] ) {
			$reason = 0 === $base ? 'native_zero' : 'no_matching_rule';
			return new PricingDecision( $context, $snapshot, 'unchanged', $reason, $base, $base, $candidates );
		}

		$candidates[0]['reason'] = 'selected';
		$winner                  = $candidates[0];
		[$effective, $reason]    = self::apply( $winner, $base, $context->decimals );

		return new PricingDecision(
			$context,
			$snapshot,
			$effective < $base ? 'applied' : 'unchanged',
			$reason,
			$base,
			$effective,
			$candidates,
			$winner
		);
	}

	private static function candidates( PricingContext $context, PricingSnapshot $snapshot ): array {
		$eligible   = array();
		$ineligible = array();
		foreach ( $snapshot->rules as $rule ) {
			$body = $rule['body'];
			$rank = self::targetRank( $body['target'], $context );
			$tier = null;

			if ( 'active' !== $body['status'] ) {
				$reason = 'inactive_rule';
			} elseif ( 'all' !== $body['groups'] && ! in_array( $context->group, $body['groups'], true ) ) {
				$reason = 'group_mismatch';
			} elseif ( 0 === $rank ) {
				$reason = 'target_mismatch';
			} else {
				$tier   = self::eligibleTier( $body['tiers'], $context->quantity );
				$reason = null === $tier ? 'threshold_not_met' : 'lower_precedence';
			}

			$candidate = array(
				'rule_id'       => $rule['id'],
				'rule_version'  => $rule['version'],
				'label'         => $body['label'],
				'priority'      => $body['priority'],
				'specificity'   => self::SPECIFICITY[ $rank ],
				'selected_tier' => $tier,
				'eligible'      => null !== $tier,
				'reason'        => $reason,
				'allow_zero'    => $body['allow_zero'],
			);
			if ( null === $tier ) {
				$ineligible[] = $candidate;
			} else {
				$eligible[] = $candidate;
			}
		}

		usort(
			$eligible,
			static function ( array $a, array $b ): int {
				return ( $b['priority'] <=> $a['priority'] )
					?: ( array_search( $b['specificity'], self::SPECIFICITY, true ) <=> array_search( $a['specificity'], self::SPECIFICITY, true ) )
					?: ( (int) $a['rule_id'] <=> (int) $b['rule_id'] );
			}
		);
		usort( $ineligible, static fn ( array $a, array $b ): int => (int) $a['rule_id'] <=> (int) $b['rule_id'] );

		return array_merge( $eligible, $ineligible );
	}

	private static function targetRank( array $target, PricingContext $context ): int {
		if ( 'all' === $target['type'] ) {
			return 1;
		}
		if ( 'category' === $target['type'] ) {
			return array_intersect( $target['ids'], $context->categoryIds ) ? 2 : 0;
		}
		if ( null !== $context->variationId && in_array( $context->variationId, $target['ids'], true ) ) {
			return 4;
		}

		return in_array( $context->productId, $target['ids'], true ) ? 3 : 0;
	}

	private static function eligibleTier( array $tiers, int $quantity ): ?array {
		$selected = null;
		foreach ( $tiers as $tier ) {
			if ( $tier['min_qty'] > $quantity ) {
				break;
			}
			$selected = $tier;
		}

		return $selected;
	}

	private static function apply( array $winner, int $base, int $scale ): array {
		if ( 0 === $base ) {
			return array( $base, 'native_zero' );
		}

		$tier        = $winner['selected_tier'];
		$noReduction = 'no_reduction';
		if ( 'percent' === $tier['kind'] ) {
			$basisPoints = Money::basisPoints( $tier['value'] );
			$effective   = Money::percentagePrice( $base, $basisPoints );
			$noReduction = 0 === $basisPoints ? 'no_reduction' : 'rounded_to_base';
		} else {
			$amount = Money::parse( $tier['value'], $scale );
			if ( 'fixed_price' === $tier['kind'] ) {
				$effective = min( $base, $amount );
				if ( $amount > $base ) {
					$noReduction = 'capped_at_base';
				}
			} else {
				$effective = max( 0, $base - $amount );
			}
		}

		if ( 0 === $effective && ! $winner['allow_zero'] ) {
			return array( $base, 'zero_not_allowed' );
		}

		return $effective === $base ? array( $base, $noReduction ) : array( $effective, 'rule_applied' );
	}
}
