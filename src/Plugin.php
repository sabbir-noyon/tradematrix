<?php

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix;

use SabbirTechLabs\TradeMatrix\Admin\Notices;
use SabbirTechLabs\TradeMatrix\Application\Security\Roles;
use SabbirTechLabs\TradeMatrix\Admin\Commands;
use SabbirTechLabs\TradeMatrix\Infrastructure\Cart\CartPricing;
use SabbirTechLabs\TradeMatrix\Infrastructure\Cart\CheckoutGuard;
use SabbirTechLabs\TradeMatrix\Infrastructure\Checkout\OrderAudit;
use SabbirTechLabs\TradeMatrix\Infrastructure\Checkout\ReviewPresenter;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Connection;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Schema;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Tables;
use SabbirTechLabs\TradeMatrix\Infrastructure\Rules\WooBindingObserver;
use SabbirTechLabs\TradeMatrix\Infrastructure\WooCommerce\CatalogPreview;
use SabbirTechLabs\TradeMatrix\Rest\Routes;
use Throwable;

final class Plugin {
	public static function register( string $pluginFile ): void {
		// Observe native option changes throughout the request, including before plugins_loaded.
		if ( ! is_multisite() ) {
			( new WooBindingObserver() )->register();
		}
		register_activation_hook( $pluginFile, [ self::class, 'activate' ] );
		add_action( 'plugins_loaded', [ self::class, 'boot' ], 20 );
	}

	public static function activate( bool $networkWide = false ): void {
		$problem = Runtime::problem( $networkWide );
		if ( $problem !== null ) {
			wp_die( esc_html( $problem ) );
		}

		try {
			$roles = new Roles();
			$roles->assertInstallable();
			$db = Connection::open();
			try {
				( new Schema( $db, Tables::forSite() ) )->install(
					get_woocommerce_currency(),
					wc_get_price_decimals()
				);
				$roleLock = 'tmx_install_roles_' . substr( hash( 'sha256', DB_NAME . ':' . Tables::forSite()->raw( 'config' ) ), 0, 40 );
				$db->advisoryLock( $roleLock, $roles->install(...) );
			} finally {
				$db->close();
			}
		} catch ( Throwable $error ) {
			wp_die( esc_html__( 'TradeMatrix could not verify database or role readiness. Existing data was retained.', 'tradematrix' ) );
		}
	}

	public static function boot(): void {
		$problem = Runtime::problem();
		if ( $problem !== null ) {
			Notices::error( $problem );
			return;
		}

		if ( class_exists( Routes::class ) ) {
			add_action( 'rest_api_init', [ Routes::class, 'register' ] );
		}
		$cartPricing = new CartPricing();
		if ( CartPricing::previewEnabled() ) {
			$cartPricing->register();
			( new ReviewPresenter( $cartPricing ) )->register();
		}
		( new CheckoutGuard( $cartPricing ) )->register();
		( new CatalogPreview() )->register();
		// Reserve historical evidence in WooCommerce's ordinary order item editor.
		add_filter(
			'woocommerce_hidden_order_itemmeta',
			static fn ( array $keys ): array => in_array( OrderAudit::META_KEY, $keys, true ) ? $keys : [ ...$keys, OrderAudit::META_KEY ]
		);
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( Commands::class ) ) {
			Commands::register();
		}
	}
}
