<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SabbirTechLabs\TradeMatrix\Domain\Checkout\QuoteReference;
use SabbirTechLabs\TradeMatrix\Infrastructure\Checkout\ReviewTransport;

final class ReviewTransportTest extends TestCase {

	public function testClassicCarriesOnlyTheIssuedOpaqueReference(): void {
		$reference = QuoteReference::issue();
		self::assertSame(
			'<input type="hidden" name="tmx_review_quote" value="' . $reference->value() . '">',
			ReviewTransport::classicField( $reference )
		);
		self::assertSame(
			$reference->digest(),
			ReviewTransport::classicReference( [ 'tmx_review_quote' => $reference->value(), 'payment_method' => 'cod' ] )->digest()
		);
	}

	public function testBlocksPreservesOtherPluginsExtensionNamespaces(): void {
		$reference = QuoteReference::issue();
		$extensions = ReviewTransport::blocksExtension( $reference );
		self::assertSame( [ 'tradematrix' => [ 'review_quote' => $reference->value() ] ], $extensions );
		$extensions['other'] = [ 'setting' => true ];
		self::assertSame( $reference->digest(), ReviewTransport::blocksReference( $extensions )->digest() );
	}

	#[DataProvider('invalidPayloads')]
	public function testMissingOrMalformedReferenceFailsClosed( bool $blocks, array $payload ): void {
		$this->expectException( InvalidArgumentException::class );
		$blocks ? ReviewTransport::blocksReference( $payload ) : ReviewTransport::classicReference( $payload );
	}

	public static function invalidPayloads(): iterable {
		yield 'missing Classic' => [ false, [] ];
		yield 'Classic array' => [ false, [ 'tmx_review_quote' => [ 'nested' ] ] ];
		yield 'Classic oversized' => [ false, [ 'tmx_review_quote' => str_repeat( 'A', 4096 ) ] ];
		yield 'wrong extension name' => [ true, [ 'other' => [ 'review_quote' => str_repeat( 'A', 43 ) ] ] ];
		yield 'unknown package field' => [ true, [ 'tradematrix' => [ 'review_quote' => str_repeat( 'A', 43 ), 'total' => 1 ] ] ];
		yield 'Blocks integer' => [ true, [ 'tradematrix' => [ 'review_quote' => 123 ] ] ];
	}
}
