<?php
/**
 * Request-local authorization for isolated native zero-payable execution.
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
use UnexpectedValueException;
use WC_Cart;
use WC_Order;

final class ZeroExecution {
	private ?string $run = null;
	private bool $entered = false;
	private bool $confirmed = false;

	public function __construct(
		public readonly WC_Order $order,
		private readonly CartPricing $pricing,
		private readonly ReviewedCart $claimed,
		private readonly QuoteReference $reference,
		private readonly string $fence,
		private readonly array $projection,
	) {}

	public function assertSave( WC_Order $order ): void {
		$this->verify( $order );
		if ( ( $this->entered && ( ! $order->has_status( [ 'processing', 'completed' ] ) || null === $order->get_date_paid( 'edit' ) ) )
			|| ( ! $this->entered && ( ! $order->has_status( [ 'checkout-draft', 'pending' ] ) || null !== $order->get_date_paid( 'edit' ) ) ) ) {
			throw new UnexpectedValueException( 'Invalid native zero-payable state.' );
		}
		if ( $this->entered && ! $this->confirmed && null !== $this->run ) {
			$db = Connection::open();
			try {
				$this->fresh()->assertZeroSaveAuthority( new QuoteStore( $db, Tables::forSite() ), $this->fence, $this->run, $order );
			} finally {
				$db->close();
			}
		}
	}

	public function arm( WC_Order $order ): void {
		$this->verify( $order );
		if ( null !== $this->run || ! $order->has_status( 'pending' ) || null !== $order->get_last_save_error() ) {
			throw new UnexpectedValueException( 'Invalid native zero-payable intent.' );
		}
		$persisted = new WC_Order( $order->get_id() );
		$this->verifyPersistedIdentity( $persisted );
		if ( ! $persisted->has_status( 'pending' ) || null !== $persisted->get_date_paid( 'edit' ) ) {
			throw new UnexpectedValueException( 'Invalid persisted zero-payable intent.' );
		}
		$db = Connection::open();
		try {
			$this->run = $this->fresh()->markNoPaymentCompletion( new QuoteStore( $db, Tables::forSite() ), $this->reference, $this->fence, $this->claimed, $persisted, $this->projection );
		} finally {
			$db->close();
		}
	}

	public function enter( WC_Order $persisted, string $transaction ): void {
		$this->verifyPersistedIdentity( $persisted );
		if ( $this->entered || null === $this->run || '' !== $transaction || ! $persisted->has_status( 'pending' ) ) {
			throw new UnexpectedValueException( 'Invalid native zero-payable completion attempt.' );
		}
		$db = Connection::open();
		try {
			$this->fresh()->consumeNoPaymentCompletion( new QuoteStore( $db, Tables::forSite() ), $this->fence, $this->run, $this->claimed, $persisted, $this->projection );
			$this->entered = true;
		} finally {
			$db->close();
		}
	}

	public function confirm(): void {
		if ( ! $this->entered || null === $this->run || null !== $this->order->get_last_save_error() ) {
			return;
		}
		$persisted = new WC_Order( $this->order->get_id() );
		$this->verifyPersistedIdentity( $persisted );
		$db = Connection::open();
		try {
			$this->fresh()->confirmZeroOrder( new QuoteStore( $db, Tables::forSite() ), $this->fence, $this->run, $this->claimed, $persisted, $this->projection );
			$this->confirmed = true;
		} finally {
			$db->close();
		}
	}

	public function confirmed(): bool {
		return $this->confirmed;
	}

	/** Permit a native HPOS metadata save on a second instance without changing order fields. */
	public function allowsMetadataSave( WC_Order $order ): bool {
		$fields = array_keys( $order->get_changes() );
		$afterCompletion = [
			'order_stock_reduced' => 'wc_maybe_reduce_stock_levels',
			'download_permissions_granted' => 'wc_downloadable_product_permissions',
			'recorded_sales' => 'wc_update_total_sales_counts',
		];
		$allowed = $this->entered ? [ 'date_modified', ...array_keys( $afterCompletion ) ] : [ 'date_modified', 'recorded_coupon_usage_counts' ];
		if ( $order->get_id() !== $this->order->get_id() || [] !== array_diff( $fields, $allowed ) ) {
			return false;
		}
		$before = new WC_Order( $order->get_id() );
		$stack = array_column( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 16 ), 'function' );
		if ( $this->entered ) {
			$paid = $before->get_date_paid( 'edit' );
			if ( ! $before->has_status( [ 'processing', 'completed' ] ) || null === $paid
				|| $paid->getTimestamp() !== $order->get_date_paid( 'edit' )?->getTimestamp()
				|| [] === array_intersect( $afterCompletion, $stack ) ) {
				return false;
			}
			foreach ( $afterCompletion as $field => $callback ) {
				$getter = 'get_' . $field;
				if ( in_array( $field, $fields, true )
					&& ( ! in_array( $callback, $stack, true ) || $before->$getter( 'edit' ) || ! $order->$getter( 'edit' ) ) ) {
					return false;
				}
			}
		}
		if ( in_array( 'recorded_coupon_usage_counts', $fields, true )
			&& ( ! $before->has_status( 'pending' ) || (bool) $before->get_recorded_coupon_usage_counts( 'edit' )
				|| ! $order->get_recorded_coupon_usage_counts( 'edit' )
				|| ! in_array( 'wc_update_coupon_usage_counts', $stack, true ) ) ) {
			return false;
		}
		try {
			$this->verifyPersistedIdentity( $before );
			$this->verifyPersistedIdentity( $order );
		} catch ( Throwable $error ) {
			return false;
		}
		$marker = hash( 'sha256', $this->fence );
		return $before->get_status( 'edit' ) === $order->get_status( 'edit' )
			&& ( $this->entered || ( $before->has_status( [ 'checkout-draft', 'pending' ] )
				&& null === $before->get_date_paid( 'edit' ) && null === $order->get_date_paid( 'edit' ) ) )
			&& '' === $before->get_transaction_id( 'edit' ) && '' === $order->get_transaction_id( 'edit' )
			&& '' === $before->get_payment_method( 'edit' ) && '' === $order->get_payment_method( 'edit' )
			&& $marker === $before->get_meta( '_tmx_held_checkout_fence_v1', true, 'edit' )
			&& $marker === $order->get_meta( '_tmx_held_checkout_fence_v1', true, 'edit' );
	}

	public function verify( WC_Order $order ): void {
		if ( $this->order !== $order ) {
			throw new UnexpectedValueException( 'Native zero-payable order identity changed.' );
		}
		$this->verifyPersistedIdentity( $order );
	}

	private function verifyPersistedIdentity( WC_Order $order ): void {
		if ( $this->order->get_id() !== $order->get_id() || 'store-api' !== $order->get_created_via( 'edit' )
			|| hash( 'sha256', $this->fence ) !== $order->get_meta( '_tmx_held_checkout_fence_v1', true, 'edit' ) ) {
			throw new UnexpectedValueException( 'Native zero-payable order identity changed.' );
		}
		$this->fresh()->verifyZeroOrder( $this->claimed, $order, $this->projection );
	}

	private function fresh(): ReviewedCart {
		$cart = WC()->cart;
		if ( ! $cart instanceof WC_Cart ) {
			throw new UnexpectedValueException( 'Missing native zero-payable cart.' );
		}
		return $this->pricing->reviewedCart( $cart );
	}
}
