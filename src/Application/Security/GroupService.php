<?php

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Application\Security;

use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Connection;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Schema;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Tables;
use SabbirTechLabs\TradeMatrix\Infrastructure\Groups\Journal;
use WP_User;

final class GroupService {
	private const GROUPS = [ 'none' => 0, 'standard' => 1, 'vip' => 2 ];
	private const ROLES = [ 1 => Roles::STANDARD, 2 => Roles::VIP ];

	public function get( int $actor, int $target ): array {
		return $this->withSubject(
			$actor,
			$target,
			function ( Connection $db, Journal $journal, string $lock ) use ( $actor, $target ): array {
				return $this->view( $journal, $this->customer( $actor, $target ), $target );
			}
		);
	}

	public function assign( int $actor, int $target, string $epoch, string $requestId, string $token, string $group ): array {
		if ( preg_match( '/\A[0-9a-f]{32}\z/', $epoch ) !== 1
			|| preg_match( '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $requestId ) !== 1
			|| preg_match( '/\A[0-9a-f]{64}\z/', $token ) !== 1 || ! isset( self::GROUPS[ $group ] ) ) {
			throw new GroupException( 'tradematrix_invalid_request', 400, esc_html__( 'Invalid TradeMatrix membership request.', 'tradematrix' ) );
		}
		$uuid = str_replace( '-', '', $requestId );
		$desired = self::GROUPS[ $group ];
		$digest = hash( 'sha256', implode( ':', [ 'customer-group:PATCH', $epoch, $actor, $target, $token, $desired ] ) );

		return $this->withSubject(
			$actor,
			$target,
			function ( Connection $db, Journal $journal, string $lock ) use ( $actor, $target, $epoch, $token, $uuid, $desired, $digest ): array {
				$customer = $this->customer( $actor, $target );
				$mask = $this->mask( $customer );
				$native = $this->unmanagedRoles( $customer );
				$fingerprint = $this->fingerprint( $customer );
				$receipt = $db->transaction(
					function () use ( $db, $journal, $lock, $actor, $target, $epoch, $token, $uuid, $desired, $digest, $mask, $fingerprint ): ?array {
						$config = $journal->configuration( true );
						$this->requireLock( $db, $lock );
						if ( ! hash_equals( $config['epoch'], $epoch ) ) {
							throw GroupException::stale();
						}
						$receipt = $journal->receipt( $uuid );
						if ( $receipt !== null ) {
							if ( (int) $receipt['resource_type'] !== 3 || ! hash_equals( $receipt['digest'], $digest ) ) {
								throw GroupException::stale();
							}
							if ( (int) $receipt['outcome'] === 0 ) {
								throw GroupException::pending();
							}
							return $receipt;
						}
						$state = $journal->subject( $target, true );
						if ( $state['operation'] !== null ) {
							throw GroupException::pending();
						}
						$revision = (int) $state['revision'];
						if ( $revision === PHP_INT_MAX || ! hash_equals( $this->token( $epoch, $target, $revision, $fingerprint ), $token ) ) {
							throw GroupException::stale();
						}
						$journal->reserve( $uuid, $digest, $actor, $target, $mask, $desired, $revision );
						return null;
					}
				);
				if ( $receipt !== null ) {
					return $this->result( $journal, $actor, $target, $receipt, true );
				}

				// The committed journal remains pending if the worker loses its DB session.
				// Another normal request must never clear it or replace this writer.
				foreach ( [ $desired, ...array_keys( self::ROLES ) ] as $index => $bit ) {
					if ( $bit === 0 || ( $index > 0 && $bit === $desired ) ) {
						continue;
					}
					$customer = $this->customer( $actor, $target );
					if ( $this->unmanagedRoles( $customer ) !== $native ) {
						throw GroupException::pending();
					}
					$this->requireLock( $db, $lock );
					if ( $index === 0 ) {
						$customer->add_role( self::ROLES[ $bit ] );
					} else {
						$customer->remove_role( self::ROLES[ $bit ] );
					}
				}
				$customer = $this->customer( $actor, $target );
				if ( $this->unmanagedRoles( $customer ) !== $native || $this->mask( $customer ) !== $desired ) {
					throw GroupException::pending();
				}
				$receipt = $this->finish( $db, $journal, $lock, $target, $uuid, 1 );
				return $this->result( $journal, $actor, $target, $receipt, false );
			}
		);
	}

	/**
	 * Only the operator command invokes this after confirming all previous writers stopped.
	 */
	public function reconcileAfterDrain( int $actor, int $target ): array {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			throw GroupException::forbidden();
		}
		return $this->withSubject(
			$actor,
			$target,
			function ( Connection $db, Journal $journal, string $lock ) use ( $actor, $target ): array {
				$uuid = $journal->subject( $target )['operation'];
				if ( $uuid === null ) {
					throw GroupException::stale();
				}
				$pending = $journal->pending( $uuid, $target );
				$mask = $this->mask( $this->customer( $actor, $target ) );
				if ( $pending === null || ! in_array( $mask, [ (int) $pending['from_mask'], (int) $pending['desired_group'] ], true ) ) {
					throw GroupException::pending();
				}
				$outcome = $mask === (int) $pending['desired_group'] ? 1 : 2;
				return $this->result( $journal, $actor, $target, $this->finish( $db, $journal, $lock, $target, $uuid, $outcome ), false );
			}
		);
	}

	private function withSubject( int $actor, int $target, callable $work ): array {
		$this->customer( $actor, $target );
		$db = Connection::open();
		try {
			$tables = Tables::forSite();
			( new Schema( $db, $tables ) )->assertReady();
			$journal = new Journal( $db, $tables );
			$lock = 'tmx_g_' . substr( hash( 'sha256', DB_NAME . ':' . $tables->name( 'group_state' ) . ':' . $target ), 0, 56 );
			return $db->advisoryLock( $lock, static fn (): array => $work( $db, $journal, $lock ) );
		} finally {
			$db->close();
		}
	}

	private function finish( Connection $db, Journal $journal, string $lock, int $target, string $uuid, int $outcome ): array {
		return $db->transaction(
			function () use ( $db, $journal, $lock, $target, $uuid, $outcome ): array {
				$journal->configuration( true );
				$this->requireLock( $db, $lock );
				$state = $journal->subject( $target, true );
				if ( $state['operation'] !== $uuid || (int) $state['revision'] === PHP_INT_MAX ) {
					throw GroupException::pending();
				}
				$next = (int) $state['revision'] + 1;
				$journal->settle( $uuid, $target, $next, $outcome );
				return [ 'resource_version' => $next, 'outcome' => $outcome ];
			}
		);
	}

	private function requireLock( Connection $db, string $lock ): void {
		if ( ! $db->ownsLock( $lock ) ) {
			throw GroupException::pending();
		}
	}

	private function customer( int $actor, int $target ): WP_User {
		if ( ! Authorization::managesCustomer( $actor, $target ) || ! ( new Roles() )->ready() ) {
			throw GroupException::forbidden();
		}
		clean_user_cache( $target );
		$user = get_userdata( $target );
		if ( ! $user instanceof WP_User || ! Authorization::eligible( $user ) ) {
			throw GroupException::forbidden();
		}
		return $user;
	}

	private function view( Journal $journal, WP_User $user, int $target ): array {
		$config = $journal->configuration();
		$state = $journal->subject( $target );
		$revision = (int) $state['revision'];
		$mask = $this->mask( $user );
		return [
			'epoch'     => $config['epoch'],
			'id'        => (string) $target,
			'group'     => $mask > 1 ? 'vip' : ( $mask === 1 ? 'standard' : 'none' ),
			'revision'  => (string) $revision,
			'pending'   => $state['operation'] !== null,
			'token'     => $state['operation'] === null ? $this->token( $config['epoch'], $target, $revision, $this->fingerprint( $user ) ) : null,
		];
	}

	private function result( Journal $journal, int $actor, int $target, array $receipt, bool $replayed ): array {
		return [
			'revision' => (string) $receipt['resource_version'],
			'outcome'  => (int) $receipt['outcome'] === 1 ? 'applied' : 'failed',
			'replayed' => $replayed,
			'current'  => $this->view( $journal, $this->customer( $actor, $target ), $target ),
		];
	}

	private function mask( WP_User $user ): int {
		$result = 0;
		foreach ( self::ROLES as $bit => $role ) {
			if ( in_array( $role, $user->roles, true ) ) {
				$result |= $bit;
			}
		}
		return $result;
	}

	private function unmanagedRoles( WP_User $user ): array {
		$roles = array_values( array_diff( $user->roles, self::ROLES ) );
		sort( $roles, SORT_STRING );
		return $roles;
	}

	private function fingerprint( WP_User $user ): string {
		$roles = $user->roles;
		$caps = $user->caps;
		sort( $roles, SORT_STRING );
		ksort( $caps, SORT_STRING );
		return hash( 'sha256', serialize( [ $roles, $caps ] ) );
	}

	private function token( string $epoch, int $target, int $revision, string $fingerprint ): string {
		return hash_hmac( 'sha256', implode( ':', [ $epoch, $target, $revision, $fingerprint ] ), wp_salt( 'nonce' ) );
	}
}
