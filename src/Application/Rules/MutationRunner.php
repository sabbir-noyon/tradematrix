<?php
/**
 * Shared transaction and replay boundary for foundation rules and settings.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Application\Rules;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use SabbirTechLabs\TradeMatrix\Domain\RuleDefinition;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\AmbiguousCommit;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Connection;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Schema;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Tables;
use SabbirTechLabs\TradeMatrix\Infrastructure\Rules\RuleStore;

final class MutationRunner {

	private readonly Closure $connectionScope;

	public function __construct( private readonly Closure $authorize, ?Closure $connectionScope = null ) {
		$this->connectionScope = $connectionScope ?? $this->openConnection(...);
	}

	public function assertAuthorized( int $actorId ): void {
		if ( $actorId < 1 || true !== ( $this->authorize )( $actorId ) ) {
			throw new RuleException( 'tmx_forbidden', 403, 'You cannot perform this TradeMatrix operation.' );
		}
	}

	public function read( Closure $work ): array {
		try {
			return $this->withConnection(
				static fn ( Connection $db, RuleStore $store ): array => $db->transaction(
					static fn (): array => $work( $store, $store->config() ),
					true
				)
			);
		} catch ( RuleException $error ) {
			throw $error;
		} catch ( RuntimeException | InvalidArgumentException $error ) {
			throw RuleException::unavailable();
		}
	}

	/**
	 * Apply or reconcile one operation using its canonical content identity.
	 *
	 * @param int          $actorId Actor resolved server-side.
	 * @param string       $epoch Expected current epoch.
	 * @param string       $requestId RFC UUID.
	 * @param string       $action Stable route and method identity.
	 * @param int          $resourceType Receipt resource type.
	 * @param array        $payload Canonical request values.
	 * @param Closure      $apply Pinned operation returning id, version and revision.
	 * @param Closure|null $hydrate Optional projection inside the same transaction.
	 * @return array
	 */
	public function mutate(
		int $actorId,
		string $epoch,
		string $requestId,
		string $action,
		int $resourceType,
		array $payload,
		Closure $apply,
		?Closure $hydrate = null
	): array {
		$this->assertAuthorized( $actorId );

		if ( ! preg_match( '/\A[0-9a-f]{32}\z/', $epoch ) ) {
			throw RuleException::invalid( 'An operation epoch is required.' );
		}
		if ( ! preg_match( '/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i', $requestId ) ) {
			throw RuleException::invalid( 'A valid request UUID is required.' );
		}

		$operationId = hex2bin( str_replace( '-', '', $requestId ) );
		$body        = array( $epoch, $action, (string) $actorId, $resourceType, $payload );
		$digest      = hash( 'sha256', json_encode( $body, JSON_THROW_ON_ERROR ), true );

		$run = static function ( Connection $db, RuleStore $store, bool $reconcile ) use ( $epoch, $operationId, $digest, $resourceType, $apply, $hydrate ): array {
			return $db->transaction(
				static function () use ( $store, $epoch, $operationId, $digest, $resourceType, $apply, $hydrate, $reconcile ): array {
					$config = $store->config( true );
					if ( ! hash_equals( bin2hex( $config['cache_epoch'] ), $epoch ) ) {
						throw RuleException::conflict( 'The operation epoch changed. Reload current TradeMatrix state.' );
					}

					$receipt = $store->receipt( $operationId );
					if ( null !== $receipt ) {
						if ( ! hash_equals( $receipt['request_digest'], $digest ) || $resourceType !== (int) $receipt['resource_type'] ) {
							throw RuleException::conflict( 'This request UUID is already bound to another operation.' );
						}
						if ( 1 !== (int) $receipt['outcome'] ) {
							throw RuleException::unavailable();
						}

						$reference = array(
							'id'       => RuleDefinition::positiveId( (string) $receipt['resource_id'] ),
							'version'  => RuleDefinition::positiveId( (string) $receipt['resource_version'] ),
							'revision' => RuleDefinition::positiveId( (string) $receipt['pricing_revision'] ),
						);
					} elseif ( $reconcile ) {
						// Acquiring the config lock after an uncertain commit serializes with the previous writer.
						throw new RuleException( 'tmx_retry_same_request', 503, 'No committed receipt was found. Retry using the same request UUID.' );
					} else {
						$reference = $apply( $store, $config );
						$store->addReceipt( $operationId, $digest, $resourceType, $reference );
					}

					$reference['epoch']    = $epoch;
					$reference['replayed'] = null !== $receipt;
					return null === $hydrate ? $reference : $hydrate( $store, $reference );
				}
			);
		};

		try {
			$result = $this->withConnection( static fn ( Connection $db, RuleStore $store ): array => $run( $db, $store, false ) );
		} catch ( AmbiguousCommit $error ) {
			$this->assertAuthorized( $actorId );
			try {
				$result = $this->withConnection( static fn ( Connection $db, RuleStore $store ): array => $run( $db, $store, true ) );
			} catch ( RuleException $reconciliation ) {
				throw $reconciliation;
			} catch ( RuntimeException | InvalidArgumentException $reconciliation ) {
				throw new RuleException( 'tmx_indeterminate', 503, 'The outcome is indeterminate. Retry using the same request UUID.' );
			}
		} catch ( RuleException $error ) {
			throw $error;
		} catch ( InvalidArgumentException $error ) {
			// Potentially invalid persisted content must not leak in a response.
			throw RuleException::unavailable();
		} catch ( RuntimeException $error ) {
			throw RuleException::unavailable();
		}

		if ( $result['replayed'] ) {
			$this->assertAuthorized( $actorId );
		}
		return $result;
	}

	public function withConnection( Closure $work ): array {
		return ( $this->connectionScope )( $work );
	}

	private function openConnection( Closure $work ): array {
		$db = Connection::open();
		try {
			$tables = Tables::forSite();
			( new Schema( $db, $tables ) )->assertReady();
			return $work( $db, new RuleStore( $db, $tables ) );
		} finally {
			$db->close();
		}
	}
}
