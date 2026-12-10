<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SabbirTechLabs\TradeMatrix\Domain\Checkout\NativeAmount;

final class NativeAmountTest extends TestCase {

	#[DataProvider('exactAmounts')]
	public function testExactAmount( string $decimal, int $scale, string $expected ): void {
		self::assertSame( $expected, NativeAmount::minor( $decimal, $scale ) );
	}

	public static function exactAmounts(): iterable {
		yield [ '12.3400', 2, '1234' ];
		yield [ '-0.003', 3, '-3' ];
		yield [ '-0.000', 0, '0' ];
		yield [ '1000000.00', 2, '100000000' ];
		yield [ '92233720368547758.07', 2, (string) PHP_INT_MAX ];
	}

	#[DataProvider('unsupportedAmounts')]
	public function testUnsupportedAmount( string $decimal, int $scale ): void {
		$this->expectException( InvalidArgumentException::class );
		NativeAmount::minor( $decimal, $scale );
	}

	public static function unsupportedAmounts(): iterable {
		yield [ '', 2 ];
		yield [ ' 1', 2 ];
		yield [ '1e2', 2 ];
		yield [ '00.01', 2 ];
		yield [ '0.001', 2 ];
		yield [ '92233720368547758.08', 2 ];
		yield [ '0', 1 ];
	}
}
