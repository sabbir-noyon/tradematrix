<?php

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Application\Security;

use RuntimeException;

final class Roles {
	public const STANDARD = 'tmx_wholesale_standard';
	public const VIP = 'tmx_wholesale_vip';
	public const RULES = 'tmx_manage_rules';
	public const GROUPS = 'tmx_manage_groups';
	public const SETTINGS = 'tmx_manage_settings';

	private const OWNERSHIP = 'tmx_managed_roles_v1';

	public function assertInstallable(): void {
		$state = get_option( self::OWNERSHIP, false );
		if ( $state !== false && $state !== 'reserved' && $state !== 'ready' ) {
			throw new RuntimeException( 'Unrecognized TradeMatrix role ownership.' );
		}
		foreach ( [ self::STANDARD, self::VIP ] as $name ) {
			$role = get_role( $name );
			if ( $role !== null && ( $state === false || $role->capabilities !== [] ) ) {
				throw new RuntimeException( 'A managed role name is already in use.' );
			}
		}
		if ( get_role( 'administrator' ) === null ) {
			throw new RuntimeException( 'The administrator role is unavailable.' );
		}
	}

	public function install(): void {
		$this->assertInstallable();
		if ( get_option( self::OWNERSHIP, false ) === false && ! add_option( self::OWNERSHIP, 'reserved', '', false ) ) {
			throw new RuntimeException( 'TradeMatrix could not reserve managed roles.' );
		}
		$labels = [
			self::STANDARD => __( 'Wholesale Standard', 'tradematrix' ),
			self::VIP      => __( 'Wholesale VIP', 'tradematrix' ),
		];
		foreach ( $labels as $name => $label ) {
			if ( get_role( $name ) === null ) {
				add_role( $name, $label, [] );
			}
		}
		$admin = get_role( 'administrator' );
		$changed = false;
		foreach ( [ self::RULES, self::GROUPS, self::SETTINGS ] as $capability ) {
			if ( ! $admin->has_cap( $capability ) ) {
				$admin->add_cap( $capability );
				$changed = true;
			}
		}
		if ( $changed || get_option( self::OWNERSHIP ) !== 'ready' ) {
			update_option( self::OWNERSHIP, 'ready', false );
		}
		if ( ! $this->ready() ) {
			throw new RuntimeException( 'TradeMatrix role installation could not be confirmed.' );
		}
	}

	public function ready(): bool {
		if ( get_option( self::OWNERSHIP ) !== 'ready' ) {
			return false;
		}
		foreach ( [ self::STANDARD, self::VIP ] as $name ) {
			if ( get_role( $name )?->capabilities !== [] ) {
				return false;
			}
		}
		return true;
	}
}
