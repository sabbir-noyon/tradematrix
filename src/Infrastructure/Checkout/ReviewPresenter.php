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
		add_action( 'wp_enqueue_scripts', $this->enqueueReviewClient(...) );
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			$this->registerBlocks();
		} else {
			add_action( 'woocommerce_blocks_loaded', $this->registerBlocks(...) );
		}
	}

	public function enqueueReviewClient(): void {
		if ( ! is_checkout() || is_order_received_page() || is_checkout_pay_page() ) {
			return;
		}
		$channel = has_block( 'woocommerce/checkout', get_post() ) ? 'blocks' : 'classic';
		wp_enqueue_script(
			'tradematrix-checkout-review',
			plugins_url( 'assets/js/checkout-review.js', dirname( __DIR__, 3 ) . '/tradematrix.php' ),
			[ 'jquery', 'wp-api-fetch' ],
			'1',
			true
		);
		wp_add_inline_script(
			'tradematrix-checkout-review',
			'window.tradeMatrixCheckoutReview = ' . wp_json_encode( [
				'channel' => $channel,
				'capacityMessage' => __( 'Checkout review is temporarily full. Wait for an earlier review to expire, then refresh.', 'tradematrix' ),
			] ) . ';',
			'before'
		);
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
					'review_status' => [ 'type' => 'string', 'readonly' => true ],
				],
				'schema_type'     => ARRAY_A,
			]
		);
	}

	/** Callback for the native Classic review order table footer. */
	public function classic(): void {
		// The initial document has no tab-held reference. Wait for Woo's native
		// review refresh, which can carry the reference from this browser tab.
		if ( ! $this->isClassicRefresh() ) {
			return;
		}
		try {
			$reference = $this->issue( 'classic' );
		} catch ( QuoteCapacityExhausted $error ) {
			echo '<tr><td colspan="2">' . esc_html__( 'Checkout review is temporarily full. Wait for an earlier review to expire, then refresh.', 'tradematrix' ) . '</td></tr>';
			return;
		}
		if ( null !== $reference ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Strict fixed-field base64url HTML from ReviewTransport.
			echo '<tr hidden><td colspan="2">' . ReviewTransport::classicField( $reference ) . '</td></tr>';
		}
	}

	/** Extension data for a native Blocks review response. */
	public function blocks(): array {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Strict comparison of a request intent hint, not authority.
		if ( 'blocks' !== ( $_SERVER['HTTP_X_TRADEMATRIX_REVIEW'] ?? null ) ) {
			return [];
		}
		try {
			$reference = $this->issue( 'blocks' );
		} catch ( QuoteCapacityExhausted $error ) {
			return [ 'review_status' => 'capacity_exhausted' ];
		}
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
				$store = new QuoteStore( $db, Tables::forSite() );
				$held  = $this->heldReference( $channel );
				return null !== $held && $review->reuse( $store, $channel, $held )
					? $held
					: $review->issue( $store, $channel );
			} finally {
				$db->close();
			}
		} catch ( QuoteCapacityExhausted $error ) {
			throw $error;
		} catch ( Throwable $error ) {
			// Keep the interim checkout hold when any authority cannot be established.
			return null;
		}
	}

	private function heldReference( string $channel ): ?QuoteReference {
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- The bounded reference is validated below and by pinned quote authority; this never claims checkout.
		$value = $_SERVER['HTTP_X_TRADEMATRIX_REVIEW_REFERENCE'] ?? null;
		if ( null === $value && 'classic' === $channel && $this->isClassicRefresh()
			&& is_string( $_POST['post_data'] ?? null ) && strlen( $_POST['post_data'] ) <= 32768 ) {
			parse_str( wp_unslash( $_POST['post_data'] ), $fields );
			$value = $fields[ ReviewTransport::CLASSIC_FIELD ] ?? null;
		}
		// phpcs:enable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		try {
			return is_string( $value ) ? QuoteReference::parse( $value ) : null;
		} catch ( \InvalidArgumentException $error ) {
			return null;
		}
	}

	private function isClassicRefresh(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Native WooCommerce validates the AJAX request before rendering the review.
		return wp_doing_ajax() && 'update_order_review' === ( $_GET['wc-ajax'] ?? null );
	}
}
