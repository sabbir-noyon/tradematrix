<?php

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SabbirTechLabs\TradeMatrix\Domain\RuleDefinition;

final class RuleDefinitionTest extends TestCase {
	public function testNormalizesUnorderedAggregate(): void {
		$rule = RuleDefinition::normalize( [
			'label'      => 'Seasonal wholesale',
			'status'     => 'draft',
			'priority'   => 10,
			'groups'     => [ 'vip', 'standard' ],
			'target'     => [ 'type' => 'product', 'ids' => [ '51', '7' ] ],
			'mode'       => 'tiered',
			'allow_zero' => false,
			'tiers'      => [
				[ 'min_qty' => 10, 'kind' => 'percent', 'value' => '12.50' ],
				[ 'min_qty' => 1, 'kind' => 'amount_off', 'value' => '1.00' ],
			],
		] );
		self::assertSame( [ 'standard', 'vip' ], $rule['groups'] );
		self::assertSame( [ '7', '51' ], $rule['target']['ids'] );
		self::assertSame( [ 1, 10 ], array_column( $rule['tiers'], 'min_qty' ) );
		self::assertTrue( RuleDefinition::hasFixedAmount( $rule ) );
	}

	public function testStoredDecimalRetainsExactPrecision(): void {
		self::assertSame( '12.50', RuleDefinition::storedDecimal( '12.500', 2 ) );
		self::assertSame( '999999.999', RuleDefinition::storedDecimal( '999999.999', 3 ) );
		$this->expectException( \UnexpectedValueException::class );
		RuleDefinition::storedDecimal( '12.501', 2 );
	}

	public function testRejectsOutOfRangeIdentifier(): void {
		$this->expectException( InvalidArgumentException::class );
		RuleDefinition::positiveId( '9223372036854775808' );
	}

	public function testRejectsUnknownFields(): void {
		$this->expectException( InvalidArgumentException::class );
		RuleDefinition::exactKeys( [ 'label' => 'A', 'actor' => 1 ], [ 'label' ] );
	}
}
