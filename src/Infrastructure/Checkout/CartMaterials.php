<?php
/**
 * Capture coherent native cart totals after WooCommerce has calculated them.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Checkout;

use InvalidArgumentException;
use SabbirTechLabs\TradeMatrix\Domain\Checkout\MaterialDigest;
use SabbirTechLabs\TradeMatrix\Domain\Checkout\NativeAmount;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\Money;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\PricingDecision;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\Quantity;
use WC_Cart;
use WC_Product;

final class CartMaterials {

	public function digest( WC_Cart $cart, array $decisions, array $shippingMethods, string $currency, int $scale ): string {
		$lines = [];
		$quantities = [];
		foreach ( $cart->get_cart_contents() as $key => $line ) {
			$product = $line['data'] ?? null;
			$item = (string) ( ( $line['variation_id'] ?? 0 ) ?: ( $line['product_id'] ?? 0 ) );
			$decision = $decisions[ $item ] ?? null;
			$quantity = $line['quantity'] ?? null;
			if ( ! is_string( $key ) || ! $product instanceof WC_Product || (string) $product->get_id() !== $item
				|| ! $decision instanceof PricingDecision || $decision->context->purchasableItemId() !== $item
				|| $decision->context->productId !== (string) ( $line['product_id'] ?? 0 )
				|| $decision->context->decimals !== $scale || $decision->context->currency !== $currency
				|| ! Quantity::isSupported( $quantity ) || null === $decision->effectiveMinor
				|| NativeAmount::minor( $product->get_price( 'edit' ), $scale ) !== (string) $decision->effectiveMinor ) {
				throw new InvalidArgumentException( 'The native cart line does not match its pricing decision.' );
			}
			$quantities[ $item ] = Money::checkedAdd( $quantities[ $item ] ?? 0, $quantity );
			$lines[ $key ] = [
				$decision->context->productId, $decision->context->variationId,
				$quantity, $decision->context->quantity, $decision->context->group,
				$decision->baseMinor, $decision->effectiveMinor,
				$decision->winner['rule_id'] ?? null, $decision->winner['rule_version'] ?? null,
				$decision->outcome, $decision->reason, $product->get_tax_class(),
				self::decimalTree( $line['line_subtotal'] ?? null ),
				self::decimalTree( $line['line_total'] ?? null ),
				self::decimalTree( $line['line_tax_data'] ?? null ),
			];
		}
		foreach ( $quantities as $item => $quantity ) {
			if ( $decisions[ $item ]->context->quantity !== $quantity ) {
				throw new InvalidArgumentException( 'The native cart has different aggregate quantities.' );
			}
		}

		$totals = [
			'cart'     => self::decimalTree( $cart->get_totals() ),
			'payable'  => NativeAmount::minor( self::decimalTree( $cart->get_total( 'edit' ) ), $scale ),
			'discount' => self::decimalTree( $cart->get_coupon_discount_totals() ),
			'tax'      => self::decimalTree( $cart->get_coupon_discount_tax_totals() ),
			'shipping' => $shippingMethods,
			'fees'     => [],
		];
		foreach ( $cart->get_fees() as $fee ) {
			$totals['fees'][ $fee->id ] = self::decimalTree( [ $fee->total, $fee->tax, $fee->tax_data ] );
		}
		return MaterialDigest::fromCart( $currency, $scale, wc_prices_include_tax(), $lines, $totals );
	}

	private static function decimalTree( mixed $value ): mixed {
		if ( is_array( $value ) ) {
			return array_map( self::decimalTree(...), $value );
		}
		if ( is_float( $value ) && is_finite( $value ) ) {
			$value = wc_format_decimal( $value, false, true );
		} elseif ( is_int( $value ) ) {
			$value = (string) $value;
		}
		if ( ! is_string( $value ) || ! preg_match( '/\A-?(?:0|[1-9][0-9]{0,18})(?:\.[0-9]{1,12})?\z/', $value ) ) {
			throw new InvalidArgumentException( 'A native cart amount is missing or invalid.' );
		}
		if ( str_contains( $value, '.' ) ) {
			$value = rtrim( rtrim( $value, '0' ), '.' );
		}
		return '-0' === $value ? '0' : $value;
	}
}
