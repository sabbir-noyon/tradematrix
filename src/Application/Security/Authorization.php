<?php

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Application\Security;

use WP_User;

final class Authorization {
	public static function rules( int $actorId ): bool {
		return $actorId > 0 && user_can( $actorId, 'manage_woocommerce' ) && user_can( $actorId, Roles::RULES );
	}

	public static function settings( int $actorId ): bool {
		return self::administrator( $actorId ) && user_can( $actorId, Roles::SETTINGS );
	}

	public static function groups( int $actorId ): bool {
		return self::administrator( $actorId ) && user_can( $actorId, Roles::GROUPS );
	}

	public static function managesCustomer( int $actorId, int $targetId ): bool {
		return $targetId > 0 && $actorId !== $targetId && self::groups( $actorId )
			&& user_can( $actorId, 'edit_user', $targetId ) && user_can( $actorId, 'promote_user', $targetId );
	}

	public static function eligible( WP_User $user ): bool {
		if ( ! $user->exists() || array_intersect( [ 'customer', 'subscriber' ], $user->roles ) === []
			|| user_can( $user, 'manage_options' ) || user_can( $user, 'manage_woocommerce' ) ) {
			return false;
		}
		$ordinary = array_merge( $user->roles, [ 'read', 'level_0' ] );
		return array_diff( array_keys( array_filter( $user->allcaps ) ), $ordinary ) === [];
	}

	private static function administrator( int $actorId ): bool {
		$user = $actorId > 0 ? get_userdata( $actorId ) : false;
		return $user instanceof WP_User && in_array( 'administrator', $user->roles, true )
			&& user_can( $user, 'manage_options' ) && user_can( $user, 'manage_woocommerce' );
	}
}
