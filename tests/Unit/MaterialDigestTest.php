<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use SabbirTechLabs\TradeMatrix\Domain\Checkout\MaterialDigest;

final class MaterialDigestTest extends TestCase {

	public function testOffsettingLineChangesAreMaterialEvenWithSameTotal(): void {
		$original = MaterialDigest::fromCart( 'USD', 2, false, [ 'a' => '300', 'b' => '200' ], [ 'payable' => '500' ] );
		$reordered = MaterialDigest::fromCart( 'USD', 2, false, [ 'b' => '200', 'a' => '300' ], [ 'payable' => '500' ] );
		$changed = MaterialDigest::fromCart( 'USD', 2, false, [ 'a' => '200', 'b' => '300' ], [ 'payable' => '500' ] );
		self::assertSame( $original, $reordered );
		self::assertNotSame( $original, $changed );
	}

	public function testZeroIsDistinctFromMissingAndTaxBasisIsMaterial(): void {
		$original = MaterialDigest::fromCart( 'USD', 2, false, [ 'a' => '0' ], [ 'payable' => '0' ] );
		self::assertNotSame( $original, MaterialDigest::fromCart( 'USD', 2, false, [ 'a' => null ], [ 'payable' => '0' ] ) );
		self::assertNotSame( $original, MaterialDigest::fromCart( 'USD', 2, true, [ 'a' => '0' ], [ 'payable' => '0' ] ) );
	}

	public function testRawFloatIsRejected(): void {
		$this->expectException( InvalidArgumentException::class );
		MaterialDigest::fromCart( 'USD', 2, false, [ 'a' => 0.1 ], [ 'payable' => '10' ] );
	}
}
