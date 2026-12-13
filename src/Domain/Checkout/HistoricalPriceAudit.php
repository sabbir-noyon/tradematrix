<?php
/**
 * Immutable pricing evidence for one original WooCommerce order line.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Domain\Checkout;

use InvalidArgumentException;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\Money;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\PricingDecision;
use SabbirTechLabs\TradeMatrix\Domain\Pricing\Quantity;
use SabbirTechLabs\TradeMatrix\Domain\RuleDefinition;

final readonly class HistoricalPriceAudit {

	private const FIELDS = [
		'version', 'epoch', 'revision', 'group', 'product_id', 'variation_id', 'currency', 'precision',
		'catalog_prices_include_tax', 'base_unit_minor', 'effective_unit_minor', 'line_quantity', 'aggregate_quantity',
		'outcome', 'reason', 'rule',
	];

	private const UNCHANGED = [
		'native_zero', 'no_matching_rule', 'no_reduction', 'rounded_to_base', 'capped_at_base', 'zero_not_allowed',
	];

	private function __construct( private array $fields ) {}

	public static function fromDecision( PricingDecision $decision, int $lineQuantity, bool $catalogPricesIncludeTax ): self {
		$context  = $decision->context;
		$snapshot = $decision->snapshot;
		$winner   = $decision->winner;
		if ( 'available' !== $snapshot->state || ! $snapshot->enabled || $snapshot->reviewRequired
			|| ! $context->supportedProduct || $snapshot->currency !== $context->currency
			|| $snapshot->decimals !== $context->decimals || null === $decision->baseMinor || null === $decision->effectiveMinor ) {
			throw new InvalidArgumentException( 'The pricing decision cannot be used for historical evidence.' );
		}

		return self::fromStorage( [
			'version'                    => 1,
			'epoch'                      => $snapshot->epoch,
			'revision'                   => $snapshot->revision,
			'group'                      => $context->group,
			'product_id'                 => $context->productId,
			'variation_id'               => $context->variationId,
			'currency'                   => $context->currency,
			'precision'                  => $context->decimals,
			'catalog_prices_include_tax' => $catalogPricesIncludeTax,
			'base_unit_minor'            => (string) $decision->baseMinor,
			'effective_unit_minor'       => (string) $decision->effectiveMinor,
			'line_quantity'              => $lineQuantity,
			'aggregate_quantity'         => $context->quantity,
			'outcome'                    => $decision->outcome,
			'reason'                     => $decision->reason,
			'rule'                       => null === $winner ? null : [
				'id'           => $winner['rule_id'] ?? null,
				'version'      => $winner['rule_version'] ?? null,
				'label'        => $winner['label'] ?? null,
				'kind'         => $winner['selected_tier']['kind'] ?? null,
				'min_quantity' => $winner['selected_tier']['min_qty'] ?? null,
			],
		] );
	}

	public static function fromStorage( array $data ): self {
		RuleDefinition::exactKeys( $data, self::FIELDS );
		if ( 1 !== $data['version'] || ! is_string( $data['epoch'] ) || ! preg_match( '/\A[0-9a-f]{32}\z/', $data['epoch'] )
			|| ! in_array( $data['group'], [ 'standard', 'vip' ], true )
			|| ! is_string( $data['currency'] ) || ! preg_match( '/\A[A-Z]{3}\z/', $data['currency'] )
			|| ! is_int( $data['precision'] ) || ! Money::supportsScale( $data['precision'] )
			|| ! is_bool( $data['catalog_prices_include_tax'] )
			|| ! Quantity::isSupported( $data['line_quantity'] ) || ! Quantity::isSupported( $data['aggregate_quantity'] )
			|| $data['line_quantity'] > $data['aggregate_quantity'] ) {
			throw new InvalidArgumentException( 'Historical pricing evidence has invalid context.' );
		}

		RuleDefinition::positiveId( $data['revision'] );
		RuleDefinition::positiveId( $data['product_id'] );
		if ( null !== $data['variation_id'] ) {
			RuleDefinition::positiveId( $data['variation_id'] );
			if ( $data['product_id'] === $data['variation_id'] ) {
				throw new InvalidArgumentException( 'Historical pricing evidence has an invalid variation.' );
			}
		}

		$base      = self::unitMinor( $data['base_unit_minor'], $data['precision'] );
		$effective = self::unitMinor( $data['effective_unit_minor'], $data['precision'] );
		$rule      = self::rule( $data['rule'], $data['aggregate_quantity'] );
		$applied   = 'applied' === $data['outcome'] && 'rule_applied' === $data['reason'] && $effective < $base && null !== $rule;
		$unchanged = 'unchanged' === $data['outcome'] && in_array( $data['reason'], self::UNCHANGED, true ) && $effective === $base
			&& match ( $data['reason'] ) {
				'native_zero'       => 0 === $base,
				'no_matching_rule' => null === $rule && 0 < $base,
				default            => null !== $rule && 0 < $base,
			};
		if ( ! $applied && ! $unchanged ) {
			throw new InvalidArgumentException( 'Historical pricing evidence has an invalid outcome.' );
		}

		// Rebuild from checked scalars to avoid retaining input references and to keep a canonical field order.
		$data['rule'] = $rule;
		$fields       = [];
		foreach ( self::FIELDS as $name ) {
			$fields[ $name ] = $data[ $name ];
		}
		return new self( $fields );
	}

	public function fields(): array {
		return $this->fields;
	}

	private static function unitMinor( mixed $value, int $scale ): int {
		if ( ! is_string( $value ) || ! preg_match( '/\A(?:0|[1-9][0-9]{0,8})\z/', $value ) ) {
			throw new InvalidArgumentException( 'Historical pricing evidence has an invalid amount.' );
		}
		return Money::parse( Money::format( (int) $value, $scale ), $scale );
	}

	private static function rule( mixed $rule, int $quantity ): ?array {
		if ( null === $rule ) {
			return null;
		}
		if ( ! is_array( $rule ) ) {
			throw new InvalidArgumentException( 'Historical pricing evidence has an invalid rule.' );
		}
		RuleDefinition::exactKeys( $rule, [ 'id', 'version', 'label', 'kind', 'min_quantity' ] );
		if ( ! is_string( $rule['kind'] ) || ! isset( RuleDefinition::KINDS[ $rule['kind'] ] )
			|| ! Quantity::isSupported( $rule['min_quantity'] ) || $rule['min_quantity'] > $quantity
			|| RuleDefinition::label( $rule['label'] ) !== $rule['label'] ) {
			throw new InvalidArgumentException( 'Historical pricing evidence has an invalid rule.' );
		}
		return [
			'id'           => RuleDefinition::positiveId( $rule['id'] ),
			'version'      => RuleDefinition::positiveId( $rule['version'] ),
			'label'        => $rule['label'],
			'kind'         => $rule['kind'],
			'min_quantity' => $rule['min_quantity'],
		];
	}
}
