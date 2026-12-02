<?php
/**
 * Canonical foundation rule input.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Domain;

use InvalidArgumentException;

final class RuleDefinition {

	public const STATUSES = array( 'draft' => 0, 'active' => 1, 'archived' => 2, 'disabled' => 3 );
	public const GROUPS   = array( 'standard' => 1, 'vip' => 2 );
	public const TARGETS  = array( 'all' => 0, 'product' => 1, 'category' => 2 );
	public const MODES    = array( 'flat' => 0, 'tiered' => 1 );
	public const KINDS    = array( 'percent' => 1, 'amount_off' => 2, 'fixed_price' => 3 );

	/**
	 * Validate and order an entire aggregate before hashing or persisting it.
	 *
	 * @param array $body Input values.
	 * @param bool  $stored Allow the terminal archive state when reading.
	 * @return array
	 */
	public static function normalize( array $body, bool $stored = false ): array {
		self::exactKeys( $body, array( 'label', 'status', 'priority', 'groups', 'target', 'mode', 'allow_zero', 'tiers' ) );

		$label  = self::label( $body['label'] );
		$status = self::enum( $body['status'], self::STATUSES );
		if ( ! $stored && 'archived' === $status ) {
			throw new InvalidArgumentException( 'Use the archive operation to archive a rule.' );
		}

		$priority = self::boundedInteger( $body['priority'], -32768, 32767 );
		$groups   = self::groups( $body['groups'] );
		$target   = self::target( $body['target'] );
		$mode     = self::enum( $body['mode'], self::MODES );

		if ( ! is_bool( $body['allow_zero'] ) ) {
			throw new InvalidArgumentException( 'The allow_zero value must be a boolean.' );
		}

		$tiers = self::tiers( $body['tiers'] );
		if ( 'flat' === $mode && ( 1 !== count( $tiers ) || 1 !== $tiers[0]['min_qty'] ) ) {
			throw new InvalidArgumentException( 'A flat rule requires a single tier at quantity one.' );
		}

		return array(
			'label'      => $label,
			'status'     => $status,
			'priority'   => $priority,
			'groups'     => $groups,
			'target'     => $target,
			'mode'       => $mode,
			'allow_zero' => $body['allow_zero'],
			'tiers'      => $tiers,
		);
	}

	public static function exactKeys( array $body, array $keys ): void {
		if ( count( $body ) !== count( $keys ) || array_diff( $keys, array_keys( $body ) ) ) {
			throw new InvalidArgumentException( 'Request fields do not match the expected shape.' );
		}
	}

	public static function label( mixed $label ): string {
		if ( ! is_string( $label ) || ! preg_match( '/\A[^\p{C}]{1,120}\z/u', $label ) || '' === trim( $label ) ) {
			throw new InvalidArgumentException( 'A rule label requires 1 to 120 printable characters.' );
		}

		return trim( $label );
	}

	public static function positiveId( mixed $id ): string {
		if ( ! is_string( $id ) || ! preg_match( '/\A[1-9][0-9]{0,18}\z/', $id ) || (string) (int) $id !== $id ) {
			throw new InvalidArgumentException( 'Identifiers and versions must be positive integer strings.' );
		}

		return $id;
	}

	public static function increment( string $integer ): string {
		if ( (string) PHP_INT_MAX === $integer ) {
			throw new \OverflowException( 'Revision or version limit was reached.' );
		}

		return (string) ( (int) self::positiveId( $integer ) + 1 );
	}

	public static function boundedInteger( mixed $value, int $minimum, int $maximum ): int {
		if ( ! is_int( $value ) || $value < $minimum || $value > $maximum ) {
			throw new InvalidArgumentException( 'An integer is outside the permitted range.' );
		}

		return $value;
	}

	public static function enum( mixed $value, array $allowed ): string {
		if ( ! is_string( $value ) || ! isset( $allowed[ $value ] ) ) {
			throw new InvalidArgumentException( 'An enumerated value is unsupported.' );
		}

		return $value;
	}

	public static function enumName( mixed $code, array $allowed ): string {
		$name = array_search( (int) $code, $allowed, true );
		if ( false === $name ) {
			throw new \UnexpectedValueException( 'Stored enum is unsupported.' );
		}

		return $name;
	}

	public static function hasFixedAmount( array $rule ): bool {
		foreach ( $rule['tiers'] as $tier ) {
			if ( 'percent' !== $tier['kind'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check a fixed-money rule against its explicit storage scale.
	 *
	 * @param array $rule Canonical input.
	 * @param int   $scale Currency scale.
	 */
	public static function validateScale( array $rule, int $scale ): void {
		foreach ( $rule['tiers'] as $tier ) {
			if ( 'percent' !== $tier['kind'] && strlen( explode( '.', $tier['value'], 2 )[1] ?? '' ) > $scale ) {
				throw new InvalidArgumentException( 'Fixed money exceeds the bound currency precision.' );
			}
		}
	}

	/**
	 * Format an exact database decimal at the applicable scale.
	 *
	 * @param string $value DECIMAL result.
	 * @param int    $scale Exact output scale.
	 * @return string
	 */
	public static function storedDecimal( string $value, int $scale ): string {
		$parts    = explode( '.', $value, 2 );
		$fraction = $parts[1] ?? '';

		if ( '' !== rtrim( substr( $fraction, $scale ), '0' ) ) {
			throw new \UnexpectedValueException( 'Stored amount exceeds its precision.' );
		}

		if ( 0 === $scale ) {
			return $parts[0];
		}

		return $parts[0] . '.' . str_pad( substr( $fraction, 0, $scale ), $scale, '0' );
	}

	private static function groups( mixed $value ): string|array {
		if ( 'all' === $value ) {
			return 'all';
		}

		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) < 1 || count( $value ) > 2 ) {
			throw new InvalidArgumentException( 'Select all wholesale groups or explicit managed groups.' );
		}

		$groups = array();
		foreach ( $value as $group ) {
			$group = self::enum( $group, self::GROUPS );
			if ( isset( $groups[ $group ] ) ) {
				throw new InvalidArgumentException( 'Duplicate groups are unsupported.' );
			}
			$groups[ $group ] = self::GROUPS[ $group ];
		}

		asort( $groups, SORT_NUMERIC );
		return array_keys( $groups );
	}

	private static function target( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			throw new InvalidArgumentException( 'A target is required.' );
		}
		self::exactKeys( $value, array( 'type', 'ids' ) );

		$type = self::enum( $value['type'], self::TARGETS );
		$ids  = $value['ids'];
		if ( ! is_array( $ids ) || ! array_is_list( $ids ) || count( $ids ) > 100 || ( 'all' === $type ) !== ( array() === $ids ) ) {
			throw new InvalidArgumentException( 'Target identifiers do not match the selected target type.' );
		}

		foreach ( $ids as $id ) {
			self::positiveId( $id );
		}
		if ( count( array_unique( $ids, SORT_STRING ) ) !== count( $ids ) ) {
			throw new InvalidArgumentException( 'Duplicate targets are unsupported.' );
		}

		usort( $ids, static fn ( string $left, string $right ): int => (int) $left <=> (int) $right );
		return array(
			'type' => $type,
			'ids'  => $ids,
		);
	}

	private static function tiers( mixed $value ): array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) < 1 || count( $value ) > 20 ) {
			throw new InvalidArgumentException( 'A rule requires one to twenty tiers.' );
		}

		$tiers = array();
		foreach ( $value as $tier ) {
			if ( ! is_array( $tier ) ) {
				throw new InvalidArgumentException( 'A tier must be an object.' );
			}

			self::exactKeys( $tier, array( 'min_qty', 'kind', 'value' ) );
			$quantity = self::boundedInteger( $tier['min_qty'], 1, 10000 );
			$kind     = self::enum( $tier['kind'], self::KINDS );
			$amount   = $tier['value'];

			if ( isset( $tiers[ $quantity ] ) ) {
				throw new InvalidArgumentException( 'Tier thresholds must be unique.' );
			}

			if ( ! is_string( $amount ) || ! preg_match( '/\A(?:0|[1-9][0-9]{0,5})(?:\.[0-9]{1,3})?\z/', $amount ) ) {
				throw new InvalidArgumentException( 'Tier values must be canonical nonnegative decimal strings.' );
			}

			if ( 'percent' === $kind ) {
				$parts    = explode( '.', $amount, 2 );
				$fraction = $parts[1] ?? '';
				$whole    = (int) $parts[0];
				if ( strlen( $fraction ) > 2 || $whole > 100 || ( 100 === $whole && '' !== trim( $fraction, '0' ) ) ) {
					throw new InvalidArgumentException( 'Percent adjustments require zero to one hundred with at most two decimals.' );
				}
			}

			$tiers[ $quantity ] = array(
				'min_qty' => $quantity,
				'kind'    => $kind,
				'value'   => $amount,
			);
		}

		ksort( $tiers, SORT_NUMERIC );
		return array_values( $tiers );
	}
}
