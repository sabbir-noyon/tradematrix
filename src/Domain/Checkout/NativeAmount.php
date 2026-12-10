<?php
/**
 * Exact normalization for native checkout totals.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Domain\Checkout;

use InvalidArgumentException;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\Money;

final class NativeAmount {

	/**
	 * Convert a decimal string into canonical signed minor units.
	 *
	 * @param string $decimal Native serialized decimal, never a float.
	 * @param int    $scale Configured currency precision.
	 * @return string
	 */
	public static function minor( string $decimal, int $scale ): string {
		if ( ! Money::supportsScale( $scale )
			|| 1 !== preg_match( '/\A(-?)(0|[1-9][0-9]{0,18})(?:\.([0-9]{1,12}))?\z/', $decimal, $parts ) ) {
			throw new InvalidArgumentException( 'Invalid native checkout amount.' );
		}

		$fraction = $parts[3] ?? '';
		if ( '' !== trim( substr( $fraction, $scale ), '0' ) ) {
			throw new InvalidArgumentException( 'Native checkout amount exceeds currency precision.' );
		}

		$amount = ltrim( $parts[2] . str_pad( substr( $fraction, 0, $scale ), $scale, '0' ), '0' );
		if ( '' === $amount ) {
			return '0';
		}
		if ( (string) (int) $amount !== $amount ) {
			throw new InvalidArgumentException( 'Native checkout amount exceeds its integer bound.' );
		}
		return $parts[1] . $amount;
	}
}
