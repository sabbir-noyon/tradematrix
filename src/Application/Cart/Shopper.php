<?php
/**
 * Authenticated shopper membership read from the verified primary.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Application\Cart;

use SabbirTechLabs\TradeMatrix\Application\Security\Authorization;
use SabbirTechLabs\TradeMatrix\Application\Security\Roles;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Connection;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Schema;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Tables;
use SabbirTechLabs\TradeMatrix\Infrastructure\Groups\Journal;
use SabbirTechLabs\TradeMatrix\Infrastructure\Rules\RuleStore;
use SabbirTechLabs\TradeMatrix\Infrastructure\Rules\WooBinding;

final class Shopper {

	public function read( bool $sessionMatches ): array {
		$actor = wp_get_current_user();
		if ( ! $actor->exists() ) {
			return [ 'group' => 'retail' ];
		}

		$managed = array_intersect( $actor->roles, [ Roles::STANDARD, Roles::VIP ] );
		if ( ! $managed && ! Authorization::eligible( $actor ) ) {
			return [ 'group' => 'retail' ];
		}
		if ( ! $sessionMatches ) {
			return [ 'group' => 'unresolved' ];
		}

		$live = WooBinding::current();
		$db   = Connection::open();
		try {
			$tables = Tables::forSite();
			( new Schema( $db, $tables ) )->assertReady();
			return $db->transaction(
				static function () use ( $db, $tables, $actor, $live ): array {
					$store   = new RuleStore( $db, $tables );
					$config  = $store->config();
					$subject = ( new Journal( $db, $tables ) )->subject( $actor->ID );
					$meta    = $tables->siteName( 'usermeta' );
					$rows    = $db->rows(
						"SELECT meta_value FROM {$meta} WHERE user_id = ? AND meta_key = ? LIMIT 2",
						[ $actor->ID, $tables->sitePrefix() . 'capabilities' ]
					);
					// Compare serialized bytes without instantiating untrusted metadata classes.
					$raw = count( $rows ) === 1 ? $rows[0]['meta_value'] : null;
					if ( $raw !== serialize( $actor->caps ) || null !== $subject['operation'] ) {
						return [ 'group' => 'unresolved' ];
					}

					$group = 'retail';
					if ( Authorization::eligible( $actor ) ) {
						foreach ( [ Roles::VIP => 'vip', Roles::STANDARD => 'standard' ] as $role => $eligible ) {
							if ( ! empty( $actor->caps[ $role ] ) && in_array( $role, $actor->roles, true ) ) {
								$group = $eligible;
								break;
							}
						}
					}
					if ( 'retail' !== $group && ! ( new Roles() )->ready() ) {
						return [ 'group' => 'unresolved' ];
					}
					return [
						'group'    => $group,
						'actor'    => $actor->ID,
						'subject'  => (string) $subject['revision'],
						'roles'    => hash( 'sha256', $raw ),
						'epoch'    => bin2hex( $config['cache_epoch'] ),
						'revision' => (string) $config['pricing_revision'],
						'binding'  => WooBinding::verified( $store, $live ),
					];
				},
				true
			);
		} finally {
			$db->close();
		}
	}
}
