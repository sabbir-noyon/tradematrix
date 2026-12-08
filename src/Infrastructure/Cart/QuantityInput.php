<?php
/**
 * Detect input quantities WooCommerce may coerce before cart validation.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Cart;

use SabbirTechLabs\TradeMatrix\Domain\Pricing\Money;
use WP_REST_Request;
use WP_REST_Server;

final class QuantityInput {

	private bool $unsafe = false;
	private bool $token = false;

	public function classic(): void {
		// Inspect only; WooCommerce is responsible for authentication, validation and mutation.
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		$action = $_REQUEST['wc-ajax'] ?? '';
		if ( isset( $_REQUEST['add-to-cart'] ) || 'add_to_cart' === $action ) {
			$this->inspect( $_REQUEST['quantity'] ?? null, false );
		}
		$nonce = $_REQUEST['woocommerce-cart-nonce'] ?? $_REQUEST['_wpnonce'] ?? '';
		if ( ( ! empty( $_POST['update_cart'] ) || ! empty( $_POST['apply_coupon'] ) || ! empty( $_POST['proceed'] ) )
			&& is_string( $nonce ) && wp_verify_nonce( wp_unslash( $nonce ), 'woocommerce-cart' )
			&& isset( $_POST['cart'] ) && is_array( $_POST['cart'] ) ) {
			foreach ( $_POST['cart'] as $line ) {
				if ( is_array( $line ) && array_key_exists( 'qty', $line ) ) {
					$this->inspect( $line['qty'], true );
				}
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
	}

	public function store( mixed $result, WP_REST_Server $server, WP_REST_Request $request ): mixed {
		$route = $request->get_route();
		if ( ! preg_match( '~^/wc/store(?:/v1)?/(?:cart(?:/|$)|checkout(?:/|$)|batch$)~', $route ) ) {
			return $result;
		}
		$this->token = $this->token || ! empty( $request->get_header( 'cart-token' ) );
		if ( in_array( $request->get_method(), [ 'POST', 'PUT', 'PATCH' ], true ) ) {
			foreach ( [ $request->get_json_params(), $request->get_body_params(), $request->get_query_params() ] as $params ) {
				if ( is_array( $params ) && array_key_exists( 'quantity', $params ) ) {
					$this->inspect( $params['quantity'], ! str_ends_with( $route, '/add-item' ) );
				}
			}
		}
		return $result;
	}

	public function unsafe(): bool {
		return $this->unsafe;
	}

	public function usesToken(): bool {
		return $this->token;
	}

	private function inspect( mixed $input, bool $zero ): void {
		if ( null === $input ) {
			return;
		}
		foreach ( is_array( $input ) ? $input : [ $input ] as $quantity ) {
			$value = is_int( $quantity ) || is_string( $quantity ) ? (string) $quantity : '';
			if ( ! preg_match( '/\A(?:0|[1-9][0-9]{0,4})\z/', $value ) || (int) $value > Money::MAX_QUANTITY || ( ! $zero && '0' === $value ) ) {
				$this->unsafe = true;
			}
		}
	}
}
