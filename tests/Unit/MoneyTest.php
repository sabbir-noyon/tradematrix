<?php

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Tests;

use InvalidArgumentException;
use OverflowException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\Money;

final class MoneyTest extends TestCase {

	#[DataProvider( 'percentageCases' )]
	public function testCalculatesPercentagesExactly( string $base, int $scale, string $adjustment, string $expected ): void {
		$price = Money::percentagePrice( Money::parse( $base, $scale ), Money::basisPoints( $adjustment ) );
		self::assertSame( $expected, Money::format( $price, $scale ) );
	}

	public static function percentageCases(): iterable {
		yield [ '19.99', 2, '12.50', '17.49' ];
		yield [ '0.05', 2, '10', '0.05' ];
		yield [ '0.01', 2, '50', '0.01' ];
		yield [ '0.01', 2, '99', '0.00' ];
		yield [ '105', 0, '10', '95' ];
		yield [ '1.005', 3, '10', '0.905' ];
		yield [ '999999.999', 3, '0.01', '999899.999' ];
		yield [ '999999.999', 3, '100.00', '0.000' ];
	}

	public function testConvertsExactDecimalStringsAtEverySupportedScale(): void {
		self::assertSame( 999999, Money::parse( '999999', 0 ) );
		self::assertSame( 99999999, Money::parse( '999999.99', 2 ) );
		self::assertSame( 999999999, Money::parse( '999999.999', 3 ) );
		self::assertSame( '0.00', Money::format( 0, 2 ) );
		self::assertSame( '1.200', Money::format( Money::parse( '1.2', 3 ), 3 ) );
		self::assertSame( '9223372036854775.807', Money::format( PHP_INT_MAX, 3 ) );
	}

	public function testAcceptsOnlyExactBoundedNativePadding(): void {
		self::assertSame( 120, Money::parse( '1.200000000000', 2, true ) );
		self::assertSame( 1, Money::parse( '1.0', 0, true ) );
	}

	#[DataProvider( 'invalidDecimals' )]
	public function testRejectsInvalidDecimals( string $decimal, int $scale, bool $native ): void {
		$this->expectException( InvalidArgumentException::class );
		Money::parse( $decimal, $scale, $native );
	}

	public static function invalidDecimals(): iterable {
		foreach ( [ '', '00', '1e2', 'NaN', 'INF', '1,20', '+1', '-1', ' 1', "1\n", '.5', '5.', '1000000', '١.٢' ] as $invalid ) {
			yield [ $invalid, 2, false ];
		}
		yield [ '1.0', 0, false ];
		yield [ '1.200', 2, false ];
		yield [ '1.2001', 2, true ];
		yield [ '1.2000000000000', 2, true ];
		yield [ '1', 1, false ];
		yield [ '1', 4, true ];
	}

	#[DataProvider( 'invalidPercentages' )]
	public function testRejectsInvalidPercentageStrings( string $percentage ): void {
		$this->expectException( InvalidArgumentException::class );
		Money::basisPoints( $percentage );
	}

	public static function invalidPercentages(): iterable {
		yield [ '100.01' ];
		yield [ '12.345' ];
		yield [ '-0.01' ];
	}

	public function testRejectsOutOfRangeBasisPoints(): void {
		$this->expectException( InvalidArgumentException::class );
		Money::percentagePrice( 100, 10001 );
	}

	public function testChecksSignedSumBoundaries(): void {
		self::assertSame( PHP_INT_MAX, Money::checkedAdd( PHP_INT_MAX - 1, 1 ) );
		$this->expectException( OverflowException::class );
		Money::checkedAdd( PHP_INT_MAX, 1 );
	}

	public function testRejectsOverflowingProducts(): void {
		self::assertSame( 0, Money::checkedMultiply( PHP_INT_MAX, 0 ) );
		$this->expectException( OverflowException::class );
		Money::checkedMultiply( PHP_INT_MAX, 2 );
	}

	public function testChecksCartAggregateEnvelope(): void {
		$item = Money::checkedMultiply( Money::parse( '999999.999', 3 ), Money::MAX_QUANTITY );
		self::assertSame( 9999999990000, $item );

		$quantity = intdiv( PHP_INT_MAX, $item );
		self::assertSame( 922337, $quantity );
		$total = Money::checkedMultiply( $item, $quantity );
		$this->expectException( OverflowException::class );
		Money::checkedAdd( $total, $item );
	}
}
