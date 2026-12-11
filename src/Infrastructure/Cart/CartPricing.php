<?php
/**
 * Isolate and apply one complete TradeMatrix cart plan.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Cart;

use SabbirTechLabs\TradeMatrix\Application\Cart\CartPlan;
use SabbirTechLabs\TradeMatrix\Application\Cart\Shopper;
use SabbirTechLabs\TradeMatrix\Application\Rules\RuleService;
use SabbirTechLabs\TradeMatrix\Application\Security\Authorization;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\Money;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\PricingSnapshot;
use SabbirTechLabs\TradeMatrix\Infrastructure\Checkout\ReviewedCart;
use Throwable;
use WC_Cart;
use WC_Data;
use WC_Product;
use WeakMap;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

final class CartPricing {

	private const EXPOSED = 'tmx_cart_preview_v1';
	private const UNSAFE_QUANTITY = 'tmx_cart_quantity_unverified_v1';

	private WeakMap $calculating;
	private WeakMap $originals;
	private WeakMap $reviewPlans;

	public function __construct(
		private readonly CartPlan $plan = new CartPlan(),
		private readonly Shopper $shopper = new Shopper(),
		private readonly QuantityInput $input = new QuantityInput()
	) {
		$this->calculating = new WeakMap();
		$this->originals = new WeakMap();
		$this->reviewPlans = new WeakMap();
	}

	public function reviewedCart( WC_Cart $cart ): ReviewedCart {
		$plan = $this->reviewPlans[ $cart ] ?? null;
		if ( null === $plan ) {
			throw new \UnexpectedValueException( 'The cart has no current wholesale review.' );
		}
		return ReviewedCart::capture( $cart, $plan['decisions'], $plan['shopper'], $this->input->usesToken() );
	}

	public static function previewEnabled(): bool {
		return defined( 'TRADEMATRIX_LOCAL_CART_PREVIEW' ) && true === TRADEMATRIX_LOCAL_CART_PREVIEW
			&& 'local' === wp_get_environment_type()
			&& in_array( wp_parse_url( home_url(), PHP_URL_HOST ), [ '127.0.0.1', '[::1]', '::1' ], true );
	}

	public function register(): void {
		add_action( 'wp_loaded', $this->input->classic(...), 7 );
		add_filter( 'rest_pre_dispatch', $this->input->store(...), 5, 3 );
		add_action( 'woocommerce_cart_loaded_from_session', $this->invalidate(...), 10, 1 );
		add_action( 'woocommerce_before_calculate_totals', $this->calculate(...), 1000, 1 );
		add_action( 'woocommerce_cart_updated', $this->discardStoredTotals(...) );
		add_action( 'template_redirect', $this->preventPageCaching(...) );
		add_filter( 'rest_post_dispatch', $this->preventStoreCaching(...), 100, 3 );
	}

	public function preventPageCaching(): void {
		if ( is_cart() || is_checkout() ) {
			nocache_headers();
		}
	}

	public function preventStoreCaching( WP_REST_Response $response, WP_REST_Server $server, WP_REST_Request $request ): WP_REST_Response {
		if ( preg_match( '~^/wc/store(?:/v1)?/(?:cart(?:/|$)|checkout(?:/|$)|batch$)~', $request->get_route() ) ) {
			$response->header( 'Cache-Control', 'private, no-store' );
		}
		return $response;
	}

	public function affected( WC_Cart $cart ): bool {
		if ( '1' === WC()->session?->get( self::EXPOSED ) || ! empty( $this->originals[ $cart ] ) ) {
			return true;
		}
		foreach ( $cart->get_cart_contents() as $line ) {
			if ( '1' === ( $line[ self::EXPOSED ] ?? null ) ) {
				return true;
			}
		}
		return false;
	}

	public function invalidate( WC_Cart $cart ): void {
		if ( is_user_logged_in() || $this->affected( $cart ) || $this->input->unsafe() ) {
			WC()->session?->set( 'cart_totals', null );
		}
	}

	public function discardStoredTotals(): void {
		$cart = WC()->cart;
		if ( $cart instanceof WC_Cart && $this->affected( $cart ) ) {
			// Core reloads native prices even if TradeMatrix is subsequently switched off.
			WC()->session?->set( 'cart_totals', null );
		}
	}

	public function calculate( WC_Cart $cart ): void {
		if ( isset( $this->calculating[ $cart ] ) || null === WC()->session ) {
			return;
		}

		$this->calculating[ $cart ] = true;
		unset( $this->reviewPlans[ $cart ] );
		try {
			$this->price( $cart );
		} catch ( Throwable $error ) {
			$this->restoreOriginals( $cart );
			$this->hold();
			$cart->set_cart_contents( self::mark( $cart->get_cart_contents(), self::EXPOSED ) );
		} finally {
			unset( $this->calculating[ $cart ] );
		}
	}

	private function price( WC_Cart $cart ): void {
		$lines = $cart->get_cart_contents();
		if ( ! $lines ) {
			WC()->session->set( self::UNSAFE_QUANTITY, null );
			return;
		}
		if ( $this->input->unsafe() ) {
			WC()->session->set( self::UNSAFE_QUANTITY, '1' );
			$lines = self::mark( $lines, self::UNSAFE_QUANTITY );
			$cart->set_cart_contents( $lines );
		}

		$owner   = (string) WC()->session->get_customer_id();
		$matches = ! $this->input->usesToken() && $owner === (string) get_current_user_id();
		$shopper = $this->shopper->read( $matches );
		$group   = $shopper['group'];
		$prior   = $this->affected( $cart );
		if ( 'retail' === $group && ! $prior ) {
			return;
		}

		$binding   = $shopper['binding'] ?? null;
		$scale     = $binding['decimals'] ?? 2;
		$items     = $this->plan->native( $lines, $scale );
		$decisions = [];
		$hold      = 'unresolved' === $group;
		if ( in_array( $group, [ 'standard', 'vip' ], true ) ) {
			$snapshot = PricingSnapshot::fromStorage( ( new RuleService( Authorization::rules(...) ) )->snapshot() );
			$hold     = 'available' !== $snapshot->state || $snapshot->reviewRequired || null === $binding
				|| $snapshot->epoch !== $shopper['epoch'] || $snapshot->revision !== $shopper['revision'];
			if ( ! $hold && $snapshot->enabled ) {
				$hold = '1' === WC()->session->get( self::UNSAFE_QUANTITY )
					|| in_array( '1', array_column( $lines, self::UNSAFE_QUANTITY ), true );
				if ( ! $hold ) {
					$decisions = $this->plan->decide( $items, $shopper, $snapshot );
					if ( $shopper !== $this->shopper->read( $matches ) || $lines !== $cart->get_cart_contents() ) {
						$hold = true;
						$decisions = [];
					}
				}
			}
		}
		if ( $hold ) {
			$this->hold();
		}

		$replacement = $lines;
		$originals   = [];
		foreach ( $items as $id => $item ) {
			$native   = $item['native']->product;
			$decision = $decisions[ $id ] ?? null;
			$applies  = null !== $decision && 'applied' === $decision->outcome;
			if ( ! $applies && ! $prior ) {
				continue;
			}
			foreach ( $item['quantities'] as $key => $quantity ) {
				$line = $lines[ $key ]['data'];
				if ( ! $line instanceof WC_Product || $line->get_id() !== $native->get_id() ) {
					throw new \UnexpectedValueException( 'The WooCommerce line product identity changed.' );
				}
				$clean = self::nativeClone( $line, $native );
				$replacement[ $key ]['data'] = $clean;
				if ( $applies ) {
					$originals[ $key ] = $clean;
					$adjusted = self::cloneLine( $clean );
					$adjusted->set_price( Money::format( $decision->effectiveMinor, $scale ) );
					$replacement[ $key ]['data'] = $adjusted;
				}
			}
		}
		if ( $originals ) {
			$this->hold();
			$this->originals[ $cart ] = $originals;
		} else {
			unset( $this->originals[ $cart ] );
		}
		$cart->set_cart_contents( $hold || $prior || $originals ? self::mark( $replacement, self::EXPOSED ) : $replacement );
		if ( ! $hold && $originals ) {
			$this->reviewPlans[ $cart ] = [ 'decisions' => $decisions, 'shopper' => $shopper ];
		}
	}

	private function restoreOriginals( WC_Cart $cart ): void {
		$lines = $cart->get_cart_contents();
		foreach ( $this->originals[ $cart ] ?? [] as $key => $product ) {
			if ( isset( $lines[ $key ] ) && $lines[ $key ]['data']->get_id() === $product->get_id() ) {
				$lines[ $key ]['data'] = $product;
			}
		}
		unset( $this->originals[ $cart ] );
		$cart->set_cart_contents( $lines );
	}

	private function hold(): void {
		WC()->session->set( self::EXPOSED, '1' );
	}

	private static function mark( array $lines, string $marker ): array {
		foreach ( $lines as &$line ) {
			$line[ $marker ] = '1';
		}
		return $lines;
	}

	private static function nativeClone( WC_Product $line, WC_Product $native ): WC_Product {
		$copy = self::cloneLine( $line );
		$copy->set_regular_price( $native->get_regular_price( 'edit' ) );
		$copy->set_sale_price( $native->get_sale_price( 'edit' ) );
		$copy->set_date_on_sale_from( $native->get_date_on_sale_from( 'edit' ) );
		$copy->set_date_on_sale_to( $native->get_date_on_sale_to( 'edit' ) );
		$copy->set_price( $native->get_price( 'edit' ) );
		return $copy;
	}

	private static function cloneLine( WC_Product $line ): WC_Product {
		$previous = $line->get_clone_mode();
		$line->set_clone_mode( WC_Data::CLONE_MODE_CACHE );
		try {
			$copy = clone $line;
		} finally {
			$line->set_clone_mode( $previous );
		}
		$copy->set_clone_mode( $previous );
		return $copy;
	}
}
