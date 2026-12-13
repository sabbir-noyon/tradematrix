<?php

declare(strict_types=1);

/** In-memory WooCommerce CRUD doubles loaded only in isolated audit test processes. */
final class WC_Order_Factory {
	public static array $orders = [];
	public static array $items = [];

	public static function get_order( int $id ): WC_Order|false {
		return isset( self::$orders[ $id ] ) ? clone self::$orders[ $id ] : false;
	}

	public static function get_order_item( int $id ): WC_Order_Item_Product|false {
		return isset( self::$items[ $id ] ) ? clone self::$items[ $id ] : false;
	}
}

final class WC_Order {
	public function __construct(
		private int $id,
		public string $status = 'completed',
		public string $currency = 'USD',
		public bool $includesTax = false
	) {}

	public function get_id(): int {
		return $this->id;
	}

	public function get_type(): string {
		return 'shop_order';
	}

	public function get_status( string $context ): string {
		return $this->status;
	}

	public function get_currency( string $context ): string {
		return $this->currency;
	}

	public function get_prices_include_tax( string $context ): bool {
		return $this->includesTax;
	}
}

final class WC_Order_Item_Product {
	public static array $savedMeta = [];
	public static int $saves = 0;
	public static bool $dropSave = false;
	public static bool $returnVirtualWrite = false;
	private static array $virtualMeta = [];
	private static int $lastMetaId = 100;

	private array $meta = [];

	public function __construct(
		private int $id,
		private int $parent,
		private int $product = 11,
		private int $variation = 12,
		public int $quantity = 2,
		public string $subtotal = '18.00',
		public string $total = '16.00',
		public string $subtotalTax = '1.250',
		public string $totalTax = '1.11',
		public array $taxes = [ 'subtotal' => [ 1 => '1.250012' ], 'total' => [ 1 => '1.110010' ] ]
	) {}

	public function get_id(): int {
		return $this->id;
	}

	public function get_type(): string {
		return 'line_item';
	}

	public function get_order_id( string $context ): int {
		return $this->parent;
	}

	public function get_product_id( string $context ): int {
		return $this->product;
	}

	public function get_variation_id( string $context ): int {
		return $this->variation;
	}

	public function get_quantity( string $context ): int {
		return $this->quantity;
	}

	public function get_subtotal( string $context ): string {
		return $this->subtotal;
	}

	public function get_total( string $context ): string {
		return $this->total;
	}

	public function get_subtotal_tax( string $context ): string {
		return $this->subtotalTax;
	}

	public function get_total_tax( string $context ): string {
		return $this->totalTax;
	}

	public function get_taxes( string $context ): array {
		return $this->taxes;
	}

	public function get_meta_data(): array {
		return $this->meta;
	}

	public function meta_exists( string $key ): bool {
		return in_array( $key, array_column( $this->meta, 'key' ), true );
	}

	public function add_meta_data( string $key, string $value, bool $unique = false ): void {
		if ( $unique ) {
			throw new LogicException( 'Historical evidence must only be added.' );
		}
		$this->meta[] = (object) [ 'id' => null, 'key' => $key, 'value' => $value ];
	}

	public function save_meta_data(): void {
		++self::$saves;
		if ( self::$returnVirtualWrite ) {
			foreach ( $this->meta as $row ) {
				if ( null === ( $row->id ?? null ) ) {
					self::$virtualMeta[ $this->id ][] = (object) [ 'id' => 0, 'key' => $row->key, 'value' => $row->value ];
				}
			}
			return;
		}
		if ( ! self::$dropSave ) {
			foreach ( $this->meta as $row ) {
				$row->id ??= ++self::$lastMetaId;
			}
			self::$savedMeta[ $this->id ] = $this->meta;
		}
	}

	public function read_meta_data( bool $forceRead ): void {
		$this->meta = array_merge( self::$savedMeta[ $this->id ] ?? [], self::$virtualMeta[ $this->id ] ?? [] );
	}
}
