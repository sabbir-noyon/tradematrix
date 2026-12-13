<?php

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SabbirTechLabs\TradeMatrix\Application\Catalog\CatalogTiers;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\PricingContext;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\PricingSnapshot;

final class CatalogTiersTest extends TestCase {
	public function testEstimatesIncludeTransitionsBackToNativeAndLaterIncreases(): void {
		$rules = [
			self::rule( '1', [ 4 => '20' ] ),
			self::rule( '2', [ 7 => '35', 10 => '15', 12 => '0', 18 => '5', 20 => '5' ], priority: 10 ),
		];

		$expected = [
			[ 'minimum' => 1, 'amount' => null ],
			[ 'minimum' => 4, 'amount' => '80.00' ],
			[ 'minimum' => 7, 'amount' => '65.00' ],
			[ 'minimum' => 10, 'amount' => '85.00' ],
			[ 'minimum' => 12, 'amount' => null ],
			[ 'minimum' => 18, 'amount' => '95.00' ],
		];

		$estimator = new CatalogTiers();
		self::assertSame( $expected, $estimator->estimate( self::context(), self::snapshot( $rules ) ) );
		self::assertSame( $expected, $estimator->estimate( self::context(), self::snapshot( array_reverse( $rules ) ) ) );
	}

	public function testUnrelatedThresholdsDoNotCrowdOutSelectedVariation(): void {
		$rules = [
			self::rule( '1', [ 1 => '5' ] ),
			self::rule( '2', [ 2 => '20' ], target: [ 'type' => 'category', 'ids' => [ '4' ] ] ),
			self::rule( '3', [ 3 => '30' ], target: [ 'type' => 'product', 'ids' => [ '12' ] ] ),
			self::rule( '4', array_fill_keys( range( 10, 25 ), '40' ), target: [ 'type' => 'product', 'ids' => [ '13' ] ] ),
			self::rule( '5', array_fill_keys( range( 30, 45 ), '50' ), groups: [ 'vip' ] ),
		];

		self::assertSame( [
			[ 'minimum' => 1, 'amount' => '95.00' ],
			[ 'minimum' => 2, 'amount' => '80.00' ],
			[ 'minimum' => 3, 'amount' => '70.00' ],
		], ( new CatalogTiers() )->estimate( self::context( variation: '12' ), self::snapshot( $rules ) ) );
	}

	public function testExceedingTheEvaluationBoundReturnsNoPartialSchedule(): void {
		$estimator = new CatalogTiers();

		self::assertSame(
			[ [ 'minimum' => 1, 'amount' => '90.00' ] ],
			$estimator->estimate( self::context(), self::snapshot( [ self::rule( '1', array_fill_keys( range( 1, 12 ), '10' ) ) ] ) )
		);
		self::assertSame(
			[],
			$estimator->estimate( self::context(), self::snapshot( [ self::rule( '1', array_fill_keys( range( 1, 13 ), '10' ) ) ] ) )
		);
	}

	public function testUnavailableOrIneligibleInputsReturnNoEstimate(): void {
		$rules     = [ self::rule( '1', [ 1 => '10' ] ) ];
		$estimator = new CatalogTiers();
		$snapshot  = self::snapshot( $rules );

		foreach ( [
			self::context( quantity: 2 ),
			self::context( quantity: '1' ),
			self::context( group: 'retail' ),
			self::context( group: 'unresolved' ),
			self::context( base: null ),
			self::context( base: '0.00' ),
			self::context( base: '2.001' ),
			self::context( base: '9223372036854775807' ),
			self::context( supported: false ),
			self::context( scale: 1 ),
		] as $context ) {
			self::assertSame( [], $estimator->estimate( $context, $snapshot ) );
		}

		foreach ( [
			PricingSnapshot::unavailable(),
			self::snapshot( $rules, enabled: false ),
			self::snapshot( $rules, review: true ),
			self::snapshot( [ self::rule( '2', [ 1 => '0' ] ) ] ),
		] as $snapshot ) {
			self::assertSame( [], $estimator->estimate( self::context(), $snapshot ) );
		}
	}

	public function testAnExplicitZeroPriceIsDifferentFromNativeFallback(): void {
		$rule = self::rule( '1', [ 5 => '100' ] );
		self::assertSame( [], ( new CatalogTiers() )->estimate( self::context(), self::snapshot( [ $rule ] ) ) );
		$rule['body']['allow_zero'] = true;
		self::assertSame( [
			[ 'minimum' => 1, 'amount' => null ],
			[ 'minimum' => 5, 'amount' => '0.00' ],
		], ( new CatalogTiers() )->estimate( self::context(), self::snapshot( [ $rule ] ) ) );
	}

	private static function rule(
		string $id,
		array $thresholds,
		int $priority = 0,
		array $target = [ 'type' => 'all', 'ids' => [] ],
		array|string $groups = 'all'
	): array {
		$tiers = [];
		foreach ( $thresholds as $minimum => $percent ) {
			$tiers[] = [ 'min_qty' => $minimum, 'kind' => 'percent', 'value' => $percent ];
		}
		return [
			'id' => $id, 'version' => '1', 'binding' => null,
			'body' => [ 'label' => 'Catalog tier rule', 'status' => 'active', 'priority' => $priority, 'groups' => $groups,
				'target' => $target, 'mode' => 'tiered', 'allow_zero' => false, 'tiers' => $tiers ],
		];
	}

	private static function context(
		mixed $quantity = 1,
		string $group = 'standard',
		?string $base = '100.00',
		?string $variation = null,
		bool $supported = true,
		int $scale = 2
	): PricingContext {
		return new PricingContext( 'USD', $scale, $group, '11', $variation, [ '4' ], $base, $quantity, $supported, new DateTimeImmutable( '2026-12-13T00:00:00Z' ) );
	}

	private static function snapshot( array $rules, bool $enabled = true, bool $review = false ): PricingSnapshot {
		return PricingSnapshot::fromStorage( [
			'epoch' => str_repeat( 'a', 32 ), 'revision' => '1', 'binding' => [ 'currency' => 'USD', 'decimals' => 2 ],
			'review_required' => $review, 'enabled' => $enabled, 'rules' => $rules,
		] );
	}
}
