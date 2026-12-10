<?php
/**
 * Opaque server-issued reference for a presented checkout quote.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Domain\Checkout;

use InvalidArgumentException;

final readonly class QuoteReference {

	private function __construct( private string $value ) {}

	public static function issue(): self {
		return new self( self::encode( random_bytes( 32 ) ) );
	}

	public static function parse( string $value ): self {
		if ( 43 !== strlen( $value ) || ! preg_match( '/\A[A-Za-z0-9_-]{43}\z/', $value ) ) {
			throw new InvalidArgumentException( 'Invalid quote reference.' );
		}

		$bytes = base64_decode( strtr( $value, '-_', '+/' ), true );
		if ( false === $bytes || 32 !== strlen( $bytes ) || self::encode( $bytes ) !== $value ) {
			throw new InvalidArgumentException( 'Invalid quote reference.' );
		}
		return new self( $value );
	}

	public function value(): string {
		return $this->value;
	}

	/** Return the binary lookup key suitable for BINARY(32) storage. */
	public function digest(): string {
		return hash( 'sha256', $this->value, true );
	}

	private static function encode( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}
}
