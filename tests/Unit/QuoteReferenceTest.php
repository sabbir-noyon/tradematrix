<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SabbirTechLabs\TradeMatrix\Domain\Checkout\QuoteReference;

final class QuoteReferenceTest extends TestCase {

	public function testIssuedReferenceRoundTripsToBinaryLookupDigest(): void {
		$reference = QuoteReference::issue();
		$wire = $reference->value();

		self::assertMatchesRegularExpression( '/\A[A-Za-z0-9_-]{43}\z/', $wire );
		self::assertNotSame( $wire, QuoteReference::issue()->value() );
		self::assertSame( $wire, QuoteReference::parse( $wire )->value() );
		self::assertSame( hash( 'sha256', $wire, true ), $reference->digest() );
		self::assertSame( $reference->digest(), QuoteReference::parse( $wire )->digest() );
	}

	#[DataProvider('invalidReferences')]
	public function testInvalidReferencesAreRejected( string $wire ): void {
		$this->expectException( InvalidArgumentException::class );
		QuoteReference::parse( $wire );
	}

	public static function invalidReferences(): iterable {
		$zero = str_repeat( 'A', 43 );
		yield 'empty' => [ '' ];
		yield 'short' => [ substr( $zero, 1 ) ];
		yield 'oversized' => [ str_repeat( 'A', 4096 ) ];
		yield 'padding' => [ $zero . '=' ];
		yield 'whitespace' => [ $zero . "\n" ];
		yield 'standard base64 character' => [ '+' . substr( $zero, 1 ) ];
		yield 'alias with unused bits set' => [ substr( $zero, 0, 42 ) . 'B' ];
	}
}
