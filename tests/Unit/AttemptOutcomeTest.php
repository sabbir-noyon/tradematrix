<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use SabbirTechLabs\TradeMatrix\Domain\Checkout\AttemptOutcome;

final class AttemptOutcomeTest extends TestCase {
	public function testOnlyDrainedAndVerifiedPrePlacementFailureAllowsNewClaim(): void {
		$outcome = AttemptOutcome::VerifiedNoOrderOrPayment;
		self::assertTrue( $outcome->permitsNewClaim( true, false, false ) );
		self::assertFalse( $outcome->permitsNewClaim( false, false, false ) );
		self::assertFalse( $outcome->permitsNewClaim( true, true, false ) );
		self::assertFalse( $outcome->permitsNewClaim( true, false, true ) );
		foreach ( [ AttemptOutcome::Unknown, AttemptOutcome::DefinitiveDecline, AttemptOutcome::ConfirmedCompletion ] as $retained ) {
			self::assertFalse( $retained->permitsNewClaim( true, false, false ) );
		}
	}
}
