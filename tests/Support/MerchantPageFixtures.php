<?php

declare(strict_types=1);

namespace {
	final class MerchantPageFixtures {
		public static array $hooks = [];
		public static array $menus = [];
		public static array $scripts = [];
		public static array $styles = [];
		public static array $translations = [];
		public static array $inline = [];
		public static array $caps = [];
		public static bool $admin = false;
		public static bool $assets = true;

		public const HOOK = 'toplevel_page_tradematrix';
	}

	final class WP_User {
		public function __construct( public array $roles ) {}
	}

	function add_action( string $hook, callable $callback ): void {
		MerchantPageFixtures::$hooks[ $hook ] = $callback;
	}

	function add_menu_page( string $title, string $label, string $cap, string $slug, callable $render, string $icon ): string {
		MerchantPageFixtures::$menus[] = [ $title, $label, $cap, $slug, $render, $icon ];
		return MerchantPageFixtures::HOOK;
	}

	function get_current_user_id(): int {
		return 12;
	}

	function get_userdata( int $actor ): WP_User|false {
		return 12 === $actor ? new WP_User( MerchantPageFixtures::$admin ? [ 'administrator' ] : [ 'shop_manager' ] ) : false;
	}

	function user_can( int|WP_User $actor, string $capability ): bool {
		return ( $actor instanceof WP_User || 12 === $actor ) && in_array( $capability, MerchantPageFixtures::$caps, true );
	}

	function current_user_can( string $capability ): bool {
		return user_can( get_current_user_id(), $capability );
	}

	function __( string $label, string $domain ): string {
		return $label;
	}

	function esc_html__( string $label, string $domain ): string {
		return htmlspecialchars( $label, ENT_QUOTES, 'UTF-8' );
	}

	function wp_die( string $message, string $title, array $arguments ): never {
		throw new RuntimeException( $message, $arguments['response'] );
	}

	function get_woocommerce_currency(): string {
		return 'USD';
	}

	function wc_get_price_decimals(): int {
		return 2;
	}

	function admin_url( string $path ): string {
		return 'http://127.0.0.1/wp-admin/' . $path;
	}

	function plugins_url( string $path, string $file ): string {
		return 'http://127.0.0.1/wp-content/plugins/tradematrix/' . $path;
	}

	function wp_json_encode( mixed $value, int $flags ): string|false {
		return json_encode( $value, $flags );
	}

	function wp_enqueue_style( string $handle, string $url, array $dependencies, string|false $version ): void {
		MerchantPageFixtures::$styles[] = [ $handle, $url, $dependencies, $version ];
	}

	function wp_enqueue_script( string $handle, string $url, array $dependencies, string|false $version, bool $footer ): void {
		MerchantPageFixtures::$scripts[] = [ $handle, $url, $dependencies, $version, $footer ];
	}

	function wp_set_script_translations( string $handle, string $domain ): void {
		MerchantPageFixtures::$translations[] = [ $handle, $domain ];
	}

	function wp_add_inline_script( string $handle, string $script, string $position ): void {
		MerchantPageFixtures::$inline[] = [ $handle, $script, $position ];
	}
}

namespace SabbirTechLabs\TradeMatrix\Admin {
	function is_readable( string $path ): bool {
		return \MerchantPageFixtures::$assets && in_array( basename( $path ), [ 'admin.js', 'admin.css' ], true );
	}

	function filemtime( string $path ): int|false {
		return is_readable( $path ) ? 1700000000 : false;
	}
}
