<?php
/**
 * Issue references at native review rendering boundaries.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Checkout;

use Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema;
use SabbirTechLabs\TradeMatrix\Domain\Checkout\QuoteReference;
use SabbirTechLabs\TradeMatrix\Infrastructure\Cart\CartPricing;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Connection;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Tables;
use Throwable;
use WC_Cart;

final class ReviewPresenter {

	public function __construct( private readonly CartPricing $pricing ) {}

	/** Enable presentation only in an explicitly opted-in loopback preview. */
	public function register(): void {
		if ( ! CartPricing::previewEnabled() || ! defined( 'TRADEMATRIX_LOCAL_REVIEW_PRESENTATION' ) || true !== TRADEMATRIX_LOCAL_REVIEW_PRESENTATION ) {
			return;
		}
		add_action( 'woocommerce_review_order_after_order_total', $this->classic(...) );
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			$this->registerBlocks();
		} else {
			add_action( 'woocommerce_blocks_loaded', $this->registerBlocks(...) );
		}
	}

	public function registerBlocks(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}
		woocommerce_store_api_register_endpoint_data(
			[
				'endpoint'        => CartSchema::IDENTIFIER,
				'namespace'       => ReviewTransport::BLOCKS_NAMESPACE,
				'data_callback'   => $this->blocks(...),
				'schema_callback' => static fn (): array => [
					ReviewTransport::BLOCKS_FIELD => [ 'type' => 'string', 'readonly' => true ],
				],
				'schema_type'     => ARRAY_A,
			]
		);
	}

	/** Callback for the native Classic review order table footer. */
	public function classic(): void {
		$reference = $this->issue( 'classic' );
		if ( null !== $reference ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Strict fixed-field base64url HTML from ReviewTransport.
			echo '<tr hidden><td colspan="2">' . ReviewTransport::classicField( $reference ) . '</td></tr>';
		}
	}

	/** Extension data for a native Blocks review response. */
	public function blocks(): array {
		$reference = $this->issue( 'blocks' );
		return null === $reference ? [] : ReviewTransport::blocksExtension( $reference )[ ReviewTransport::BLOCKS_NAMESPACE ];
	}

	private function issue( string $channel ): ?QuoteReference {
		if ( ! CartPricing::previewEnabled() ) {
			return null;
		}
		$cart = WC()->cart;
		if ( ! $cart instanceof WC_Cart || ! $this->pricing->affected( $cart ) ) {
			return null;
		}
		try {
			$review = $this->pricing->reviewedCart( $cart );
			$db = Connection::open();
			try {
				return $review->issue( new QuoteStore( $db, Tables::forSite() ), $channel );
			} finally {
				$db->close();
			}
		} catch ( Throwable $error ) {
			// Keep the interim checkout hold when any authority cannot be established.
			return null;
		}
	}
}
