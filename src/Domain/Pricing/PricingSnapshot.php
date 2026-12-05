<?php
/**
 * Validated immutable projection of a coherent rule storage read.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Domain\Pricing;

use InvalidArgumentException;
use SabbirTechLabs\TradeMatrix\Domain\RuleDefinition;

final readonly class PricingSnapshot {

	private function __construct(
		public string $state,
		public ?string $epoch = null,
		public ?string $revision = null,
		public ?string $currency = null,
		public ?int $decimals = null,
		public bool $enabled = false,
		public bool $reviewRequired = false,
		public array $rules = array()
	) {
	}

	public static function unavailable(): self {
		return new self( 'unavailable' );
	}

	/**
	 * Consume one Phase 1 storage snapshot. An invalid member invalidates the whole input.
	 *
	 * @param array $snapshot Repository snapshot.
	 * @return self
	 */
	public static function fromStorage( array $snapshot ): self {
		try {
			$epoch = $snapshot['epoch'] ?? null;
			if ( ! is_string( $epoch ) || ! preg_match( '/\A[0-9a-f]{32}\z/', $epoch ) ) {
				throw new InvalidArgumentException( 'The pricing snapshot epoch is invalid.' );
			}

			$revision = RuleDefinition::positiveId( $snapshot['revision'] ?? null );
			$binding  = self::binding( $snapshot['binding'] ?? null );
			$enabled  = $snapshot['enabled'] ?? null;
			$review   = $snapshot['review_required'] ?? null;
			$rows     = $snapshot['rules'] ?? null;
			if ( ! is_bool( $enabled ) || ! is_bool( $review ) || ! is_array( $rows ) || ! array_is_list( $rows ) ) {
				throw new InvalidArgumentException( 'The pricing snapshot shape is invalid.' );
			}

			$rules       = array();
			$activeCount = 0;
			foreach ( $rows as $row ) {
				$rule = self::rule( $row );
				if ( isset( $rules[ $rule['id'] ] ) ) {
					throw new InvalidArgumentException( 'The snapshot contains duplicate rule identities.' );
				}

				if ( 'active' === $rule['body']['status'] ) {
					if ( ++$activeCount > 500 ) {
						throw new InvalidArgumentException( 'The snapshot exceeds the active rule limit.' );
					}
					$review = $review || $rule['quarantined'] || ( null !== $rule['binding'] && $rule['binding'] !== $binding );
				}

				$rules[ $rule['id'] ] = $rule;
			}

			return new self( 'available', $epoch, $revision, $binding['currency'], $binding['decimals'], $enabled, $review, array_values( $rules ) );
		} catch ( InvalidArgumentException $error ) {
			return new self( 'incoherent' );
		}
	}

	private static function rule( mixed $row ): array {
		if ( ! is_array( $row ) || ! is_array( $row['body'] ?? null ) ) {
			throw new InvalidArgumentException( 'An aggregate in the pricing snapshot is invalid.' );
		}

		$id          = RuleDefinition::positiveId( $row['id'] ?? null );
		$version     = RuleDefinition::positiveId( $row['version'] ?? null );
		$body        = RuleDefinition::normalize( $row['body'], true );
		$binding     = array_key_exists( 'binding', $row ) ? $row['binding'] : false;
		$quarantined = $row['quarantined'] ?? false;
		if ( ! is_bool( $quarantined ) || RuleDefinition::hasFixedAmount( $body ) !== ( null !== $binding ) || false === $binding ) {
			throw new InvalidArgumentException( 'The stored rule binding or quarantine state is invalid.' );
		}

		if ( null !== $binding ) {
			$binding = self::binding( $binding );
			RuleDefinition::validateScale( $body, $binding['decimals'] );
		}

		// Copy primitive values from the source arrays, including values passed by reference.
		$body['target']['ids'] = array_map( static fn ( string $id ): string => $id, $body['target']['ids'] );

		return array(
			'id'          => $id,
			'version'     => $version,
			'body'        => $body,
			'binding'     => $binding,
			'quarantined' => $quarantined,
		);
	}

	private static function binding( mixed $value ): array {
		if ( ! is_array( $value ) || ! is_string( $value['currency'] ?? null ) || ! preg_match( '/\A[A-Z]{3}\z/', $value['currency'] )
			|| ! is_int( $value['decimals'] ?? null ) || ! Money::supportsScale( $value['decimals'] ) ) {
			throw new InvalidArgumentException( 'The snapshot currency binding is invalid.' );
		}

		return array( 'currency' => $value['currency'], 'decimals' => $value['decimals'] );
	}
}
