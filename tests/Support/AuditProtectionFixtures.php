<?php

declare(strict_types=1);

/** Hook and WooCommerce metadata doubles for isolated audit-protection tests. */
final class AuditProtectionFixtures {
	public static array $filters = [];
	public static array $actions = [];
	public static array $nativeRows = [];
}

function add_filter( string $name, callable $filter, int $priority = 10, int $accepted = 1 ): void {
	AuditProtectionFixtures::$filters[ $name ] = [ $filter, $priority, $accepted ];
}

function add_action( string $name, callable $action, int $priority = 10, int $accepted = 1 ): void {
	AuditProtectionFixtures::$actions[ $name ] = [ $action, $priority, $accepted ];
}

function get_metadata_by_mid( string $type, int $id ): object|false {
	if ( 'order_item' !== $type ) {
		throw new LogicException( 'Unexpected metadata storage.' );
	}
	return AuditProtectionFixtures::$nativeRows[ $id ] ?? false;
}

class WC_Order_Item {}

final class WC_Order_Refund {
	public function __construct( private int $id ) {}

	public function get_id(): int {
		return $this->id;
	}
}

final class WC_Order_Item_Product extends WC_Order_Item {
	public ?Closure $onSave = null;
	public array $pending = [];

	public function __construct(
		private int $id,
		private object $parent,
		private int $orderId,
		private mixed $originalItemId = null,
		public array $rows = []
	) {}

	public function get_id(): int {
		return $this->id;
	}

	public function get_order(): object {
		return $this->parent;
	}

	public function get_order_id( string $context ): int {
		return $this->orderId;
	}

	public function get_meta( string $key, bool $single, string $context ): mixed {
		return '_refunded_item_id' === $key ? $this->originalItemId : null;
	}

	public function get_meta_data(): array {
		return $this->rows;
	}

	public function add_meta_data( string $key, mixed $value ): void {
		$this->pending = [ $this->id, $key, $value ];
	}

	public function save_meta_data(): void {
		( $this->onSave )( ...$this->pending );
	}
}

final class WP_REST_Request {
	public function __construct( private string $route ) {}

	public function get_route(): string {
		return $this->route;
	}
}

final class WP_REST_Response {
	public function __construct( private array $data, public int $status = 200, public array $headers = [] ) {}

	public function get_data(): array {
		return $this->data;
	}

	public function set_data( array $data ): void {
		$this->data = $data;
	}
}
