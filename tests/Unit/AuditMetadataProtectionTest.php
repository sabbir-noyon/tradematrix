<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use SabbirTechLabs\TradeMatrix\Infrastructure\Checkout\AuditMetadataProtection;
use SabbirTechLabs\TradeMatrix\Infrastructure\Checkout\OrderAudit;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AuditMetadataProtectionTest extends TestCase {

	protected function setUp(): void {
		require_once dirname( __DIR__ ) . '/Support/AuditProtectionFixtures.php';
	}

	#[DataProvider('nativeResponseHooks')]
	public function testOrdinaryWooRestResponsesRedactMetadataWithoutChangingNativeData( string $hook ): void {
		$protection = new AuditMetadataProtection();
		$protection->register();
		[$filter, $priority, $arguments] = AuditProtectionFixtures::$filters[ $hook ];
		$response = new WP_REST_Response( $this->payload(), 201, [ 'X-Foo' => 'stable' ] );

		self::assertSame( PHP_INT_MAX, $priority );
		self::assertSame( 1, $arguments );
		self::assertSame( $response, $filter( $response ) );
		self::assertSame( 201, $response->status );
		self::assertSame( [ 'X-Foo' => 'stable' ], $response->headers );
		self::assertSame( $this->redacted(), $response->get_data() );
	}

	public function testStoreRedactsOnlyOrderResponseRoutes(): void {
		$protection = new AuditMetadataProtection();
		$protection->register();
		[$filter] = AuditProtectionFixtures::$filters['rest_request_after_callbacks'];

		foreach ( [ '/wc/store/v1/order/3', '/wc/store/v1/checkout', '/wc/store/v1/checkout/3' ] as $route ) {
			$response = new WP_REST_Response( $this->payload() );
			self::assertSame( $this->redacted(), $filter( $response, [], new WP_REST_Request( $route ) )->get_data() );
		}
		$response = new WP_REST_Response( $this->payload() );
		self::assertEquals( $this->payload(), $filter( $response, [], new WP_REST_Request( '/wc/store/v1/cart' ) )->get_data() );
	}

	public function testWebhookExportAndFormattedReadersKeepOnlyUnrelatedMetadata(): void {
		$protection = new AuditMetadataProtection();
		$protection->register();
		[$webhook] = AuditProtectionFixtures::$filters['woocommerce_webhook_payload'];
		[$export] = AuditProtectionFixtures::$filters['woocommerce_privacy_export_order_personal_data_meta'];
		[$csvColumns] = AuditProtectionFixtures::$filters['woocommerce_report_orders_export_columns'];
		[$csvItem] = AuditProtectionFixtures::$filters['woocommerce_report_orders_prepare_export_item'];
		[$format] = AuditProtectionFixtures::$filters['woocommerce_order_item_get_formatted_meta_data'];
		[$hidden] = AuditProtectionFixtures::$filters['woocommerce_hidden_order_itemmeta'];

		self::assertSame( $this->redacted(), $webhook( $this->payload(), 'order' ) );
		self::assertEquals( $this->payload(), $webhook( $this->payload(), 'product' ) );
		$exported = [ OrderAudit::META_KEY => 'Hide', 'other' => 'Keep' ];
		self::assertSame( [ 'other' => 'Keep' ], $export( $exported ) );
		self::assertSame( [ 'other' => 'Keep' ], $csvColumns( $exported ) );
		self::assertSame( [ 'other' => 'Keep' ], $csvItem( $exported ) );
		$other = (object) [ 'key' => 'other', 'value' => 'keep' ];
		self::assertSame( [ 72 => $other ], $format( [ 55 => (object) [ 'key' => OrderAudit::META_KEY ], 72 => $other ] ) );
		self::assertSame( [ 'other', OrderAudit::META_KEY ], $hidden( $hidden( [ 'other' ] ) ) );
	}

	public function testMetadataGuardsBlockAddsChangesAndRenamesInBothDirections(): void {
		$protection = new AuditMetadataProtection();
		$protection->register();
		AuditProtectionFixtures::$nativeRows = [
			55 => (object) [ 'meta_key' => OrderAudit::META_KEY ],
			56 => (object) [ 'meta_key' => 'owner_notes' ],
		];
		[$insert] = AuditProtectionFixtures::$filters['add_order_item_metadata'];
		[$update] = AuditProtectionFixtures::$filters['update_order_item_metadata'];
		[$delete] = AuditProtectionFixtures::$filters['delete_order_item_metadata'];
		[$updateId] = AuditProtectionFixtures::$filters['update_order_item_metadata_by_mid'];
		[$deleteId] = AuditProtectionFixtures::$filters['delete_order_item_metadata_by_mid'];

		self::assertFalse( $insert( null, 12, OrderAudit::META_KEY, 'payload', false ) );
		self::assertFalse( $insert( null, 12, '_TMX_PRICING_V1 ', 'payload', false ) );
		self::assertFalse( $update( null, 12, OrderAudit::META_KEY ) );
		self::assertFalse( $delete( null, 0, OrderAudit::META_KEY ) );
		self::assertFalse( $updateId( null, 55, 'new', 'owner_notes' ) );
		self::assertFalse( $updateId( null, 56, 'new', OrderAudit::META_KEY ) );
		self::assertFalse( $updateId( null, 55, 'new', false ) );
		self::assertFalse( $deleteId( null, 55 ) );
		self::assertNull( $updateId( null, 56, 'new', false ) );
		self::assertSame( true, $deleteId( true, 56 ) );
		self::assertSame( 123, $insert( 123, 12, 'owner_notes', 'payload', false ) );
	}

	public function testOriginalInsertionConsumesExactlyOneMatchingWriteAndOnlyInScope(): void {
		$protection = new AuditMetadataProtection();
		$item = new WC_Order_Item_Product( 22, new stdClass(), 12 );
		$item->onSave = function ( int $id, string $key, string $value ) use ( $protection ): void {
			self::assertFalse( $protection->guardInsert( null, $id + 1, $key, $value, false ) );
			self::assertFalse( $protection->guardInsert( null, $id, $key, $value . 'stale', false ) );
			self::assertFalse( $protection->guardInsert( null, $id, $key, $value, true ) );
			self::assertNull( $protection->guardInsert( null, $id, $key, $value, false ) );
			self::assertFalse( $protection->guardInsert( null, $id, $key, $value, false ) );
		};
		$protection->persistOriginal( $item, 'immutable' );
		self::assertFalse( $protection->guardInsert( null, 22, OrderAudit::META_KEY, 'immutable', false ) );
	}

	public function testFailedInsertionClearsUnconsumedAuthority(): void {
		$protection = new AuditMetadataProtection();
		$item = new WC_Order_Item_Product( 22, new stdClass(), 12 );
		$item->onSave = static function (): never {
			throw new RuntimeException( 'Unrelated native error.' );
		};
		try {
			$protection->persistOriginal( $item, 'immutable' );
			self::fail( 'Expected the fixture save to stop.' );
		} catch ( RuntimeException $error ) {
			self::assertSame( 'Unrelated native error.', $error->getMessage() );
		}
		self::assertFalse( $protection->guardInsert( null, 22, OrderAudit::META_KEY, 'immutable', false ) );
	}

	public function testNewRefundCopyDiscardsOnlyOwnedValueAndItsOriginalMetaId(): void {
		$protection = new AuditMetadataProtection();
		$protection->register();
		[$hook] = AuditProtectionFixtures::$actions['woocommerce_before_order_item_object_save'];
		$original = (object) [ 'id' => 55, 'key' => OrderAudit::META_KEY, 'value' => 'held evidence' ];
		$copy = clone $original;
		$other = (object) [ 'id' => 56, 'key' => 'other', 'value' => 'keep' ];
		$item = new WC_Order_Item_Product( 0, new WC_Order_Refund( 17 ), 17, '22', [ $copy, $other ] );

		$hook( $item );

		self::assertNull( $copy->id );
		self::assertNull( $copy->value );
		self::assertSame( 55, $original->id );
		self::assertSame( 'held evidence', $original->value );
		self::assertSame( 56, $other->id );
		self::assertSame( 'keep', $other->value );
	}

	#[DataProvider('otherLines')]
	public function testRefundHookPreservesAllOtherAuditRows( int $lineId, int $linkedRefundId, bool $refund, mixed $originalLine ): void {
		$protection = new AuditMetadataProtection();
		$row = (object) [ 'id' => 55, 'key' => OrderAudit::META_KEY, 'value' => 'original' ];
		$order = $refund ? new WC_Order_Refund( 17 ) : new stdClass();
		$protection->stripRefundCopy( new WC_Order_Item_Product( $lineId, $order, $linkedRefundId, $originalLine, [ $row ] ) );
		self::assertSame( 55, $row->id );
		self::assertSame( 'original', $row->value );
	}

	public static function nativeResponseHooks(): iterable {
		foreach ( [
			'woocommerce_rest_prepare_shop_order',
			'woocommerce_rest_prepare_shop_order_refund',
			'woocommerce_rest_prepare_shop_order_object',
			'woocommerce_rest_prepare_shop_order_refund_object',
			'woocommerce_rest_api_v4_orders_item_response',
			'woocommerce_rest_api_v4_refunds_item_response',
		] as $hook ) {
			yield $hook => [ $hook ];
		}
	}

	public static function otherLines(): iterable {
		yield 'existing refund line' => [ 22, 17, true, 12 ];
		yield 'no linked refund' => [ 0, 18, true, 12 ];
		yield 'no original item' => [ 0, 17, true, 0 ];
		yield 'unpersisted parent association' => [ 0, 0, true, 12 ];
		yield 'ordinary new order item' => [ 0, 17, false, 12 ];
	}

	private function payload(): array {
		return [
			'id' => 33,
			'line_items' => [
				[
					'total' => '16.00',
					'meta_data' => [
						(object) [ 'key' => OrderAudit::META_KEY, 'value' => 'audit' ],
						[ 'key' => 'other', 'value' => [ 'meta' => 'unchanged' ] ],
					],
					'item_data' => [ [ 'key' => OrderAudit::META_KEY, 'value' => 'audit' ] ],
				],
			],
			'meta' => [ OrderAudit::META_KEY => 'audit', 'other' => 'keep' ],
		];
	}

	private function redacted(): array {
		return [
			'id' => 33,
			'line_items' => [
				[
					'total' => '16.00',
					'meta_data' => [ [ 'key' => 'other', 'value' => [ 'meta' => 'unchanged' ] ] ],
					'item_data' => [],
				],
			],
			'meta' => [ 'other' => 'keep' ],
		];
	}
}
