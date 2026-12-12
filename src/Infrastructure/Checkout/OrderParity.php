<?php
/**
 * Compare native order fields with the reviewed native cart.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Checkout;

use InvalidArgumentException;
use SabbirTechLabs\TradeMatrix\Domain\Checkout\NativeAmount;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\Quantity;
use UnexpectedValueException;
use WC_Cart;
use WC_Order;
use WC_Order_Item_Coupon;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;
use WC_Shipping_Rate;

final class OrderParity {

	/** Resolve the same selected rates that WooCommerce copies to checkout orders. */
	public function fromNativeCart( WC_Cart $cart, string $currency, int $scale ): array {
		$rates = [];
		if ( $cart->needs_shipping() ) {
			$chosen = WC()->session?->get( 'chosen_shipping_methods' );
			$packages = WC()->shipping()->get_packages();
			if ( ! is_array( $chosen ) || [] === $packages ) {
				throw new InvalidArgumentException( 'Native checkout shipping is incomplete.' );
			}
			foreach ( $packages as $index => $package ) {
				$key = $chosen[ $index ] ?? null;
				$rate = is_string( $key ) ? ( $package['rates'][ $key ] ?? null ) : null;
				if ( ! $rate instanceof WC_Shipping_Rate ) {
					throw new InvalidArgumentException( 'Native checkout shipping is incomplete.' );
				}
				$rates[] = $rate;
			}
		}
		return $this->fromCart( $cart, $currency, $scale, $rates );
	}

	/** Capture server-owned amounts immediately after native cart calculation. */
	public function fromCart( WC_Cart $cart, string $currency, int $scale, array $selectedRates = [] ): array {
		$lines = [];
		foreach ( $cart->get_cart_contents() as $line ) {
			$lines[] = self::line(
				$line['product_id'] ?? null,
				$line['variation_id'] ?? null,
				$line['quantity'] ?? null,
				$line['line_subtotal'] ?? null,
				$line['line_total'] ?? null,
				$line['line_tax_data'] ?? null
			);
		}
		$coupons = [];
		foreach ( $cart->get_applied_coupons() as $code ) {
			$coupons[] = self::record( [ $code, self::decimal( $cart->get_coupon_discount_amount( $code ) ), self::decimal( $cart->get_coupon_discount_tax_amount( $code ) ) ] );
		}
		$fees = [];
		foreach ( $cart->get_fees() as $fee ) {
			$fees[] = self::record( [ $fee->name, self::decimal( $fee->total ), self::taxes( $fee->tax_data ) ] );
		}
		$shipping = [];
		foreach ( $selectedRates as $rate ) {
			if ( ! $rate instanceof WC_Shipping_Rate ) {
				throw new InvalidArgumentException( 'Invalid selected native shipping rate.' );
			}
			$shipping[] = self::record( [ $rate->get_method_id(), (int) $rate->get_instance_id(), self::decimal( $rate->get_cost() ), self::taxes( $rate->get_taxes() ) ] );
		}
		return self::projection( $cart, $currency, $scale, wc_prices_include_tax(), compact( 'lines', 'coupons', 'fees', 'shipping' ) );
	}

	/** Validate native CRUD fields without writing to the order. */
	public function assertMatches( WC_Order $order, array $reviewed, int $scale ): void {
		$lines = [];
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				throw new InvalidArgumentException( 'Invalid native order line.' );
			}
			$lines[] = self::line(
				$item->get_product_id( 'edit' ),
				$item->get_variation_id( 'edit' ),
				$item->get_quantity( 'edit' ),
				$item->get_subtotal( 'edit' ),
				$item->get_total( 'edit' ),
				$item->get_taxes( 'edit' )
			);
		}
		$coupons = [];
		foreach ( $order->get_items( 'coupon' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Coupon ) {
				throw new InvalidArgumentException( 'Invalid native order coupon.' );
			}
			$coupons[] = self::record( [ $item->get_code( 'edit' ), self::decimal( $item->get_discount( 'edit' ) ), self::decimal( $item->get_discount_tax( 'edit' ) ) ] );
		}
		$fees = [];
		foreach ( $order->get_items( 'fee' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Fee ) {
				throw new InvalidArgumentException( 'Invalid native order fee.' );
			}
			$fees[] = self::record( [ $item->get_name( 'edit' ), self::decimal( $item->get_total( 'edit' ) ), self::taxes( $item->get_taxes( 'edit' )['total'] ?? null ) ] );
		}
		$shipping = [];
		foreach ( $order->get_items( 'shipping' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Shipping ) {
				throw new InvalidArgumentException( 'Invalid native order shipping line.' );
			}
			$shipping[] = self::record( [ $item->get_method_id( 'edit' ), (int) $item->get_instance_id( 'edit' ), self::decimal( $item->get_total( 'edit' ) ), self::taxes( $item->get_taxes( 'edit' )['total'] ?? null ) ] );
		}
		$actual = self::projection( $order, $order->get_currency( 'edit' ), $scale, $order->get_prices_include_tax( 'edit' ), compact( 'lines', 'coupons', 'fees', 'shipping' ) );
		if ( $reviewed !== $actual ) {
			throw new UnexpectedValueException( 'The native order differs from the reviewed cart.' );
		}
	}

	private static function projection( WC_Cart|WC_Order $source, string $currency, int $scale, bool $inclusive, array $items ): array {
		if ( ! $items['lines'] || ! preg_match( '/\A[A-Z]{3}\z/', $currency ) ) {
			throw new InvalidArgumentException( 'Incomplete native order materials.' );
		}
		// A multiset retains split lines but does not depend on Woo's internal item IDs or iteration order.
		foreach ( $items as &$records ) {
			sort( $records, SORT_STRING );
		}
		unset( $records );
		$args = $source instanceof WC_Order ? [ 'edit' ] : [];
		return [
			'currency' => $currency,
			'scale' => $scale,
			'inclusive' => $inclusive,
			'items' => $items,
			'payable' => NativeAmount::minor( self::decimal( $source->get_total( 'edit' ) ), $scale ),
			'shipping' => self::decimal( $source->get_shipping_total( ...$args ) ),
			'shipping_tax' => self::decimal( $source->get_shipping_tax( ...$args ) ),
			'discount' => self::decimal( $source->get_discount_total( ...$args ) ),
			'discount_tax' => self::decimal( $source->get_discount_tax( ...$args ) ),
			'tax' => self::decimal( $source->get_total_tax( ...$args ) ),
		];
	}

	private static function line( mixed $product, mixed $variation, mixed $quantity, mixed $subtotal, mixed $total, mixed $taxes ): string {
		if ( ! is_int( $product ) || $product < 1 || ! is_int( $variation ) || $variation < 0
			|| ! Quantity::isSupported( $quantity ) || ! is_array( $taxes ) ) {
			throw new InvalidArgumentException( 'Invalid native line identity or quantity.' );
		}

		return self::record( [ $product, $variation, $quantity, self::decimal( $subtotal ), self::decimal( $total ),
			self::taxes( $taxes['subtotal'] ?? null ), self::taxes( $taxes['total'] ?? null ) ] );
	}

	private static function record( array $fields ): string {
		return json_encode( $fields, JSON_THROW_ON_ERROR );
	}

	private static function taxes( mixed $parts ): array {
		if ( ! is_array( $parts ) ) {
			throw new InvalidArgumentException( 'Native tax breakdown is missing.' );
		}
		$parts = array_map( self::decimal(...), $parts );
		ksort( $parts, SORT_STRING );
		return $parts;
	}

	private static function decimal( mixed $value ): string {
		if ( is_float( $value ) && is_finite( $value ) ) {
			$value = wc_format_decimal( $value, false, true );
		} elseif ( is_int( $value ) ) {
			$value = (string) $value;
		}
		if ( ! is_string( $value ) || ! preg_match( '/\A-?(?:0|[1-9][0-9]{0,18})(?:\.[0-9]{1,12})?\z/', $value ) ) {
			throw new InvalidArgumentException( 'Invalid native order amount.' );
		}
		if ( str_contains( $value, '.' ) ) {
			$value = rtrim( rtrim( $value, '0' ), '.' );
		}
		return '-0' === $value ? '0' : $value;
	}
}
