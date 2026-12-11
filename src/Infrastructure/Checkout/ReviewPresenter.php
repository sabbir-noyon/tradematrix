<?php
/**
 * Issue references at native review rendering boundaries.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Checkout;

use SabbirTechLabs\TradeMatrix\Domain\Checkout\QuoteReference;
use SabbirTechLabs\TradeMatrix\Infrastructure\Cart\CartPricing;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Connection;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Tables;
use Throwable;
use WC_Cart;

final class ReviewPresenter {

	public function __construct( private readonly CartPricing $pricing ) {}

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
