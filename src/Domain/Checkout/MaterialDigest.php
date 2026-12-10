<?php
/**
 * Canonical fingerprint of the material cart values reviewed at checkout.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Domain\Checkout;

use InvalidArgumentException;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\Money;

final class MaterialDigest {

	/**
	 * Fingerprint trusted adapter output. Amounts must already be normalized.
	 * Authority revision and issuance metadata are compared separately.
	 *
	 * @param string $currency ISO currency.
	 * @param int    $scale Store precision.
	 * @param bool   $pricesIncludeTax Native tax basis.
	 * @param array  $lines Priced native cart lines keyed by stable line identity.
	 * @param array  $totals Native totals, shipping, discounts and fees.
	 * @return string Binary digest.
	 */
	public static function fromCart( string $currency, int $scale, bool $pricesIncludeTax, array $lines, array $totals ): string {
		if ( ! preg_match( '/\A[A-Z]{3}\z/', $currency ) || ! Money::supportsScale( $scale ) || ! $lines || ! $totals ) {
			throw new InvalidArgumentException( 'Incomplete reviewed cart materials.' );
		}

		$payload = self::canonical( [ 'tmx-reviewed-cart-v1', $currency, $scale, $pricesIncludeTax, $lines, $totals ], 0 );
		$json    = json_encode( $payload, JSON_THROW_ON_ERROR );
		if ( strlen( $json ) > 262144 ) {
			throw new InvalidArgumentException( 'Reviewed cart materials exceed their size bound.' );
		}
		return hash( 'sha256', $json, true );
	}

	private static function canonical( mixed $value, int $depth ): mixed {
		if ( $depth > 12 ) {
			throw new InvalidArgumentException( 'Reviewed cart materials exceed their structure bound.' );
		}
		if ( is_array( $value ) ) {
			if ( ! array_is_list( $value ) ) {
				ksort( $value, SORT_STRING );
			}
			foreach ( $value as $key => $child ) {
				$value[ $key ] = self::canonical( $child, $depth + 1 );
			}
			return $value;
		}
		if ( null === $value || is_string( $value ) || is_int( $value ) || is_bool( $value ) ) {
			return $value;
		}
		throw new InvalidArgumentException( 'Reviewed cart materials contain an unsupported value.' );
	}
}
