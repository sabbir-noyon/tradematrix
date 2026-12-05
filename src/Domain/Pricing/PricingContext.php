<?php
/**
 * Inputs to one pure pricing evaluation.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Domain\Pricing;

use DateTimeImmutable;
use InvalidArgumentException;
use SabbirTechLabs\TradeMatrix\Domain\RuleDefinition;

final readonly class PricingContext {

	/** @var list<string> */
	public array $categoryIds;
	public ?int $quantity;

	/**
	 * Create a context resolved by a trusted application boundary.
	 *
	 * @param string            $currency Store currency.
	 * @param int               $decimals Store precision.
	 * @param string            $group Effective group. Guests use retail.
	 * @param string|null       $productId Product ID, or parent ID for a variation.
	 * @param string|null       $variationId Exact variation ID, when applicable.
	 * @param array             $categoryIds Direct category IDs of the product or variation parent.
	 * @param string|null       $basePrice Canonical native or explicit simulated amount. Null means unpriced.
	 * @param mixed             $quantity Quantity already grouped by exact purchasable item.
	 * @param bool              $supportedProduct Whether the adapter determined the item is eligible.
	 * @param DateTimeImmutable $evaluatedAt Frozen evaluation time.
	 */
	public function __construct(
		public string $currency,
		public int $decimals,
		public string $group,
		public ?string $productId,
		public ?string $variationId,
		array $categoryIds,
		public ?string $basePrice,
		mixed $quantity,
		public bool $supportedProduct,
		public DateTimeImmutable $evaluatedAt
	) {
		if ( ! preg_match( '/\A[A-Z]{3}\z/', $currency ) || ! in_array( $group, array( 'retail', 'standard', 'vip', 'unresolved' ), true ) ) {
			throw new InvalidArgumentException( 'The pricing currency or customer group is invalid.' );
		}

		if ( null !== $productId ) {
			RuleDefinition::positiveId( $productId );
		}
		if ( null !== $variationId ) {
			RuleDefinition::positiveId( $variationId );
			if ( null === $productId || $productId === $variationId ) {
				throw new InvalidArgumentException( 'A variation must have a distinct parent product.' );
			}
		}

		$directCategories = array();
		foreach ( $categoryIds as $category ) {
			$directCategories[] = RuleDefinition::positiveId( $category );
		}
		$this->categoryIds = array_values( array_unique( $directCategories, SORT_STRING ) );
		$this->quantity    = Quantity::isSupported( $quantity ) ? $quantity : null;
	}

	public function purchasableItemId(): ?string {
		return $this->variationId ?? $this->productId;
	}
}
