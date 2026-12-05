<?php

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\PricingContext;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\PricingSnapshot;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\RuleEvaluator;

final class PricingEvaluatorTest extends TestCase {
	private function rule( string $id, int $priority = 0, array $target = [ 'type' => 'all', 'ids' => [] ], array $tiers = [ [ 'min_qty' => 1, 'kind' => 'percent', 'value' => '10' ] ] ): array {
		return [
			'id' => $id, 'version' => '1', 'binding' => null,
			'body' => [ 'label' => 'Test rule', 'status' => 'active', 'priority' => $priority, 'groups' => 'all',
				'target' => $target, 'mode' => 'tiered', 'allow_zero' => false, 'tiers' => $tiers ],
		];
	}

	private function evaluate( array $rules, mixed $quantity = 1, ?string $base = '19.99', string $group = 'standard', int $scale = 2 ): array {
		$snapshot = PricingSnapshot::fromStorage( [
			'epoch' => str_repeat( 'a', 32 ), 'revision' => '17', 'binding' => [ 'currency' => 'USD', 'decimals' => $scale ],
			'review_required' => false, 'enabled' => true, 'rules' => $rules,
		] );
		$context = new PricingContext( 'USD', $scale, $group, '11', '12', [ '20' ], $base, $quantity, true, new DateTimeImmutable( '2026-12-05T00:00:00Z' ) );
		return ( new RuleEvaluator() )->evaluate( $context, $snapshot )->toArray();
	}

	public function testGoldenVectorsWithIndependentZeroDecisions(): void {
		$cases = [
			[ '19.99', 2, 'percent', '12.50', false, '17.49' ],
			[ '0.05', 2, 'percent', '10', false, '0.05' ],
			[ '0.01', 2, 'percent', '50', false, '0.01' ],
			[ '0.01', 2, 'percent', '99', true, '0.00' ],
			[ '0.01', 2, 'percent', '99', false, '0.01' ],
			[ '105', 0, 'percent', '10', false, '95' ],
			[ '1.005', 3, 'percent', '10', false, '0.905' ],
			[ '75', 0, 'fixed_price', '80', false, '75' ],
			[ '20', 0, 'amount_off', '25', true, '0' ],
			[ '20', 0, 'amount_off', '25', false, '20' ],
		];
		foreach ( $cases as [ $base, $scale, $kind, $value, $consent, $expected ] ) {
			$rule = $this->rule( '1', tiers: [ [ 'min_qty' => 1, 'kind' => $kind, 'value' => $value ] ] );
			$rule['body']['allow_zero'] = $consent;
			if ( 'percent' !== $kind ) {
				$rule['binding'] = [ 'currency' => 'USD', 'decimals' => $scale ];
			}
			self::assertSame( $expected, $this->evaluate( [ $rule ], base: $base, scale: $scale )['effective_unit_price'] );
		}
	}

	public function testPrecedenceAndReordering(): void {
		$rules = [
			$this->rule( '4', target: [ 'type' => 'product', 'ids' => [ '12' ] ] ),
			$this->rule( '3', target: [ 'type' => 'product', 'ids' => [ '11' ] ] ),
			$this->rule( '2', target: [ 'type' => 'category', 'ids' => [ '20' ] ] ),
			$this->rule( '1' ),
		];
		$expected = $this->evaluate( $rules );
		self::assertSame( '4', $expected['winner']['rule_id'] );
		self::assertSame( '3', $this->evaluate( array_slice( $rules, 1 ) )['winner']['rule_id'] );
		self::assertSame( '2', $this->evaluate( array_slice( $rules, 2 ) )['winner']['rule_id'] );
		self::assertSame( $expected, $this->evaluate( array_reverse( $rules ) ) );
		self::assertSame( $expected, $this->evaluate( [ $rules[2], $rules[0], $rules[3], $rules[1] ] ) );
		self::assertSame( $this->evaluate( [ $rules[0] ] )['winner'], $expected['winner'] );
		$high = $this->rule( '9', 1 );
		self::assertSame( $this->evaluate( [ $high ] )['winner'], $this->evaluate( [ ...$rules, $high ] )['winner'] );
		self::assertSame( $this->evaluate( [ $rules[3] ] )['winner'], $this->evaluate( [ $this->rule( '8' ), $rules[3] ] )['winner'] );
	}

	public function testTiersQuantityAndRetailBoundaries(): void {
		$rule = $this->rule( '1', tiers: [
			[ 'min_qty' => 5, 'kind' => 'percent', 'value' => '10' ],
			[ 'min_qty' => 10, 'kind' => 'percent', 'value' => '20' ],
		] );
		foreach ( [ 1 => '100.00', 4 => '100.00', 5 => '90.00', 6 => '90.00', 9 => '90.00', 10 => '80.00', 11 => '80.00', 10000 => '80.00' ] as $qty => $expected ) {
			self::assertSame( $expected, $this->evaluate( [ $rule ], $qty, '100.00' )['effective_unit_price'] );
		}
		foreach ( [ 0, -1, 1.5, '2', 10001 ] as $invalid ) {
			self::assertSame( 'rejected', $this->evaluate( [ $rule ], $invalid )['outcome'] );
		}
		self::assertSame( '19.99', $this->evaluate( [ $rule ], 10, group: 'retail' )['effective_unit_price'] );
	}

	public function testSeededPriceBoundsAndVolumeInvariants(): void {
		$random = new \Random\Randomizer( new \Random\Engine\Mt19937( 420517 ) );
		for ( $i = 0; $i < 250; ++$i ) {
			$cents = $random->getInt( 0, 99999999 );
			$bp = $random->getInt( 0, 10000 );
			$base = sprintf( '%d.%02d', intdiv( $cents, 100 ), $cents % 100 );
			$percent = sprintf( '%d.%02d', intdiv( $bp, 100 ), $bp % 100 );
			$rule = $this->rule( '12', 10, tiers: [ [ 'min_qty' => 1, 'kind' => 'percent', 'value' => $percent ] ] );
			$rule['body']['allow_zero'] = true;
			$rules = [ $rule, $this->rule( '1' ) ];
			$qty = $random->getInt( 1, 10000 );
			$decision = $this->evaluate( $rules, $qty, $base );
			self::assertSame( $decision, $this->evaluate( array_reverse( $rules ), $qty, $base ) );
			$expected = intdiv( $cents * ( 10000 - $bp ) + 5000, 10000 );
			self::assertSame( sprintf( '%d.%02d', intdiv( $expected, 100 ), $expected % 100 ), $decision['effective_unit_price'] );
			self::assertSame( (string) ( $expected * $qty ), $decision['effective_extended_minor'] );
		}
	}

	public function testUnsafeContextAndNativeZeroAreDistinct(): void {
		$all = $this->rule( '2' );
		self::assertSame( 'native_zero', $this->evaluate( [ $all ], base: '0.00' )['reason'] );
		self::assertSame( 'unpriced', $this->evaluate( [ $all ], base: null )['reason'] );
		self::assertSame( 'invalid_base_price', $this->evaluate( [ $all ], base: '1e2' )['reason'] );
		self::assertSame( 'membership_unresolved', $this->evaluate( [ $all ], group: 'unresolved' )['reason'] );
		$guarded = $this->rule( '1', 10, tiers: [ [ 'min_qty' => 1, 'kind' => 'percent', 'value' => '100' ] ] );
		$result = $this->evaluate( [ $all, $guarded ] );
		self::assertSame( 'zero_not_allowed', $result['reason'] );
		self::assertSame( '1', $result['winner']['rule_id'] );
		self::assertSame( '19.99', $result['effective_unit_price'] );
	}

	public function testInactiveAndGroupRestrictedRulesAreIneligible(): void {
		$vip = $this->rule( '2' );
		$vip['body']['groups'] = [ 'vip' ];
		foreach ( [ 'draft', 'disabled', 'archived' ] as $state ) {
			$inactive = $this->rule( '1', 100 );
			$inactive['body']['status'] = $state;
			self::assertNull( $this->evaluate( [ $vip, $inactive ] )['winner'] );
			self::assertSame( '2', $this->evaluate( [ $vip, $inactive ], group: 'vip' )['winner']['rule_id'] );
		}
	}

	public function testSnapshotAndQuantityGuards(): void {
		$fixture = [ 'epoch' => str_repeat( 'b', 32 ), 'revision' => '8',
			'binding' => [ 'currency' => 'USD', 'decimals' => 2 ], 'enabled' => true, 'review_required' => false,
			'rules' => array_map( fn ( int $id ): array => $this->rule( (string) $id ), range( 1, 500 ) ) ];
		$context = new PricingContext( 'USD', 2, 'standard', '11', null, [], '19.99', 1, true, new DateTimeImmutable( '2026-12-05T00:00:00Z' ) );
		$evaluator = new RuleEvaluator();
		$snapshot = PricingSnapshot::fromStorage( $fixture );
		$decision = $evaluator->evaluate( $context, $snapshot )->toArray();
		self::assertSame( '1', $decision['winner']['rule_id'] );
		self::assertCount( 500, $decision['candidates'] );
		$fixture['rules'][0]['body']['priority'] = -1;
		self::assertSame( $decision, $evaluator->evaluate( $context, $snapshot )->toArray() );
		$fixture['rules'][] = $this->rule( '501' );
		self::assertSame( 'snapshot_incoherent', $evaluator->evaluate( $context, PricingSnapshot::fromStorage( $fixture ) )->toArray()['reason'] );
		self::assertSame( 'storage_unavailable', $evaluator->evaluate( $context, PricingSnapshot::unavailable() )->toArray()['reason'] );
		self::assertSame( 10000, \SabbirTechLabs\TradeMatrix\Domain\Pricing\Quantity::aggregate( [ 341, 9659 ] ) );
		$this->expectException( \InvalidArgumentException::class );
		\SabbirTechLabs\TradeMatrix\Domain\Pricing\Quantity::aggregate( [ 10000, 1 ] );
	}

	public function testBindingAndEligibilityFailClosed(): void {
		$rule = $this->rule( '1', tiers: [ [ 'min_qty' => 1, 'kind' => 'fixed_price', 'value' => '9.00' ] ] );
		$rule['binding'] = [ 'currency' => 'EUR', 'decimals' => 2 ];
		$state = [ 'epoch' => str_repeat( 'b', 32 ), 'revision' => '8',
			'binding' => [ 'currency' => 'USD', 'decimals' => 2 ], 'review_required' => false, 'enabled' => true, 'rules' => [ $rule ] ];
		$evaluate = static function ( array $state, bool $supported = true, int $scale = 2 ): array {
			$context = new PricingContext( 'USD', $scale, 'standard', '11', null, [], '19.99', 1, $supported, new DateTimeImmutable( '2026-12-05T00:00:00Z' ) );
			return ( new RuleEvaluator() )->evaluate( $context, PricingSnapshot::fromStorage( $state ) )->toArray();
		};
		self::assertSame( 'binding_review_required', $evaluate( $state )['reason'] );
		self::assertNull( $evaluate( $state )['effective_unit_price'] );
		$state['rules'] = [];
		self::assertSame( 'unsupported_product', $evaluate( $state, false )['reason'] );
		self::assertSame( 'unsupported_precision', $evaluate( $state, true, 4 )['reason'] );
		$state['enabled'] = false;
		self::assertSame( 'engine_disabled', $evaluate( $state )['reason'] );
	}
}
