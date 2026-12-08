<?php
/**
 * Interim checkout restriction for the isolated cart preview.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Cart;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Routes\V1\Checkout;
use Closure;
use RuntimeException;
use WC_Cart;
use WC_Order;
use WP_REST_Request;
use WP_REST_Response;

final class CheckoutGuard {
	private const ERROR = 'tmx_cart_checkout_unavailable';

	/** @var array<int, bool> Whether the matching Checkout callback was stopped. */
	private array $checkoutRequests = [];

	/** @var list<int> Scope includes separate callbacks in REST batches. */
	private array $dispatches = [];

	/** @param Closure(WC_Cart): bool $affected Read current and previously affected cart state without recalculation. */
	public function __construct( private readonly Closure $affected ) {}

	public function register(): void {
		// Phase 3B is a test preview only. Existing orders keep WooCommerce's native payment flow.
		if ( ! defined( 'TRADEMATRIX_LOCAL_CART_PREVIEW' ) || true !== TRADEMATRIX_LOCAL_CART_PREVIEW
			|| 'local' !== wp_get_environment_type()
			|| ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), [ '127.0.0.1', '[::1]', '::1' ], true )
		) {
			return;
		}

		add_action( 'woocommerce_before_checkout_process', $this->assertClassicCheckout(...), PHP_INT_MAX, 0 );
		add_action( 'woocommerce_after_checkout_validation', $this->assertClassicCheckout(...), PHP_INT_MAX, 0 );
		add_action( 'woocommerce_checkout_create_order', $this->assertClassicCheckout(...), PHP_INT_MAX, 0 );
		add_filter( 'rest_request_before_callbacks', $this->beginRestCallback(...), 10, 3 );
		add_filter( 'rest_request_after_callbacks', $this->finishRestCallback(...), PHP_INT_MAX, 3 );
		add_action( 'woocommerce_cart_loaded_from_session', $this->assertStoreCartTotals(...), PHP_INT_MAX );
		add_action( 'woocommerce_after_calculate_totals', $this->assertStoreCartTotals(...), PHP_INT_MAX );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', $this->assertStoreOrderUpdate(...), PHP_INT_MAX, 2 );
	}

	public function assertClassicCheckout(): void {
		if ( $this->currentCartAffected() ) {
			// Core catches this before saving or paying the order, including orders that require no payment.
			throw new RuntimeException( esc_html( self::message() ) );
		}
	}

	public function beginRestCallback( mixed $response, array $handler, WP_REST_Request $request ): mixed {
		$key = spl_object_id( $request );
		$this->dispatches[] = $key;
		if ( ( $handler['callback'][0] ?? null ) instanceof Checkout ) {
			$this->checkoutRequests[ $key ] = false;
		}
		return $response;
	}

	public function finishRestCallback( mixed $response, array $handler, WP_REST_Request $request ): mixed {
		$key = spl_object_id( $request );
		array_pop( $this->dispatches );
		$blocked = $this->checkoutRequests[ $key ] ?? false;
		unset( $this->checkoutRequests[ $key ] );
		if ( ! $blocked ) {
			return $response;
		}

		// Cart restoration may wrap a rejection in a generic error response.
		$response = new WP_REST_Response( [
			'code'    => self::ERROR,
			'message' => self::message(),
			'data'    => [ 'status' => 409 ],
		], 409 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	public function assertStoreCartTotals( WC_Cart $cart ): void {
		$key = end( $this->dispatches );
		if ( false !== $key && isset( $this->checkoutRequests[ $key ] ) && ( $this->affected )( $cart ) ) {
			// Woo GET and PATCH may recalculate totals before copying lines into a retry order.
			$this->stopStoreCheckout( $key );
		}
	}

	public function assertStoreOrderUpdate( WC_Order $order, WP_REST_Request $request ): void {
		$key = spl_object_id( $request );
		if ( isset( $this->checkoutRequests[ $key ] ) && $this->currentCartAffected() ) {
			$this->stopStoreCheckout( $key );
		}
	}

	private function currentCartAffected(): bool {
		$cart = WC()->cart;
		return $cart instanceof WC_Cart && ( $this->affected )( $cart );
	}

	private function stopStoreCheckout( int $key ): never {
		$this->checkoutRequests[ $key ] = true;
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Woo serializes this fixed code and translated message as JSON.
		throw new RouteException( self::ERROR, self::message(), 409 );
	}

	private static function message(): string {
		return __( 'Checkout is temporarily unavailable for this cart. Please return to your cart.', 'tradematrix' );
	}
}
