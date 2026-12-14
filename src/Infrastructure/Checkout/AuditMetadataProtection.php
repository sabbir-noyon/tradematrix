<?php
/**
 * Protect owned WooCommerce historical pricing metadata at native boundaries.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Checkout;

use LogicException;
use WC_Order_Item;
use WC_Order_Item_Product;
use WC_Order_Refund;
use WP_REST_Request;
use WP_REST_Response;

final class AuditMetadataProtection {

	/** @var array{int, string}|null Single exact metadata insertion authorized by the internal writer. */
	private ?array $pendingInsert = null;
	private bool $insertionUsed = false;

	private static ?self $native = null;

	public static function native(): self {
		return self::$native ??= new self();
	}

	public function register(): void {
		add_filter( 'woocommerce_hidden_order_itemmeta', $this->hiddenKeys(...), PHP_INT_MAX );
		add_filter( 'woocommerce_order_item_get_formatted_meta_data', $this->redactFormatted(...), PHP_INT_MAX );
		add_filter( 'woocommerce_privacy_export_order_personal_data_meta', $this->redactExportKeys(...), PHP_INT_MAX );
		add_filter( 'woocommerce_report_orders_export_columns', $this->redactExportKeys(...), PHP_INT_MAX );
		add_filter( 'woocommerce_report_orders_prepare_export_item', $this->redactExportKeys(...), PHP_INT_MAX );
		add_filter( 'woocommerce_webhook_payload', $this->redactWebhook(...), PHP_INT_MAX, 2 );

		foreach ( [
			'woocommerce_rest_prepare_shop_order',
			'woocommerce_rest_prepare_shop_order_refund',
			'woocommerce_rest_prepare_shop_order_object',
			'woocommerce_rest_prepare_shop_order_refund_object',
			'woocommerce_rest_api_v4_orders_item_response',
			'woocommerce_rest_api_v4_refunds_item_response',
		] as $hook ) {
			add_filter( $hook, $this->redactResponse(...), PHP_INT_MAX );
		}
		add_filter( 'rest_request_after_callbacks', $this->redactStoreOrder(...), PHP_INT_MAX, 3 );

		add_filter( 'add_order_item_metadata', $this->guardInsert(...), PHP_INT_MAX, 5 );
		add_filter( 'update_order_item_metadata', $this->guardKeyMutation(...), PHP_INT_MAX, 3 );
		add_filter( 'delete_order_item_metadata', $this->guardKeyMutation(...), PHP_INT_MAX, 3 );
		add_filter( 'update_order_item_metadata_by_mid', $this->guardUpdateById(...), PHP_INT_MAX, 4 );
		add_filter( 'delete_order_item_metadata_by_mid', $this->guardDeleteById(...), PHP_INT_MAX, 2 );
		add_action( 'woocommerce_before_order_item_object_save', $this->stripRefundCopy(...), PHP_INT_MAX );
	}

	/**
	 * Internal insertion for OrderAudit after the caller has proven original
	 * line identity, absence of an audit, and serialized writer ownership.
	 */
	public function persistOriginal( WC_Order_Item_Product $item, string $encoded ): void {
		if ( null !== $this->pendingInsert || $item->get_id() < 1 || '' === $encoded ) {
			throw new LogicException( 'Historical metadata insertion is outside its authorized scope.' );
		}

		$this->pendingInsert = [ $item->get_id(), $encoded ];
		try {
			$item->add_meta_data( OrderAudit::META_KEY, $encoded );
			$item->save_meta_data();
		} finally {
			$this->pendingInsert = null;
			$this->insertionUsed = false;
		}
	}

	public function hiddenKeys( array $keys ): array {
		return in_array( OrderAudit::META_KEY, $keys, true ) ? $keys : [ ...$keys, OrderAudit::META_KEY ];
	}

	public function redactFormatted( mixed $rows ): mixed {
		return is_array( $rows )
			? array_filter(
				$rows,
				static fn ( mixed $row, mixed $key ): bool => ! self::isOwnedKey( $key ) && ! self::isOwnedKey( self::metadataKey( $row ) ),
				ARRAY_FILTER_USE_BOTH
			)
			: $rows;
	}

	public function redactExportKeys( mixed $keys ): mixed {
		return is_array( $keys )
			? array_filter( $keys, static fn ( mixed $key ): bool => ! self::isOwnedKey( $key ), ARRAY_FILTER_USE_KEY )
			: $keys;
	}

	public function redactWebhook( mixed $payload, string $resource ): mixed {
		return 'order' === $resource && is_array( $payload ) ? $this->redactPayload( $payload ) : $payload;
	}

	public function redactResponse( mixed $response ): mixed {
		if ( $response instanceof WP_REST_Response && is_array( $response->get_data() ) ) {
			$response->set_data( $this->redactPayload( $response->get_data() ) );
		}
		return $response;
	}

	public function redactStoreOrder( mixed $response, array $handler, WP_REST_Request $request ): mixed {
		return preg_match( '~\A/wc/store/(?:v1/)?(?:checkout|order)(?:/|\z)~', $request->get_route() )
			? $this->redactResponse( $response )
			: $response;
	}

	public function guardInsert( mixed $check, int $itemId, string $key, mixed $value, bool $unique ): mixed {
		if ( ! self::isOwnedKey( $key ) ) {
			return $check;
		}
		if ( null === $check && ! $unique && ! $this->insertionUsed && OrderAudit::META_KEY === $key
			&& [ $itemId, $value ] === $this->pendingInsert ) {
			$this->insertionUsed = true;
			return null;
		}
		return false;
	}

	public function guardKeyMutation( mixed $check, int $itemId, string $key ): mixed {
		return self::isOwnedKey( $key ) ? false : $check;
	}

	public function guardUpdateById( mixed $check, int $metadataId, mixed $value, string|false $newKey ): mixed {
		return self::isOwnedKey( $newKey ) || $this->isOwnedRow( $metadataId ) ? false : $check;
	}

	public function guardDeleteById( mixed $check, int $metadataId ): mixed {
		return $this->isOwnedRow( $metadataId ) ? false : $check;
	}

	public function stripRefundCopy( WC_Order_Item $item ): void {
		if ( ! $item instanceof WC_Order_Item_Product || 0 !== $item->get_id() ) {
			return;
		}
		$parent = $item->get_order();
		if ( ! $parent instanceof WC_Order_Refund || $parent->get_id() < 1
			|| $parent->get_id() !== $item->get_order_id( 'edit' ) ) {
			return;
		}
		$original = $item->get_meta( '_refunded_item_id', true, 'edit' );
		if ( ( ! is_int( $original ) && ! is_string( $original ) ) || (string) (int) $original !== (string) $original || (int) $original < 1 ) {
			return;
		}

		foreach ( $item->get_meta_data() as $row ) {
			if ( self::isOwnedKey( $row->key ) ) {
				// A refund copy can carry the original's positive metadata ID.
				// Clear both fields so WC_Data::save_meta_data neither writes the copy nor deletes the original.
				$row->id    = null;
				$row->value = null;
			}
		}
	}

	private function isOwnedRow( int $metadataId ): bool {
		$row = get_metadata_by_mid( 'order_item', $metadataId );
		return self::isOwnedKey( $row->meta_key ?? null );
	}

	public static function isOwnedKey( mixed $key ): bool {
		return is_string( $key ) && 0 === strcasecmp( rtrim( $key, ' ' ), OrderAudit::META_KEY );
	}

	private static function metadataKey( mixed $row ): mixed {
		if ( is_array( $row ) ) {
			return $row['key'] ?? null;
		}
		return is_object( $row ) ? ( $row->key ?? null ) : null;
	}

	private function redactPayload( array $data ): array {
		foreach ( $data as $field => $value ) {
			if ( self::isOwnedKey( $field ) ) {
				unset( $data[ $field ] );
			} elseif ( is_array( $value ) ) {
				$metadata = in_array( $field, [ 'meta_data', 'meta', 'item_data' ], true );
				$redacted = $metadata ? $this->redactFormatted( $value ) : $this->redactPayload( $value );
				$data[ $field ] = $metadata && array_is_list( $value ) ? array_values( $redacted ) : $redacted;
			}
		}
		return $data;
	}
}
