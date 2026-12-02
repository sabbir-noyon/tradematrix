<?php

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix;

final class Runtime {
	public static function problem( bool $networkWide = false ): ?string {
		if ( $networkWide || is_multisite() ) {
			return __( 'TradeMatrix requires a single-site WordPress installation.', 'tradematrix' );
		}
		if ( PHP_VERSION_ID < 80300 || PHP_VERSION_ID >= 90000 || PHP_INT_SIZE !== 8 || ! extension_loaded( 'mysqli' ) ) {
			return __( 'TradeMatrix requires 64-bit PHP 8.3 or newer with mysqli.', 'tradematrix' );
		}
		if ( version_compare( get_bloginfo( 'version' ), '7.0', '<' ) ) {
			return __( 'TradeMatrix requires WordPress 7.0 or newer.', 'tradematrix' );
		}
		if ( ! defined( 'WC_VERSION' ) || ! function_exists( 'wc_get_price_decimals' )
			|| ! function_exists( 'get_woocommerce_currency' ) || version_compare( WC_VERSION, '11.3.1', '<' ) ) {
			return __( 'TradeMatrix requires an active installation of WooCommerce 11.3.1 or newer.', 'tradematrix' );
		}
		return null;
	}
}
