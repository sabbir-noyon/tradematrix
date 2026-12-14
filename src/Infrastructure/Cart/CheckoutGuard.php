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
use SabbirTechLabs\TradeMatrix\Infrastructure\Checkout\ReviewedCart;
use SabbirTechLabs\TradeMatrix\Infrastructure\Checkout\ReviewLineIdentity;
use SabbirTechLabs\TradeMatrix\Infrastructure\Checkout\ReviewTransport;
use SabbirTechLabs\TradeMatrix\Infrastructure\Checkout\ZeroExecution;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Connection;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Tables;
use Throwable;
use WC_Cart;
use WC_Order;
use WC_Order_Item_Product;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class CheckoutGuard {
	private const ERROR = 'tmx_cart_checkout_unavailable';
	private const HELD_DRAFT = '_tmx_held_checkout_fence_v1';

	/** @var array<int, bool> Whether the matching Checkout callback was stopped. */
	private array $checkoutRequests = [];
	/** @var array<int, true> Direct native preparation candidates. */
	private array $preparation = [];
	/** @var array<int, WP_REST_Request> Direct final requests eligible for held claim verification. */
	private array $finalRequests = [];
	/** @var array<int, true> Affected classification cannot be cleared by a later cart change. */
	private array $affectedFinalRequests = [];
	/** @var array<int, array{ReviewedCart, QuoteReference, string, array}> */
	private array $draftClaims = [];
	/** @var array<int, WC_Order> Exact native objects eligible for the first draft save. */
	private array $draftOrders = [];
	/** @var array<int, ZeroExecution> */
	private array $zero = [];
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
		add_action( 'woocommerce_checkout_order_processed', $this->assertClassicCheckout(...), PHP_INT_MIN, 0 );
		add_action( 'woocommerce_checkout_create_order_line_item', $this->beforeOrderLineSave(...), PHP_INT_MAX, 4 );
		add_action( 'woocommerce_before_order_object_save', $this->assertBeforeDraftSave(...), PHP_INT_MAX, 1 );
		add_action( 'woocommerce_store_api_checkout_order_created', $this->holdBoundDraft(...), PHP_INT_MIN, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', $this->beforeStorePayment(...), PHP_INT_MIN, 1 );
		add_action( 'woocommerce_before_pay_action', $this->assertUnprotectedPayment(...), PHP_INT_MIN, 1 );
		add_action( 'woocommerce_pre_payment_complete', $this->assertUnprotectedCompletion(...), PHP_INT_MIN, 2 );
		add_action( 'woocommerce_payment_complete', $this->confirmZeroPayment(...), PHP_INT_MIN, 1 );
		add_action( 'woocommerce_rest_checkout_process_payment_with_context', $this->vetoStoreGateway(...), PHP_INT_MIN, 0 );
		add_filter( 'rest_request_before_callbacks', $this->beginRestCallback(...), 10, 3 );
		add_filter( 'rest_request_after_callbacks', $this->finishRestCallback(...), PHP_INT_MAX, 3 );
		add_action( 'woocommerce_cart_loaded_from_session', $this->assertStoreCartTotals(...), PHP_INT_MAX );
		add_action( 'woocommerce_after_calculate_totals', $this->assertStoreCartTotals(...), PHP_INT_MAX );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', $this->assertStoreOrderUpdate(...), PHP_INT_MAX, 2 );
		add_action( 'woocommerce_store_api_cart_errors', $this->holdValidatedStoreCheckout(...), PHP_INT_MAX, 2 );
	}

	public function beforeClassicValidation(): void {
		$this->affectedClassic = $this->affectedClassic || $this->currentCartAffected();
		if ( ! $this->isClassicClaimRequest() ) {
			$this->assertClassicCheckout();
		}
	}

	public function afterClassicValidation( array $data, WP_Error $errors ): void {
		$cart = WC()->cart;
		$affected = $cart instanceof WC_Cart && $this->pricing->affected( $cart );
		$this->affectedClassic = $this->affectedClassic || $affected;
		if ( $affected && ! $errors->has_errors() && $this->isClassicClaimRequest() ) {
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
			$this->affectedClassic = true;
			// Core catches this before either payment branch, including zero-payable completion.
			throw new RuntimeException( esc_html( self::message() ) );
		}
	}

	public function beginRestCallback( mixed $response, array $handler, WP_REST_Request $request ): mixed {
		$key = spl_object_id( $request );
		$direct = [] === $this->dispatches;
		$this->dispatches[] = $key;
		$callback = $handler['callback'] ?? null;
		if ( is_array( $callback ) && ( $callback[0] ?? null ) instanceof Checkout ) {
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
		$blocked = ( $this->checkoutRequests[ $key ] ?? false )
			|| ( isset( $this->zero[ $key ] ) && ! $this->zero[ $key ]->confirmed() );
		unset( $this->checkoutRequests[ $key ] );
		unset( $this->preparation[ $key ] );
		unset( $this->finalRequests[ $key ] );
		unset( $this->affectedFinalRequests[ $key ] );
		unset( $this->draftClaims[ $key ], $this->draftOrders[ $key ] );
		unset( $this->zero[ $key ] );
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
			if ( isset( $this->zero[ $key ] ) ) {
				// Recheck the exact order and cart at the subsequent native mutation hooks.
				return;
			}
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
					$reference = ReviewTransport::blocksReference( $request->get_param( 'extensions' ) );
					if ( defined( 'TRADEMATRIX_LOCAL_CHECKOUT_DRAFT_PROBE' ) && true === TRADEMATRIX_LOCAL_CHECKOUT_DRAFT_PROBE ) {
						$review = $this->pricing->reviewedCart( $cart );
						$projection = $review->orderProjection( $cart );
						$this->draftClaims[ $key ] = [ $review, $reference, $this->claimReview( $review, 'blocks', $reference ), $projection ];
						return;
					}
					$this->claim( $cart, 'blocks', $reference );
				}
			} catch ( Throwable $error ) {
				// The final hold is identical for rejected and claimed requests.
			}
		}
		$this->stopStoreCheckout( $key );
	}

	public function beforeOrderLineSave( mixed $item, string $cartKey, array $line, WC_Order $order ): void {
		$key = end( $this->dispatches );
		if ( false !== $key && isset( $this->finalRequests[ $key ] )
			&& ( isset( $this->affectedFinalRequests[ $key ] ) || $this->currentCartAffected() ) ) {
			if ( ! $item instanceof WC_Order_Item_Product || ! isset( $this->draftClaims[ $key ] )
				|| 0 !== $order->get_id() || ! $order->has_status( 'checkout-draft' )
				|| 'store-api' !== $order->get_created_via( 'edit' )
				|| ( isset( $this->draftOrders[ $key ] ) && $this->draftOrders[ $key ] !== $order ) ) {
				$this->stopStoreCheckout( $key );
			}
			$this->draftOrders[ $key ] = $order;
			$order->update_meta_data( self::HELD_DRAFT, hash( 'sha256', $this->draftClaims[ $key ][2] ) );
			ReviewLineIdentity::record( $item, $cartKey );
		}
	}

	public function assertBeforeDraftSave( WC_Order $order ): void {
		$key = end( $this->dispatches );
		if ( false !== $key && isset( $this->zero[ $key ] ) ) {
			if ( $this->zero[ $key ]->order !== $order && $this->zero[ $key ]->allowsMetadataSave( $order ) ) {
				return;
			}
			try {
				$this->zero[ $key ]->assertSave( $order );
				return;
			} catch ( Throwable $error ) {
				$this->logZeroStop( 'save', $error );
				$this->stopDraftSave( $key );
			}
		}
		$marker = $order->get_meta( self::HELD_DRAFT, true, 'edit' );
		if ( $order->get_id() > 0 ) {
			$before = ( new WC_Order( $order->get_id() ) )->get_meta( self::HELD_DRAFT, true, 'edit' );
			if ( '' !== $before && $before !== $marker ) {
				throw new \Error( esc_html( self::message() ) );
			}
		}
		if ( '' !== $marker
			&& ( ! $order->has_status( 'checkout-draft' ) || null !== $order->get_date_paid( 'edit' ) ) ) {
			throw new \Error( esc_html( self::message() ) );
		}
		if ( false === $key || ! isset( $this->affectedFinalRequests[ $key ] ) ) {
			return;
		}
		if ( ( $this->draftOrders[ $key ] ?? null ) !== $order || ! $order->has_status( 'checkout-draft' )
			|| 'store-api' !== $order->get_created_via( 'edit' )
			|| ! isset( $this->draftClaims[ $key ] )
			|| $order->get_meta( self::HELD_DRAFT, true, 'edit' ) !== hash( 'sha256', $this->draftClaims[ $key ][2] ) ) {
			$this->stopDraftSave( $key );
		}
		$cart = WC()->cart;
		if ( ! $cart instanceof WC_Cart ) {
			$this->stopDraftSave( $key );
		}
		try {
			[ $claimed, $reference, $fence ] = $this->draftClaims[ $key ];
			$fresh = $this->pricing->reviewedCart( $cart );
			$db = Connection::open();
			try {
				$fresh->assertDraft( new QuoteStore( $db, Tables::forSite() ), $reference, $fence, $claimed, $order );
			} finally {
				$db->close();
			}
		} catch ( Throwable $error ) {
			$this->stopDraftSave( $key );
		}
	}

	private function stopDraftSave( int $key ): never {
		// Woo's save catches Exception. Prevent a rejected write from continuing as a successful save.
		$this->checkoutRequests[ $key ] = true;
		throw new \Error( esc_html( self::message() ) );
	}

	public function holdBoundDraft( WC_Order $order ): void {
		$key = end( $this->dispatches );
		if ( false === $key || ! isset( $this->affectedFinalRequests[ $key ] ) ) {
			return;
		}
		try {
			$cart = WC()->cart;
			if ( $cart instanceof WC_Cart && ( $this->draftOrders[ $key ] ?? null ) === $order
				&& isset( $this->draftClaims[ $key ] ) && $order->get_id() > 0 && null === $order->get_last_save_error() ) {
				[ $claimed, $reference, $fence, $projection ] = $this->draftClaims[ $key ];
				$persisted = new WC_Order( $order->get_id() );
				if ( ! $persisted->has_status( 'checkout-draft' ) || 'store-api' !== $persisted->get_created_via( 'edit' )
					|| $persisted->get_meta( self::HELD_DRAFT, true, 'edit' ) !== hash( 'sha256', $fence ) ) {
					$this->stopStoreCheckout( $key );
				}
				$fresh = $this->pricing->reviewedCart( $cart );
				$db = Connection::open();
				try {
					$fresh->bindOrder( new QuoteStore( $db, Tables::forSite() ), $reference, $fence, $claimed, $persisted, $projection );
				} finally {
					$db->close();
				}
				if ( $this->zeroFixtureEnabled() && '0' === $this->finalRequests[ $key ]->get_param( 'expected_total' ) ) {
					$execution = new ZeroExecution( $order, $this->pricing, $claimed, $reference, $fence, $projection );
					$execution->verify( $order );
					$this->zero[ $key ] = $execution;
					return;
				}
			}
		} catch ( Throwable $error ) {
			// Preserve any persisted draft and its unresolved fence for reconciliation.
		}
		$this->stopStoreCheckout( $key );
	}

	public function assertUnprotectedPayment( WC_Order $order ): void {
		if ( '' !== $order->get_meta( self::HELD_DRAFT, true, 'edit' ) ) {
			throw new RuntimeException( esc_html( self::message() ) );
		}
	}

	public function assertUnprotectedCompletion( int $orderId, string $transaction = '' ): void {
		$order = wc_get_order( $orderId );
		$key = end( $this->dispatches );
		if ( false !== $key && isset( $this->zero[ $key ] ) ) {
			try {
				if ( ! $order instanceof WC_Order ) {
					$this->stopDraftSave( $key );
				}
				$this->zero[ $key ]->enter( $order, $transaction );
				return;
			} catch ( Throwable $error ) {
				$this->stopDraftSave( $key );
			}
		}
		if ( $order instanceof WC_Order && '' !== $order->get_meta( self::HELD_DRAFT, true, 'edit' ) ) {
			// Native zero-payable checkout can otherwise interpret a caught Exception as success.
			throw new \Error( esc_html( self::message() ) );
		}
	}

	public function beforeStorePayment( WC_Order $order ): void {
		$key = end( $this->dispatches );
		if ( false !== $key && isset( $this->zero[ $key ] ) ) {
			try {
				$this->zero[ $key ]->arm( $order );
				return;
			} catch ( Throwable $error ) {
				$this->logZeroStop( 'arm', $error );
				$this->stopStoreCheckout( $key );
			}
		}
		$this->assertUnprotectedPayment( $order );
	}

	public function vetoStoreGateway(): void {
		$key = end( $this->dispatches );
		if ( false !== $key && isset( $this->zero[ $key ] ) ) {
			$this->stopStoreCheckout( $key );
		}
	}

	public function confirmZeroPayment( int $orderId ): void {
		$key = end( $this->dispatches );
		if ( false !== $key && isset( $this->zero[ $key ] ) && $orderId === $this->zero[ $key ]->order->get_id() ) {
			try {
				$this->zero[ $key ]->confirm();
			} catch ( Throwable $error ) {
				$this->stopDraftSave( $key );
			}
		}
	}

	private function zeroFixtureEnabled(): bool {
		return defined( 'TRADEMATRIX_LOCAL_CHECKOUT_ZERO_PROBE' ) && true === TRADEMATRIX_LOCAL_CHECKOUT_ZERO_PROBE
			&& 'http://127.0.0.1:18884' === home_url()
			&& defined( 'DB_HOST' ) && '127.0.0.1:13782' === DB_HOST
			&& defined( 'WP_HTTP_BLOCK_EXTERNAL' ) && true === WP_HTTP_BLOCK_EXTERNAL
			&& defined( 'DB_NAME' ) && defined( 'DB_USER' ) && DB_NAME === DB_USER
			&& 1 === preg_match( '/\Atmxv4zerominimum[a-f0-9]{12}\z/', DB_NAME )
			&& [] === WC()->payment_gateways()->get_available_payment_gateways();
	}

	private function logZeroStop( string $stage, Throwable $error ): void {
		if ( $this->zeroFixtureEnabled() ) {
			wc_get_logger()->warning(
				sprintf( 'Zero %s stopped at %s:%d (%s).', $stage, basename( $error->getFile() ), $error->getLine(), get_class( $error ) ),
				[ 'source' => 'tmx-zero-probe' ]
			);
		}
	}

	private function claim( WC_Cart $cart, string $channel, QuoteReference $reference ): void {
		$this->claimReview( $this->pricing->reviewedCart( $cart ), $channel, $reference );
	}

	private function claimReview( ReviewedCart $review, string $channel, QuoteReference $reference ): string {
		$db = Connection::open();
		try {
			return $review->claim( new QuoteStore( $db, Tables::forSite() ), $channel, $reference );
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
		if ( isset( $this->zero[ $key ] ) && end( $this->dispatches ) === $key ) {
			try {
				$this->zero[ $key ]->verify( $order );
				return;
			} catch ( Throwable $error ) {
				$this->stopStoreCheckout( $key );
			}
		}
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
