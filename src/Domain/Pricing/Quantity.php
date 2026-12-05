<?php
/**
 * Integer volume quantities grouped by exact purchasable item.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Domain\Pricing;

use InvalidArgumentException;

final class Quantity {

	public static function isSupported( mixed $quantity ): bool {
		return is_int( $quantity ) && $quantity >= 1 && $quantity <= Money::MAX_QUANTITY;
	}

	/**
	 * Sum split line quantities for one exact purchasable item.
	 *
	 * Grouping by item ID belongs to the caller.
	 *
	 * @param iterable $quantities Positive integer line quantities.
	 * @return int
	 */
	public static function aggregate( iterable $quantities ): int {
		$aggregate = 0;
		foreach ( $quantities as $quantity ) {
			if ( ! self::isSupported( $quantity ) ) {
				throw new InvalidArgumentException( 'An item quantity is outside the supported integer range.' );
			}
			$aggregate = Money::checkedAdd( $aggregate, $quantity );
			if ( $aggregate > Money::MAX_QUANTITY ) {
				throw new InvalidArgumentException( 'The aggregate item quantity exceeds the supported limit.' );
			}
		}

		if ( 0 === $aggregate ) {
			throw new InvalidArgumentException( 'An aggregate item quantity requires at least one line.' );
		}

		return $aggregate;
	}
}
