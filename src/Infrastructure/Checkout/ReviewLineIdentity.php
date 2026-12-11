<?php
/**
 * Correlate native order line items with the reviewed cart lines.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Checkout;

use InvalidArgumentException;
use UnexpectedValueException;
use SabbirTechLabs\TradeMatrix\Domain\Checkout\NativeAmount;
use WC_Order;
use WC_Order_Item_Product;

final class ReviewLineIdentity {

	private const KEY = '_tmx_checkout_line_v1';

	public static function record( WC_Order_Item_Product $item, string $cartKey ): void {
		$item->update_meta_data( self::KEY, self::digest( $cartKey ) );
	}

	public static function assertMatches( WC_Order $order, array $cartLines, int $scale ): void {
		$expected = [];
		foreach ( $cartLines as $key => $line ) {
			$expected[ self::digest( $key ) ] = self::fields( $line[0], $line[1], $line[2], $line[3], $line[4], $scale );
		}
		$observed = [];
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				throw new UnexpectedValueException( 'The native order contains an invalid checkout line.' );
			}
			$hash = $item->get_meta( self::KEY, true, 'edit' );
			if ( ! is_string( $hash ) || isset( $observed[ $hash ] ) ) {
				throw new UnexpectedValueException( 'The native order contains a duplicate or invalid checkout identity.' );
			}
			$observed[ $hash ] = self::fields(
				$item->get_product_id( 'edit' ), $item->get_variation_id( 'edit' ), $item->get_quantity( 'edit' ),
				$item->get_subtotal( 'edit' ), $item->get_total( 'edit' ), $scale
			);
		}
		ksort( $expected, SORT_STRING );
		ksort( $observed, SORT_STRING );
		if ( $observed !== $expected ) {
			throw new UnexpectedValueException( 'The native order lines do not match the reviewed cart keys.' );
		}
	}

	private static function fields( mixed $product, mixed $variation, mixed $quantity, mixed $subtotal, mixed $total, int $scale ): array {
		return [
			(string) $product, (string) $variation, (string) $quantity,
			NativeAmount::minor( is_float( $subtotal ) ? wc_format_decimal( $subtotal, false, true ) : (string) $subtotal, $scale ),
			NativeAmount::minor( is_float( $total ) ? wc_format_decimal( $total, false, true ) : (string) $total, $scale ),
		];
	}

	private static function digest( string $key ): string {
		if ( '' === $key || strlen( $key ) > 128 ) {
			throw new InvalidArgumentException( 'Invalid native cart line identity.' );
		}
		return hash( 'sha256', "tmx-checkout-line-v1\0" . $key );
	}
}
