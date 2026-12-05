<?php
/**
 * Authorized, read-only simulation over the shared pricing evaluator.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Application\Simulation;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use SabbirTechLabs\TradeMatrix\Application\Rules\RuleException;
use SabbirTechLabs\TradeMatrix\Application\Rules\RuleService;
use SabbirTechLabs\TradeMatrix\Application\Security\Authorization;
use SabbirTechLabs\TradeMatrix\Application\Security\GroupException;
use SabbirTechLabs\TradeMatrix\Application\Security\GroupService;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\Money;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\PricingContext;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\PricingSnapshot;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\RuleEvaluator;
use SabbirTechLabs\TradeMatrix\Infrastructure\Rules\WooBinding;
use SabbirTechLabs\TradeMatrix\Infrastructure\Simulation\WooCatalog;

final class SimulationService {

	public function __construct(
		private readonly RuleService $rules,
		private readonly GroupService $groups,
		private readonly WooCatalog $catalog
	) {
	}

	public function evaluate( int $actor, array $input ): array {
		if ( ! Authorization::rules( $actor ) ) {
			throw new RuleException( 'tmx_forbidden', 403, 'You cannot perform this TradeMatrix operation.' );
		}

		$request    = SimulationRequest::fromInput( $input );
		$evaluated  = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$customerId = $request->customerId;
		$membership = $customerId === null ? null : $this->membership( $actor, $customerId );
		$group      = $membership === null ? $request->group : $membership['group'];
		$live       = WooBinding::current();
		if ( $live === null ) {
			throw self::bindingChanged();
		}

		$scale     = $live['decimals'];
		$fictional = $request->fictionalBase === null ? null : $this->fictionalPrice( $request->fictionalBase, $scale );
		$item      = $this->catalog->read( $request->productId, $request->variationId, $scale, 'catalog' === $request->mode );
		$inclusive = wc_prices_include_tax();
		$raw       = $this->rules->snapshot();
		if ( $membership !== null ) {
			$currentMembership = $this->membership( $actor, $customerId );
			if ( $membership['epoch'] !== $raw['epoch'] || ! hash_equals( $membership['token'], $currentMembership['token'] ) ) {
				throw GroupException::stale();
			}
		}
		if ( WooBinding::current() !== $live ) {
			throw self::bindingChanged();
		}

		$context = new PricingContext(
			$live['currency'],
			$scale,
			$group,
			$request->productId,
			$request->variationId,
			$item['category_ids'],
			$fictional ?? $item['base_price'],
			$request->quantity,
			$item['supported'],
			$evaluated
		);
		$snapshot = PricingSnapshot::fromStorage( $raw );
		$decision = ( new RuleEvaluator() )->evaluate( $context, $snapshot );

		return array(
			'mode'               => $request->mode,
			'group'              => $group,
			'group_source'       => $membership === null ? 'preview' : 'customer',
			'product_id'         => $request->productId,
			'variation_id'       => $request->variationId,
			'qty'                => $request->quantity,
			'currency'           => $live['currency'],
			'decimals'           => $scale,
			'prices_include_tax' => $inclusive,
			'evaluated_at'       => $evaluated->format( DATE_ATOM ),
		) + $decision->toArray();
	}

	private function membership( int $actor, int $customerId ): array {
		$membership = $this->groups->get( $actor, $customerId );
		if ( $membership['pending'] ) {
			throw GroupException::pending();
		}
		return array(
			'group' => 'none' === $membership['group'] ? 'retail' : $membership['group'],
			'epoch' => $membership['epoch'],
			'token' => $membership['token'],
		);
	}

	private function fictionalPrice( string $value, int $scale ): string {
		try {
			return Money::format( Money::parse( $value, $scale ), $scale );
		} catch ( InvalidArgumentException $error ) {
			throw RuleException::invalid( 'The fictional base price must be a valid decimal at the current store precision.' );
		}
	}

	private static function bindingChanged(): RuleException {
		return new RuleException( 'tmx_binding_review_required', 409, 'Review the store currency and precision before simulating pricing.' );
	}
}
