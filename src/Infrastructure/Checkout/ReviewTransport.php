<?php
/**
 * Wire format for references carried by native checkout reviews.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Checkout;

use InvalidArgumentException;
use SabbirTechLabs\TradeMatrix\Domain\Checkout\QuoteReference;

final class ReviewTransport {

	public const CLASSIC_FIELD = 'tmx_review_quote';
	public const BLOCKS_NAMESPACE = 'tradematrix';
	public const BLOCKS_FIELD = 'review_quote';

	/**
	 * Render inside the native review fragment in the checkout form.
	 *
	 * @param QuoteReference $reference Reference issued for this review.
	 * @return string
	 */
	public static function classicField( QuoteReference $reference ): string {
		return sprintf(
			'<input type="hidden" name="%s" value="%s">',
			self::CLASSIC_FIELD,
			// The opaque value object permits only fixed-length base64url text.
			$reference->value()
		);
	}

	public static function classicReference( array $checkoutPost ): QuoteReference {
		return self::parse( $checkoutPost[ self::CLASSIC_FIELD ] ?? null );
	}

	public static function blocksExtension( QuoteReference $reference ): array {
		return [ self::BLOCKS_NAMESPACE => [ self::BLOCKS_FIELD => $reference->value() ] ];
	}

	public static function blocksReference( array $extensions ): QuoteReference {
		$package = $extensions[ self::BLOCKS_NAMESPACE ] ?? null;
		if ( ! is_array( $package ) || array_keys( $package ) !== [ self::BLOCKS_FIELD ] ) {
			throw new InvalidArgumentException( 'Invalid reviewed quote extension.' );
		}
		return self::parse( $package[ self::BLOCKS_FIELD ] );
	}

	private static function parse( mixed $value ): QuoteReference {
		if ( ! is_string( $value ) ) {
			throw new InvalidArgumentException( 'A reviewed quote reference is required.' );
		}
		return QuoteReference::parse( $value );
	}
}
