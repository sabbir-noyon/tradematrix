<?php
/**
 * WooCommerce currency binding capture before opening a rule transaction.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Rules;

final class WooBinding {

	public const CURRENCY_OPTION = 'woocommerce_currency';
	public const DECIMALS_OPTION = 'woocommerce_price_num_decimals';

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

	/**
	 * Require agreement between cached/filtered WooCommerce values and the pinned primary read.
	 *
	 * @param RuleStore  $store Pinned transaction store.
	 * @param array|null $effective Values sampled through WooCommerce before opening the transaction.
	 * @return array|null
	 */
	public static function verified( RuleStore $store, ?array $effective ): ?array {
		if ( null === $effective ) {
			return null;
		}
		$options  = $store->bindingOptions();
		$currency = $options[ self::CURRENCY_OPTION ] ?? null;
		$decimals = $options[ self::DECIMALS_OPTION ] ?? null;
		if ( $currency !== $effective['currency'] || $decimals !== (string) $effective['decimals'] ) {
			return null;
		}

		return $effective;
	}

	public static function stored( array $config ): array {
		return array( 'currency' => $config['currency'], 'decimals' => (int) $config['price_decimals'] );
	}
}
