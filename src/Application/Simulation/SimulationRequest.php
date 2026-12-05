<?php
/**
 * Strict administrative simulation input.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Application\Simulation;

use InvalidArgumentException;
use SabbirTechLabs\TradeMatrix\Application\Rules\RuleException;
use SabbirTechLabs\TradeMatrix\Domain\RuleDefinition;

final readonly class SimulationRequest {

	private function __construct(
		public string $productId,
		public ?string $variationId,
		public int $quantity,
		public string $mode,
		public ?string $group,
		public ?int $customerId,
		public ?string $fictionalBase
	) {
	}

	public static function fromInput( array $input ): self {
		$allowed     = array( 'product_id', 'variation_id', 'qty', 'mode', 'group', 'customer_id', 'fictional_base' );
		$hasGroup    = array_key_exists( 'group', $input );
		$hasCustomer = array_key_exists( 'customer_id', $input );
		$hasBase     = array_key_exists( 'fictional_base', $input );
		$quantity    = $input['qty'] ?? null;
		$mode        = $input['mode'] ?? null;
		$group       = $input['group'] ?? null;
		$base        = $input['fictional_base'] ?? null;

		if ( array_diff( array_keys( $input ), $allowed ) !== array()
			|| ! is_int( $quantity ) || $quantity < 1 || $quantity > 10000
			|| ! in_array( $mode, array( 'catalog', 'fictional' ), true )
			|| $hasGroup === $hasCustomer
			|| ( $hasGroup && ! in_array( $group, array( 'retail', 'standard', 'vip' ), true ) )
			|| ( ( 'fictional' === $mode ) !== $hasBase )
			|| ( $hasBase && ! is_string( $base ) ) ) {
			throw self::invalid();
		}

		try {
			$productId   = RuleDefinition::positiveId( $input['product_id'] ?? null );
			$variationId = array_key_exists( 'variation_id', $input ) ? RuleDefinition::positiveId( $input['variation_id'] ) : null;
			$customerId  = $hasCustomer ? (int) RuleDefinition::positiveId( $input['customer_id'] ) : null;
		} catch ( InvalidArgumentException $error ) {
			throw self::invalid();
		}

		return new self( $productId, $variationId, $quantity, $mode, $group, $customerId, $base );
	}

	private static function invalid(): RuleException {
		return RuleException::invalid( 'Invalid TradeMatrix simulation request.' );
	}
}
