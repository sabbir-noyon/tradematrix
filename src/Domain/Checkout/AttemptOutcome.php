<?php
/**
 * Recovery decisions for an owned checkout attempt.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Domain\Checkout;

enum AttemptOutcome {
	case ConfirmedCompletion;
	case DefinitiveDecline;
	case VerifiedNoOrderOrPayment;
	case Unknown;

	/**
	 * Whether a drained attempt may admit a new claim for the current cart.
	 *
	 * Completion and decline retain the association with their native order.
	 * Any authorized retry must use that order's separate recovery boundary.
	 */
	public function permitsNewClaim( bool $writerDrained, bool $nativeOrderExists, bool $paymentMayHaveStarted ): bool {
		return self::VerifiedNoOrderOrPayment === $this
			&& $writerDrained && ! $nativeOrderExists && ! $paymentMayHaveStarted;
	}
}
