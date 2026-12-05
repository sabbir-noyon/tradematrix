<?php
/**
 * Outcome and precedence explanation from a single pricing evaluation.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Domain\Pricing;

use InvalidArgumentException;

final readonly class PricingDecision {

	public ?int $baseExtendedMinor;
	public ?int $effectiveExtendedMinor;

	/**
	 * Record the result with enough immutable context to explain it.
	 *
	 * @param PricingContext  $context Original inputs supplied by the application boundary.
	 * @param PricingSnapshot $snapshot Pricing revision and epoch.
	 * @param string          $outcome Applied, unchanged or rejected.
	 * @param string          $reason Stable result reason.
	 * @param int|null        $baseMinor Valid native base amount in minor units.
	 * @param int|null        $effectiveMinor Unit amount after evaluation, if accepted.
	 * @param array           $candidates Candidate explanations in precedence order.
	 * @param array|null      $winner Selected candidate, even if no discount could apply.
	 */
	public function __construct(
		public PricingContext $context,
		public PricingSnapshot $snapshot,
		public string $outcome,
		public string $reason,
		public ?int $baseMinor = null,
		public ?int $effectiveMinor = null,
		public array $candidates = array(),
		public ?array $winner = null
	) {
		if ( ! in_array( $outcome, array( 'applied', 'unchanged', 'rejected' ), true )
			|| ( null !== $baseMinor && $baseMinor < 0 )
			|| ( 'rejected' === $outcome && null !== $effectiveMinor )
			|| ( 'unchanged' === $outcome && $effectiveMinor !== $baseMinor )
			|| ( 'applied' === $outcome && ( null === $baseMinor || null === $effectiveMinor || $effectiveMinor < 0 || $effectiveMinor >= $baseMinor ) ) ) {
			throw new InvalidArgumentException( 'Invalid pricing result.' );
		}

		$this->baseExtendedMinor      = self::extended( $baseMinor, $context->quantity );
		$this->effectiveExtendedMinor = self::extended( $effectiveMinor, $context->quantity );
	}

	public function toArray(): array {
		$scale = $this->context->decimals;
		return array(
			'outcome'                  => $this->outcome,
			'reason'                   => $this->reason,
			'base_unit_price'          => null === $this->baseMinor ? null : Money::format( $this->baseMinor, $scale ),
			'effective_unit_price'     => null === $this->effectiveMinor ? null : Money::format( $this->effectiveMinor, $scale ),
			'base_extended_minor'      => null === $this->baseExtendedMinor ? null : (string) $this->baseExtendedMinor,
			'effective_extended_minor' => null === $this->effectiveExtendedMinor ? null : (string) $this->effectiveExtendedMinor,
			'candidates'               => $this->candidates,
			'winner'                   => $this->winner,
			'epoch'                    => $this->snapshot->epoch,
			'revision'                 => $this->snapshot->revision,
		);
	}

	private static function extended( ?int $unit, ?int $quantity ): ?int {
		return null === $unit || null === $quantity ? null : Money::checkedMultiply( $unit, $quantity );
	}
}
