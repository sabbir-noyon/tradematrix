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
use RuntimeException;
use SabbirTechLabs\TradeMatrix\Domain\Checkout\NativeAmount;
use SabbirTechLabs\TradeMatrix\Domain\Checkout\QuoteReference;
use SabbirTechLabs\TradeMatrix\Infrastructure\Checkout\QuoteStore;
use SabbirTechLabs\TradeMatrix\Infrastructure\Checkout\ReviewTransport;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Connection;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Tables;
use Throwable;
use WC_Cart;
use WC_Order;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class CheckoutGuard {
	private const ERROR = 'tmx_cart_checkout_unavailable';

	/** @var array<int, bool> Whether the matching Checkout callback was stopped. */
	private array $checkoutRequests = [];
	/** @var array<int, true> Direct native preparation candidates. */
	private array $preparation = [];
	/** @var array<int, WP_REST_Request> Direct final requests eligible for held claim verification. */
	private array $finalRequests = [];
	/** @var array<int, true> Affected classification cannot be cleared by a later cart change. */
	private array $affectedFinalRequests = [];
	private bool $affectedClassic = false;

	/** @var list<int> Scope includes separate callbacks in REST batches. */
	private array $dispatches = [];

	public function __construct( private readonly CartPricing $pricing ) {}

	public function register(): void {
		// Keep prior preview holds when the operator switches off price calculation.
		if ( 'local' !== wp_get_environment_type()
			|| ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), [ '127.0.0.1', '[::1]', '::1' ], true )
		) {
			return;
		}

		add_action( 'woocommerce_before_checkout_process', $this->beforeClassicValidation(...), PHP_INT_MAX, 0 );
		add_action( 'woocommerce_after_checkout_validation', $this->afterClassicValidation(...), PHP_INT_MAX, 2 );
		add_action( 'woocommerce_checkout_create_order', $this->assertClassicCheckout(...), PHP_INT_MAX, 0 );
		add_action( 'woocommerce_checkout_create_order_line_item', $this->assertBeforeOrderLines(...), PHP_INT_MIN, 0 );
		add_filter( 'rest_request_before_callbacks', $this->beginRestCallback(...), 10, 3 );
		add_filter( 'rest_request_after_callbacks', $this->finishRestCallback(...), PHP_INT_MAX, 3 );
		add_action( 'woocommerce_cart_loaded_from_session', $this->assertStoreCartTotals(...), PHP_INT_MAX );
		add_action( 'woocommerce_after_calculate_totals', $this->assertStoreCartTotals(...), PHP_INT_MAX );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', $this->assertStoreOrderUpdate(...), PHP_INT_MAX, 2 );
		add_action( 'woocommerce_store_api_cart_errors', $this->holdValidatedStoreCheckout(...), PHP_INT_MAX, 2 );
	}

	public function beforeClassicValidation(): void {
		$this->affectedClassic = $this->currentCartAffected();
		if ( ! $this->isClassicClaimRequest() ) {
			$this->assertClassicCheckout();
		}
	}

	public function afterClassicValidation( array $data, WP_Error $errors ): void {
		$cart = WC()->cart;
		if ( $cart instanceof WC_Cart && $this->pricing->affected( $cart ) && ! $errors->has_errors() && $this->isClassicClaimRequest() ) {
			try {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Native Woo verifies the request before validation. The field parser validates the exact opaque reference format.
				$this->claim( $cart, 'classic', ReviewTransport::classicReference( $_POST ) );
			} catch ( Throwable $error ) {
				// The final hold is identical for rejected and claimed requests.
			}
		}
		$this->assertClassicCheckout();
	}

	public function assertClassicCheckout(): void {
		if ( $this->affectedClassic || $this->currentCartAffected() ) {
			// Core catches this before saving or paying the order, including orders that require no payment.
			throw new RuntimeException( esc_html( self::message() ) );
		}
	}

	public function beginRestCallback( mixed $response, array $handler, WP_REST_Request $request ): mixed {
		$key = spl_object_id( $request );
		$direct = [] === $this->dispatches;
		$this->dispatches[] = $key;
		if ( ( $handler['callback'][0] ?? null ) instanceof Checkout ) {
			$this->checkoutRequests[ $key ] = false;
			if ( $direct && $this->isPreparationRequest( $request ) ) {
				$this->preparation[ $key ] = true;
			}
			if ( $direct && $this->isStoreClaimRequest( $request ) ) {
				$this->finalRequests[ $key ] = $request;
			}
		}
		return $response;
	}

	public function finishRestCallback( mixed $response, array $handler, WP_REST_Request $request ): mixed {
		$key = spl_object_id( $request );
		array_pop( $this->dispatches );
		$blocked = $this->checkoutRequests[ $key ] ?? false;
		unset( $this->checkoutRequests[ $key ] );
		unset( $this->preparation[ $key ] );
		unset( $this->finalRequests[ $key ] );
		unset( $this->affectedFinalRequests[ $key ] );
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
		if ( false !== $key && isset( $this->checkoutRequests[ $key ] ) && $this->pricing->affected( $cart ) ) {
			if ( isset( $this->finalRequests[ $key ] ) ) {
				$this->affectedFinalRequests[ $key ] = true;
			}
			if ( ( isset( $this->preparation[ $key ] ) || isset( $this->finalRequests[ $key ] ) ) && $this->hasNoDraft() ) {
				return;
			}
			// Woo GET and PATCH may recalculate totals before copying lines into a retry order.
			$this->stopStoreCheckout( $key );
		}
	}

	public function holdValidatedStoreCheckout( WP_Error $errors, WC_Cart $cart ): void {
		$key = end( $this->dispatches );
		if ( false === $key || ! isset( $this->finalRequests[ $key ] )
			|| ( ! isset( $this->affectedFinalRequests[ $key ] ) && ! $this->pricing->affected( $cart ) ) ) {
			return;
		}
		$this->affectedFinalRequests[ $key ] = true;
		$request = $this->finalRequests[ $key ];
		if ( ! $errors->has_errors() && $this->hasNoDraft() && $this->pricing->affected( $cart ) ) {
			try {
				$expected = $request->get_param( 'expected_total' );
				$actual = NativeAmount::minor( (string) $cart->get_total( 'edit' ), wc_get_price_decimals() );
				if ( is_string( $expected ) && $expected === $actual ) {
					$this->claim( $cart, 'blocks', ReviewTransport::blocksReference( $request->get_param( 'extensions' ) ) );
				}
			} catch ( Throwable $error ) {
				// The final hold is identical for rejected and claimed requests.
			}
		}
		$this->stopStoreCheckout( $key );
	}

	public function assertBeforeOrderLines(): void {
		$key = end( $this->dispatches );
		if ( false !== $key && isset( $this->finalRequests[ $key ] )
			&& ( isset( $this->affectedFinalRequests[ $key ] ) || $this->currentCartAffected() ) ) {
			$this->stopStoreCheckout( $key );
		}
	}

	private function claim( WC_Cart $cart, string $channel, QuoteReference $reference ): void {
		$review = $this->pricing->reviewedCart( $cart );
		$db = Connection::open();
		try {
			$review->claim( new QuoteStore( $db, Tables::forSite() ), $channel, $reference );
		} finally {
			$db->close();
		}
	}

	private function claimProbeEnabled(): bool {
		return defined( 'TRADEMATRIX_LOCAL_CHECKOUT_CLAIM_PROBE' ) && true === TRADEMATRIX_LOCAL_CHECKOUT_CLAIM_PROBE
			&& CartPricing::previewEnabled() && defined( 'WC_VERSION' ) && '11.3.1' === WC_VERSION && is_user_logged_in();
	}

	private function isClassicClaimRequest(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Scope only. WooCommerce verifies the nonce.
		return $this->claimProbeEnabled() && wp_doing_ajax() && 'checkout' === ( $_GET['wc-ajax'] ?? null );
	}

	private function isStoreClaimRequest( WP_REST_Request $request ): bool {
		return $this->claimProbeEnabled() && 'POST' === $request->get_method()
			&& '/wc/store/v1/checkout' === rtrim( $request->get_route(), '/' )
			&& '' === (string) $request->get_header( 'Cart-Token' );
	}

	public function assertStoreOrderUpdate( WC_Order $order, WP_REST_Request $request ): void {
		$key = spl_object_id( $request );
		if ( isset( $this->checkoutRequests[ $key ] )
			&& ( isset( $this->affectedFinalRequests[ $key ] ) || $this->currentCartAffected() ) ) {
			$this->stopStoreCheckout( $key );
		}
	}

	private function isPreparationRequest( WP_REST_Request $request ): bool {
		if ( ! defined( 'TRADEMATRIX_LOCAL_CHECKOUT_PREPARATION' ) || true !== TRADEMATRIX_LOCAL_CHECKOUT_PREPARATION
			|| ! CartPricing::previewEnabled() || ! defined( 'WC_VERSION' ) || '11.3.1' !== WC_VERSION
			|| ! is_user_logged_in() || '/wc/store/v1/checkout' !== rtrim( $request->get_route(), '/' )
			|| '' !== (string) $request->get_header( 'Cart-Token' ) ) {
			return false;
		}
		// The pinned route prepares only session state when there is no reusable order.
		return 'GET' === $request->get_method()
			|| ( 'PUT' === $request->get_method()
				&& in_array( $request->get_query_params()['__experimental_calc_totals'] ?? null, [ true, 'true' ], true ) );
	}

	private function hasNoDraft(): bool {
		$session = WC()->session;
		return $session instanceof \WC_Session_Handler
			&& (string) get_current_user_id() === (string) $session->get_customer_id()
			&& in_array( $session->get( 'store_api_draft_order' ), [ null, 0, '0' ], true );
	}

	private function currentCartAffected(): bool {
		$cart = WC()->cart;
		return $cart instanceof WC_Cart && $this->pricing->affected( $cart );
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
