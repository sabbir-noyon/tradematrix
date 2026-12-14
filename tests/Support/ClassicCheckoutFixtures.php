<?php

declare(strict_types=1);

/** Minimal hook and cart doubles for isolated Classic hold tests. */
final class ClassicCheckoutFixtures {
	public static string $environment = 'local';
	public static array $actions = [];

	public static function run( string $hook, mixed ...$arguments ): void {
		$priorities = self::$actions[ $hook ] ?? [];
		ksort( $priorities, SORT_NUMERIC );
		foreach ( $priorities as $callbacks ) {
			foreach ( $callbacks as [ $callback, $accepted ] ) {
				$callback( ...array_slice( $arguments, 0, $accepted ) );
			}
		}
	}
}

final class WC_Cart {
	public function __construct( private array $affectedReads = [] ) {}

	public function get_cart_contents(): array {
		return array_shift( $this->affectedReads ) ? [ [ 'tmx_cart_preview_v1' => '1' ] ] : [];
	}
}

final class WC_Order {}

final class WP_REST_Request {}

final readonly class WP_Error {
	public function __construct( private bool $invalid = false ) {}

	public function has_errors(): bool {
		return $this->invalid;
	}
}

function WC(): stdClass {
	static $woo;
	return $woo ??= (object) [ 'cart' => new WC_Cart(), 'session' => null ];
}

function wp_get_environment_type(): string {
	return ClassicCheckoutFixtures::$environment;
}

function home_url(): string {
	return 'http://127.0.0.1:18884';
}

function wp_parse_url( string $url, int $component ): mixed {
	return parse_url( $url, $component );
}

function __( string $message, string $domain ): string {
	return $message;
}

function esc_html( string $message ): string {
	return $message;
}

function add_action( string $hook, callable $callback, int $priority = 10, int $accepted = 1 ): void {
	ClassicCheckoutFixtures::$actions[ $hook ][ $priority ][] = [ $callback, $accepted ];
}

function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted = 1 ): void {}
