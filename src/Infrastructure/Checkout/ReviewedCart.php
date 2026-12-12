<?php
/**
 * Request-local checkout material bound to verified shopper authority.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Checkout;

use UnexpectedValueException;
use SabbirTechLabs\TradeMatrix\Domain\Checkout\NativeAmount;
use SabbirTechLabs\TradeMatrix\Domain\Checkout\QuoteReference;
use WC_Cart;
use WC_Order;

final readonly class ReviewedCart {

	private function __construct(
		private ReviewIdentity $identity,
		private string $cartDigest,
		private string $material,
		private array $shopper,
		private array $nativeLines,
		private string $epoch,
		private string $revision
	) {}

	public static function capture( WC_Cart $cart, array $decisions, array $shopper, bool $cartTokenPresent ): self {
		$identity = ReviewIdentity::current( $cartTokenPresent );
		$binding = $shopper['binding'] ?? null;
		$epoch = $shopper['epoch'] ?? null;
		$revision = $shopper['revision'] ?? null;
		if ( ! is_array( $binding ) || ! is_string( $epoch ) || ! preg_match( '/\A[a-f0-9]{32}\z/', $epoch )
			|| ! is_string( $revision ) || ( $shopper['actor'] ?? null ) !== get_current_user_id() ) {
			throw new UnexpectedValueException( 'Checkout pricing authority is unavailable.' );
		}

		$lines = [];
		$nativeLines = [];
		foreach ( $cart->get_cart_contents() as $key => $line ) {
			$lines[ $key ] = [ $line['product_id'], $line['variation_id'], $line['quantity'] ];
			$nativeLines[ $key ] = [ ...$lines[ $key ], $line['line_subtotal'], $line['line_total'] ];
		}
		ksort( $lines, SORT_STRING );
		$cartDigest = hash( 'sha256', json_encode( [ 'tmx-cart-v1', $lines ], JSON_THROW_ON_ERROR ), true );
		$shipping = WC()->session->get( 'chosen_shipping_methods', [] );
		$material = ( new CartMaterials() )->digest( $cart, $decisions, $shipping, $binding['currency'], $binding['decimals'] );

		return new self( $identity, $cartDigest, $identity->bindMaterial( $material ), $shopper, $nativeLines, hex2bin( $epoch ), $revision );
	}

	public function issue( QuoteStore $store, string $channel ): QuoteReference {
		return $store->issue( $this->identity->owner, $this->epoch, $channel, $this->revision, $this->cartDigest, $this->material, $this->shopper );
	}

	public function reuse( QuoteStore $store, string $channel, QuoteReference $reference ): bool {
		return $store->reuse( $reference, $this->identity->owner, $this->epoch, $channel, $this->revision, $this->cartDigest, $this->material, $this->shopper );
	}

	public function claim( QuoteStore $store, string $channel, QuoteReference $reference ): string {
		return $store->claim( $reference, $this->identity->owner, $this->epoch, $channel, $this->revision, $this->cartDigest, $this->material, $this->shopper );
	}

	public function orderProjection( WC_Cart $cart ): array {
		return ( new OrderParity() )->fromNativeCart( $cart, $this->shopper['binding']['currency'], $this->shopper['binding']['decimals'] );
	}

	public function assertDraft( QuoteStore $store, QuoteReference $reference, string $fence, self $claimed, WC_Order $order ): void {
		$this->assertMatchesClaim( $claimed );
		// Native tax calculation can save before setting final order aggregates.
		if ( $order->get_customer_id( 'edit' ) !== $this->shopper['actor'] ) {
			throw new UnexpectedValueException( 'The checkout order does not belong to the verified shopper.' );
		}
		ReviewLineIdentity::assertMatches( $order, $this->nativeLines, $this->shopper['binding']['decimals'] );
		$store->assertUnboundClaim( $reference, $this->identity->owner, $this->epoch, $this->revision, $fence, $this->shopper );
	}

	public function assertMatchesClaim( self $claimed ): void {
		if ( ! hash_equals( $this->identity->owner, $claimed->identity->owner )
			|| ! hash_equals( $this->epoch, $claimed->epoch )
			|| ! hash_equals( $this->cartDigest, $claimed->cartDigest )
			|| ! hash_equals( $this->material, $claimed->material )
			|| $this->revision !== $claimed->revision || $this->shopper !== $claimed->shopper ) {
			throw new UnexpectedValueException( 'The checkout changed after it was claimed.' );
		}
	}

	/**
	 * Bind a persisted native order only after both cart and order reconciliation.
	 *
	 * @param QuoteStore     $store Durable claims.
	 * @param QuoteReference $reference Original presented reference.
	 * @param string         $fence Previously claimed fence.
	 * @param self           $claimed Cart verified at the claim.
	 * @param WC_Order       $order Native order.
	 * @param array          $reviewedOrder Native monetary projection from the claimed cart.
	 */
	public function bindOrder( QuoteStore $store, QuoteReference $reference, string $fence, self $claimed, WC_Order $order, array $reviewedOrder ): void {
		$this->assertMatchesClaim( $claimed );
		$this->assertOrder( $order, $reviewedOrder );
		$store->bindOrder( $reference, $this->identity->owner, $this->epoch, $this->revision, $fence, (string) $order->get_id(), $this->shopper );
	}

	/**
	 * Persist the payment boundary only after a fresh positive-payable check.
	 *
	 * @param QuoteStore     $store Durable claims.
	 * @param QuoteReference $reference Original presented reference.
	 * @param string         $fence Previously claimed fence.
	 * @param self           $claimed Cart verified at the claim.
	 * @param WC_Order       $order Native order.
	 * @param array          $reviewedOrder Native monetary projection from the claimed cart.
	 */
	public function markPayment( QuoteStore $store, QuoteReference $reference, string $fence, self $claimed, WC_Order $order, array $reviewedOrder ): string {
		$this->assertMatchesClaim( $claimed );
		$this->assertOrder( $order, $reviewedOrder );
		$payable = NativeAmount::minor( $order->get_total( 'edit' ), $this->shopper['binding']['decimals'] );
		if ( (int) $payable < 1 || ! $order->needs_payment() ) {
			throw new UnexpectedValueException( 'The order is outside the payable checkout boundary.' );
		}
		return $store->beginRun( $reference, $this->identity->owner, $this->epoch, $this->revision, $fence, (string) $order->get_id(), $this->shopper, $payable, $order->get_payment_method( 'edit' ) );
	}

	/**
	 * Fence zero-payable native completion without authorizing a gateway.
	 *
	 * @param QuoteStore     $store Durable claims.
	 * @param QuoteReference $reference Original presented reference.
	 * @param string         $fence Previously claimed fence.
	 * @param self           $claimed Cart verified at the claim.
	 * @param WC_Order       $order Native order.
	 * @param array          $reviewedOrder Native monetary projection from the claimed cart.
	 */
	public function markNoPaymentCompletion( QuoteStore $store, QuoteReference $reference, string $fence, self $claimed, WC_Order $order, array $reviewedOrder ): string {
		$this->verifyZeroOrder( $claimed, $order, $reviewedOrder );
		if ( null !== $order->get_date_paid( 'edit' ) || $order->needs_payment() ) {
			throw new UnexpectedValueException( 'The order is outside the zero-payable checkout boundary.' );
		}
		return $store->beginRun( $reference, $this->identity->owner, $this->epoch, $this->revision, $fence, (string) $order->get_id(), $this->shopper, '0', null );
	}

	public function consumeNoPaymentCompletion( QuoteStore $store, string $fence, string $run, self $claimed, WC_Order $order, array $reviewedOrder ): void {
		$this->verifyZeroOrder( $claimed, $order, $reviewedOrder );
		if ( null !== $order->get_date_paid( 'edit' ) || $order->needs_payment() ) {
			throw new UnexpectedValueException( 'The order is outside the zero-payable checkout boundary.' );
		}
		$store->consumeZeroRun( $this->identity->owner, $this->epoch, $this->revision, $fence, (string) $order->get_id(), $run, $this->shopper );
	}

	public function verifyZeroOrder( self $claimed, WC_Order $order, array $reviewedOrder ): void {
		$this->assertMatchesClaim( $claimed );
		$this->assertOrder( $order, $reviewedOrder );
		if ( '0' !== NativeAmount::minor( $order->get_total( 'edit' ), $this->shopper['binding']['decimals'] )
			|| '' !== $order->get_payment_method( 'edit' ) || '' !== $order->get_transaction_id( 'edit' ) ) {
			throw new UnexpectedValueException( 'The order is outside the zero-payable checkout boundary.' );
		}
	}

	public function assertZeroSaveAuthority( QuoteStore $store, string $fence, string $run, WC_Order $order ): void {
		$store->assertConsumedZeroRun( $this->identity->owner, $this->epoch, $this->revision, $fence, (string) $order->get_id(), $run, $this->shopper );
	}

	public function confirmZeroOrder( QuoteStore $store, string $fence, string $run, self $claimed, WC_Order $order, array $reviewedOrder ): void {
		$this->verifyZeroOrder( $claimed, $order, $reviewedOrder );
		$date = $order->get_date_paid( 'edit' );
		if ( null === $date || ! $order->has_status( [ 'processing', 'completed' ] ) ) {
			throw new UnexpectedValueException( 'Native zero-payable completion was not persisted.' );
		}
		$evidence = hash( 'sha256', "tmx-native-zero\0" . $order->get_id() . "\0" . $order->get_status( 'edit' ) . "\0" . $date->getTimestamp(), true );
		$store->reconcileRun( $this->identity->owner, $this->epoch, $fence, (string) $order->get_id(), $run, 'confirmed', $evidence );
	}

	private function assertOrder( WC_Order $order, array $reviewedOrder ): void {
		if ( $order->get_id() < 1 ) {
			throw new UnexpectedValueException( 'The checkout order has not been persisted.' );
		}
		$this->assertOrderMaterials( $order, $reviewedOrder );
	}

	private function assertOrderMaterials( WC_Order $order, array $reviewedOrder ): void {
		if ( $order->get_customer_id( 'edit' ) !== $this->shopper['actor'] ) {
			throw new UnexpectedValueException( 'The checkout order does not belong to the verified shopper.' );
		}
		( new OrderParity() )->assertMatches( $order, $reviewedOrder, $this->shopper['binding']['decimals'] );
		ReviewLineIdentity::assertMatches( $order, $this->nativeLines, $this->shopper['binding']['decimals'] );
	}
}
