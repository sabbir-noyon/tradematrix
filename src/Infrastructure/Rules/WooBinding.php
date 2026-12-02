<?php
/**
 * WooCommerce currency binding capture before opening a rule transaction.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Rules;

final class WooBinding {

	public static function current(): ?array {
		if ( ! function_exists( 'get_woocommerce_currency' ) || ! function_exists( 'wc_get_price_decimals' ) ) {
			return null;
		}
		$currency = get_woocommerce_currency();
		$scale    = wc_get_price_decimals();
		if ( ! is_string( $currency ) || ! preg_match( '/\A[A-Z]{3}\z/', $currency ) || ! in_array( $scale, array( 0, 2, 3 ), true ) ) {
			return null;
		}

		return array( 'currency' => $currency, 'decimals' => $scale );
	}

	public static function stored( array $config ): array {
		return array( 'currency' => $config['currency'], 'decimals' => (int) $config['price_decimals'] );
	}
}
