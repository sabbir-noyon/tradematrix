<?php
/**
 * Exact decimal conversion and checked nonnegative monetary arithmetic.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Domain\Pricing;

use InvalidArgumentException;
use OverflowException;

final class Money {

	public const MAX_QUANTITY = 10000;

	private const BASIS_POINTS = 10000;
	private const SCALE_FACTORS = array( 0 => 1, 2 => 100, 3 => 1000 );

	public static function supportsScale( int $scale ): bool {
		return isset( self::SCALE_FACTORS[ $scale ] );
	}

	/**
	 * Parse a nonnegative decimal into minor units.
	 *
	 * Native prices may contain up to twelve fractional digits, provided all
	 * digits beyond the store scale are zero. Rule inputs have no surplus digits.
	 *
	 * @param string $decimal Canonical decimal.
	 * @param int    $scale Store currency scale.
	 * @param bool   $allowSurplusTrailingZeros Allow exact native zero padding.
	 * @return int
	 */
	public static function parse( string $decimal, int $scale, bool $allowSurplusTrailingZeros = false ): int {
		if ( ! self::supportsScale( $scale ) || 1 !== preg_match( '/\A(0|[1-9][0-9]{0,5})(?:\.([0-9]{1,12}))?\z/', $decimal, $parts ) ) {
			throw new InvalidArgumentException( 'Amount requires a bounded canonical decimal and supported precision.' );
		}

		$fraction = $parts[2] ?? '';
		if ( strlen( $fraction ) > $scale ) {
			if ( ! $allowSurplusTrailingZeros || '' !== trim( substr( $fraction, $scale ), '0' ) ) {
				throw new InvalidArgumentException( 'Amount exceeds its supported precision.' );
			}
			$fraction = substr( $fraction, 0, $scale );
		}

		$whole = self::checkedMultiply( (int) $parts[1], self::SCALE_FACTORS[ $scale ] );
		return self::checkedAdd( $whole, (int) str_pad( $fraction, $scale, '0' ) );
	}

	public static function format( int $minor, int $scale ): string {
		if ( $minor < 0 || ! self::supportsScale( $scale ) ) {
			throw new InvalidArgumentException( 'Amount or precision is unsupported.' );
		}

		if ( 0 === $scale ) {
			return (string) $minor;
		}

		$factor = self::SCALE_FACTORS[ $scale ];
		return intdiv( $minor, $factor ) . '.' . str_pad( (string) ( $minor % $factor ), $scale, '0', STR_PAD_LEFT );
	}

	public static function basisPoints( string $decimal ): int {
		$points = self::parse( $decimal, 2 );
		if ( $points > self::BASIS_POINTS ) {
			throw new InvalidArgumentException( 'A percentage must be between zero and one hundred.' );
		}

		return $points;
	}

	public static function percentagePrice( int $baseMinor, int $basisPoints ): int {
		if ( $basisPoints < 0 || $basisPoints > self::BASIS_POINTS ) {
			throw new InvalidArgumentException( 'Discount basis points are out of range.' );
		}

		$numerator = self::checkedMultiply( $baseMinor, self::BASIS_POINTS - $basisPoints );
		$quotient  = intdiv( $numerator, self::BASIS_POINTS );
		return self::checkedAdd( $quotient, $numerator % self::BASIS_POINTS >= 5000 ? 1 : 0 );
	}

	public static function checkedAdd( int $left, int $right ): int {
		if ( $left < 0 || $right < 0 ) {
			throw new InvalidArgumentException( 'Amounts and quantities for addition must be nonnegative.' );
		}
		if ( $left > PHP_INT_MAX - $right ) {
			throw new OverflowException( 'The sum exceeds the supported integer range.' );
		}

		return $left + $right;
	}

	public static function checkedMultiply( int $left, int $right ): int {
		if ( $left < 0 || $right < 0 ) {
			throw new InvalidArgumentException( 'Amounts and quantities for multiplication must be nonnegative.' );
		}
		if ( 0 !== $right && $left > intdiv( PHP_INT_MAX, $right ) ) {
			throw new OverflowException( 'The product exceeds the supported integer range.' );
		}

		return $left * $right;
	}
}
