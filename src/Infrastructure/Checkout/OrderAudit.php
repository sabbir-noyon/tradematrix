<?php
/**
 * Persist historical pricing evidence using WooCommerce order-item CRUD.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Checkout;

use InvalidArgumentException;
use JsonException;
use SabbirTechLabs\TradeMatrix\Domain\Checkout\HistoricalPriceAudit;
use SabbirTechLabs\TradeMatrix\Domain\RuleDefinition;
use UnexpectedValueException;
use WC_Order;
use WC_Order_Factory;
use WC_Order_Item_Product;

final class OrderAudit {

	public const META_KEY = '_tmx_pricing_v1';

	private const NATIVE_FIELDS = [ 'subtotal', 'total', 'subtotal_tax', 'total_tax', 'taxes' ];
	private const MAX_BYTES = 16384;

	/**
	 * Store one original line decision after the caller has independently verified
	 * final checkout authority and native order parity, then serialized all audit writers for this order.
	 * An exact retry performs no write. A competing or inconsistent value fails closed.
	 */
	public function writeOnce( WC_Order $order, WC_Order_Item_Product $item, HistoricalPriceAudit $audit ): void {
		[ $persistedOrder, $persistedItem ] = $this->originalLine( $order, $item );
		$existing = $this->stored( $persistedItem );
		if ( null !== $existing ) {
			if ( $existing['pricing']->fields() !== $audit->fields() ) {
				throw new UnexpectedValueException( 'Historical pricing evidence is already present.' );
			}
			return;
		}

		$fields = $audit->fields();
		$native = self::captureNative( $persistedItem );
		if ( ! in_array( $persistedOrder->get_status( 'edit' ), [ 'processing', 'completed' ], true )
			|| $fields['currency'] !== $persistedOrder->get_currency( 'edit' )
			|| $fields['catalog_prices_include_tax'] !== $persistedOrder->get_prices_include_tax( 'edit' )
			|| $this->lineIdentity( $item ) !== $this->lineIdentity( $persistedItem )
			|| self::captureNative( $item ) !== $native
			|| [ $fields['product_id'], $fields['variation_id'], $fields['line_quantity'] ] !== $this->lineIdentity( $persistedItem ) ) {
			throw new UnexpectedValueException( 'Historical pricing evidence does not match the original line.' );
		}

		$encoded = self::encode( $persistedItem, $audit, $native );
		if ( strlen( $encoded ) > self::MAX_BYTES ) {
			throw new UnexpectedValueException( 'Historical pricing evidence exceeds its storage limit.' );
		}

		AuditMetadataProtection::native()->persistOriginal( $persistedItem, $encoded );
		[ $savedOrder, $savedItem ] = $this->originalLine( $order, $item );
		$saved = $this->stored( $savedItem );
		if ( null === $saved || $saved['pricing']->fields() !== $fields || $saved['native_line'] !== $native
			|| $savedOrder->get_currency( 'edit' ) !== $persistedOrder->get_currency( 'edit' )
			|| $savedOrder->get_prices_include_tax( 'edit' ) !== $persistedOrder->get_prices_include_tax( 'edit' )
			|| $this->lineIdentity( $savedItem ) !== $this->lineIdentity( $persistedItem )
			|| self::captureNative( $savedItem ) !== $native ) {
			throw new UnexpectedValueException( 'Historical pricing evidence did not persist as expected.' );
		}
	}

	/** @return array{pricing: HistoricalPriceAudit, native_line: array}|null Original evidence, independent of current line amounts. */
	public function read( WC_Order $order, WC_Order_Item_Product $item ): ?array {
		[, $persistedItem] = $this->originalLine( $order, $item );
		return $this->stored( $persistedItem );
	}

	private function originalLine( WC_Order $order, WC_Order_Item_Product $item ): array {
		if ( $order->get_id() < 1 || $item->get_id() < 1 || 'shop_order' !== $order->get_type()
			|| 'line_item' !== $item->get_type() || $item->get_order_id( 'edit' ) !== $order->get_id() ) {
			throw new UnexpectedValueException( 'Historical pricing evidence requires an original order line.' );
		}

		$persistedOrder = WC_Order_Factory::get_order( $order->get_id() );
		$persistedItem  = WC_Order_Factory::get_order_item( $item->get_id() );
		if ( ! $persistedOrder instanceof WC_Order || $persistedOrder->get_id() !== $order->get_id()
			|| 'shop_order' !== $persistedOrder->get_type() || ! $persistedItem instanceof WC_Order_Item_Product
			|| $persistedItem->get_id() !== $item->get_id() || 'line_item' !== $persistedItem->get_type()
			|| $persistedItem->get_order_id( 'edit' ) !== $persistedOrder->get_id() ) {
			throw new UnexpectedValueException( 'Historical pricing evidence requires an original order line.' );
		}

		$persistedItem->read_meta_data( true );
		if ( $persistedItem->meta_exists( '_refunded_item_id' ) ) {
			throw new UnexpectedValueException( 'Historical pricing evidence requires an original order line.' );
		}
		return [ $persistedOrder, $persistedItem ];
	}

	private function lineIdentity( WC_Order_Item_Product $item ): array {
		$variation = $item->get_variation_id( 'edit' );
		return [ (string) $item->get_product_id( 'edit' ), 0 === $variation ? null : (string) $variation, $item->get_quantity( 'edit' ) ];
	}

	private static function captureNative( WC_Order_Item_Product $item ): array {
		return self::validateNative( [
			'subtotal'     => $item->get_subtotal( 'edit' ),
			'total'        => $item->get_total( 'edit' ),
			'subtotal_tax' => $item->get_subtotal_tax( 'edit' ),
			'total_tax'    => $item->get_total_tax( 'edit' ),
			'taxes'        => $item->get_taxes( 'edit' ),
		] );
	}

	private static function validateNative( array $native ): array {
		RuleDefinition::exactKeys( $native, self::NATIVE_FIELDS );
		if ( ! is_array( $native['taxes'] ) ) {
			throw new InvalidArgumentException( 'Historical evidence has invalid native taxes.' );
		}
		RuleDefinition::exactKeys( $native['taxes'], [ 'subtotal', 'total' ] );

		return [
			'subtotal'     => self::exactDecimal( $native['subtotal'], false ),
			'total'        => self::exactDecimal( $native['total'], false ),
			'subtotal_tax' => self::exactDecimal( $native['subtotal_tax'], true ),
			'total_tax'    => self::exactDecimal( $native['total_tax'], true ),
			'taxes'        => [
				'subtotal' => self::taxRates( $native['taxes']['subtotal'] ),
				'total'    => self::taxRates( $native['taxes']['total'] ),
			],
		];
	}

	private static function taxRates( mixed $rates ): array {
		if ( ! is_array( $rates ) ) {
			throw new InvalidArgumentException( 'Historical evidence has invalid native taxes.' );
		}
		$validated = [];
		foreach ( $rates as $id => $amount ) {
			$validated[ RuleDefinition::positiveId( (string) $id ) ] = self::exactDecimal( $amount, true );
		}
		ksort( $validated, SORT_STRING );
		return $validated;
	}

	/**
	 * Keep the native scale intact, including fractional tax digits beyond the
	 * store precision. Original line subtotal and total cannot be negative.
	 */
	private static function exactDecimal( mixed $value, bool $signed ): string {
		if ( ! is_string( $value ) || ! preg_match( '/\A-?(?:0|[1-9][0-9]{0,18})(?:\.[0-9]{1,12})?\z/', $value )
			|| ( ! $signed && str_starts_with( $value, '-' ) ) ) {
			throw new InvalidArgumentException( 'Historical evidence has an invalid native amount.' );
		}
		return $value;
	}

	private static function encode( WC_Order_Item_Product $item, HistoricalPriceAudit $audit, array $native ): string {
		return json_encode( [
			'order_id'    => $item->get_order_id( 'edit' ),
			'item_id'     => $item->get_id(),
			'pricing'     => $audit->fields(),
			'native_line' => $native,
		], JSON_THROW_ON_ERROR );
	}

	/** @return array{pricing: HistoricalPriceAudit, native_line: array}|null */
	private function stored( WC_Order_Item_Product $item ): ?array {
		$rows = [];
		foreach ( $item->get_meta_data() as $row ) {
			if ( AuditMetadataProtection::isOwnedKey( $row->key ) ) {
				// Aliases and WooCommerce's virtual metadata rows cannot stand in for stored evidence.
				if ( self::META_KEY !== $row->key || ! is_int( $row->id ?? null ) || $row->id < 1 ) {
					throw new UnexpectedValueException( 'Stored historical pricing evidence is inconsistent.' );
				}
				$rows[] = $row->value;
			}
		}
		if ( [] === $rows ) {
			return null;
		}

		try {
			if ( 1 !== count( $rows ) || ! is_string( $rows[0] ) || strlen( $rows[0] ) > self::MAX_BYTES ) {
				throw new InvalidArgumentException();
			}
			$data = json_decode( $rows[0], true, 8, JSON_THROW_ON_ERROR );
			if ( ! is_array( $data ) ) {
				throw new InvalidArgumentException();
			}
			RuleDefinition::exactKeys( $data, [ 'order_id', 'item_id', 'pricing', 'native_line' ] );
			if ( $data['order_id'] !== $item->get_order_id( 'edit' ) || $data['item_id'] !== $item->get_id()
				|| ! is_array( $data['pricing'] ) || ! is_array( $data['native_line'] ) ) {
				throw new InvalidArgumentException();
			}
			$audit  = HistoricalPriceAudit::fromStorage( $data['pricing'] );
			$native = self::validateNative( $data['native_line'] );
			if ( $rows[0] !== self::encode( $item, $audit, $native ) ) {
				throw new InvalidArgumentException();
			}
			return [ 'pricing' => $audit, 'native_line' => $native ];
		} catch ( InvalidArgumentException | JsonException $error ) {
			throw new UnexpectedValueException( 'Stored historical pricing evidence is inconsistent.' );
		}
	}
}
