<?php
/**
 * Authorized rule administration and coherent configuration snapshots.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Application\Rules;

use Closure;
use InvalidArgumentException;
use SabbirTechLabs\TradeMatrix\Domain\RuleDefinition;
use SabbirTechLabs\TradeMatrix\Infrastructure\Rules\RuleStore;
use SabbirTechLabs\TradeMatrix\Infrastructure\Rules\WooBinding;

final class RuleService {

	private readonly MutationRunner $mutations;

	public function __construct( Closure $authorize, ?Closure $connectionScope = null ) {
		$this->mutations = new MutationRunner( $authorize, $connectionScope );
	}

	public function list( int $actorId, int $page = 1, int $perPage = 20, ?string $status = null, ?string $search = null ): array {
		$this->mutations->assertAuthorized( $actorId );
		if ( $page < 1 || $page > 10000 || $perPage < 1 || $perPage > 100
			|| ( null !== $status && ! isset( RuleDefinition::STATUSES[ $status ] ) )
			|| ( null !== $search && ! preg_match( '/\A[^\p{C}]{0,80}\z/u', $search ) ) ) {
			throw RuleException::invalid( 'The requested rule filters are unsupported.' );
		}

		$live = WooBinding::current();
		return $this->mutations->read(
			static fn ( RuleStore $store, array $config ): array => self::ruleReadMetadata( $store, $config, $live ) + $store->summaries(
				$page,
				$perPage,
				null === $status ? null : RuleDefinition::STATUSES[ $status ],
				$search
			)
		);
	}

	public function get( int $actorId, string $id ): array {
		$this->mutations->assertAuthorized( $actorId );
		$id   = self::input( static fn (): string => RuleDefinition::positiveId( $id ) );
		$live = WooBinding::current();
		return $this->mutations->read(
			static fn ( RuleStore $store, array $config ): array => self::ruleReadMetadata( $store, $config, $live ) + array( 'rule' => self::requireRule( $store, $id ) )
		);
	}

	/**
	 * Get an internal consistent snapshot for authorized pricing consumers.
	 *
	 * @return array
	 */
	public function snapshot(): array {
		$live = WooBinding::current();
		return $this->mutations->read(
			static function ( RuleStore $store, array $config ) use ( $live ): array {
				$binding = WooBinding::stored( $config );
				$live    = WooBinding::verified( $store, $live );
				$rules   = $store->active();
				$review  = null !== $config['binding_pending_token'] || (bool) $config['review_required'] || $live !== $binding;

				foreach ( $rules as &$rule ) {
					$rule['quarantined'] = null !== $rule['binding'] && $rule['binding'] !== $live;
					$review             = $review || $rule['quarantined'];
				}
				unset( $rule );

				return self::metadata( $config ) + array(
					'binding'         => $binding,
					'review_required' => $review,
					'enabled'         => ! $review && (bool) $config['enabled'],
					'rules'           => $rules,
				);
			}
		);
	}

	public function create( int $actorId, string $epoch, string $requestId, array $body, ?array $expectedBinding = null ): array {
		$this->mutations->assertAuthorized( $actorId );
		$input           = self::input( static fn (): array => RuleDefinition::normalize( $body ) );
		$expectedBinding = self::bindingExpectation( $input, $expectedBinding );
		$live            = WooBinding::current();
		return $this->run(
			$actorId,
			$epoch,
			$requestId,
			'POST /rules',
			null === $expectedBinding ? $input : array( 'rule' => $input, 'expected_binding' => $expectedBinding ),
			static function ( RuleStore $store, array $config ) use ( $input, $live, $expectedBinding ): array {
				$binding = self::validateWrite( $store, $config, $live, $input, null, $expectedBinding );
				$id      = $store->insert( $input, $binding );
				return self::result( $store, $config, $id, '1' );
			}
		);
	}

	public function update( int $actorId, string $epoch, string $requestId, string $id, string $expectedVersion, array $body, ?array $expectedBinding = null ): array {
		$this->mutations->assertAuthorized( $actorId );
		self::validateReference( $id, $expectedVersion );
		$input           = self::input( static fn (): array => RuleDefinition::normalize( $body ) );
		$expectedBinding = self::bindingExpectation( $input, $expectedBinding );
		$live            = WooBinding::current();
		return $this->run(
			$actorId,
			$epoch,
			$requestId,
			'PATCH /rules/{id}',
			null === $expectedBinding ? array( $id, $expectedVersion, $input ) : array( $id, $expectedVersion, $input, $expectedBinding ),
			static function ( RuleStore $store, array $config ) use ( $id, $expectedVersion, $input, $live, $expectedBinding ): array {
				self::expectedRule( $store, $id, $expectedVersion );
				$binding = self::validateWrite( $store, $config, $live, $input, $id, $expectedBinding );
				$version = RuleDefinition::increment( $expectedVersion );
				$store->replace( $id, $expectedVersion, $version, $input, $binding );
				return self::result( $store, $config, $id, $version );
			}
		);
	}

	public function cloneRule( int $actorId, string $epoch, string $requestId, string $id, string $expectedVersion, ?string $label = null ): array {
		$this->mutations->assertAuthorized( $actorId );
		self::validateReference( $id, $expectedVersion );
		if ( null !== $label ) {
			$label = self::input( static fn (): string => RuleDefinition::label( $label ) );
		}
		$live = WooBinding::current();

		return $this->run(
			$actorId,
			$epoch,
			$requestId,
			'POST /rules/{id}/clone',
			array( $id, $expectedVersion, $label ),
			static function ( RuleStore $store, array $config ) use ( $id, $expectedVersion, $label, $live ): array {
				$source          = self::requireRule( $store, $id );
				$input           = $source['body'];
				$input['status'] = 'draft';
				$input['label']  = $label ?? $input['label'];
				self::assertVersion( $source, $expectedVersion );
				if ( null !== $source['binding'] && $source['binding'] !== $live ) {
					throw RuleException::conflict( 'The source rule currency binding has changed.' );
				}
				$binding = self::validateWrite( $store, $config, $live, $input );
				$newId   = $store->insert( $input, $binding );
				return self::result( $store, $config, $newId, '1' );
			}
		);
	}

	public function enable( int $actorId, string $epoch, string $requestId, string $id, string $expectedVersion ): array {
		return $this->changeStatus( $actorId, $epoch, $requestId, $id, $expectedVersion, 'active', 'enable' );
	}

	public function disable( int $actorId, string $epoch, string $requestId, string $id, string $expectedVersion ): array {
		return $this->changeStatus( $actorId, $epoch, $requestId, $id, $expectedVersion, 'disabled', 'disable' );
	}

	public function archive( int $actorId, string $epoch, string $requestId, string $id, string $expectedVersion ): array {
		return $this->changeStatus( $actorId, $epoch, $requestId, $id, $expectedVersion, 'archived', 'archive' );
	}

	private function changeStatus(
		int $actorId,
		string $epoch,
		string $requestId,
		string $id,
		string $expectedVersion,
		string $status,
		string $operation
	): array {
		$this->mutations->assertAuthorized( $actorId );
		self::validateReference( $id, $expectedVersion );
		$live = WooBinding::current();

		return $this->run(
			$actorId,
			$epoch,
			$requestId,
			'POST /rules/{id}/' . $operation,
			array( $id, $expectedVersion ),
			static function ( RuleStore $store, array $config ) use ( $id, $expectedVersion, $status, $live ): array {
				$rule = self::expectedRule( $store, $id, $expectedVersion );
				if ( 'active' === $status ) {
					$input           = $rule['body'];
					$input['status'] = 'active';
					$binding         = self::validateWrite( $store, $config, $live, $input, $id );
					if ( $binding !== $rule['binding'] ) {
						throw RuleException::conflict( 'Update the fixed amount for the current binding before enabling.' );
					}
				}

				$version = RuleDefinition::increment( $expectedVersion );
				$store->setStatus( $id, $expectedVersion, $version, $status );
				return self::result( $store, $config, $id, $version );
			}
		);
	}

	private function run( int $actorId, string $epoch, string $requestId, string $action, array $payload, Closure $apply ): array {
		return $this->mutations->mutate(
			$actorId,
			$epoch,
			$requestId,
			$action,
			RuleStore::RULE_RESOURCE,
			$payload,
			$apply,
			static function ( RuleStore $store, array $reference ): array {
				$rule = self::requireRule( $store, $reference['id'] );
				if ( $rule['version'] === $reference['version'] ) {
					$reference['rule'] = $rule;
				}
				return $reference;
			}
		);
	}

	private static function bindingExpectation( array $input, ?array $expected ): ?array {
		if ( null === $expected ) {
			return null;
		}
		if ( ! RuleDefinition::hasFixedAmount( $input ) || count( $expected ) !== 2 || ! isset( $expected['currency'], $expected['decimals'] )
			|| ! is_string( $expected['currency'] ) || ! preg_match( '/\A[A-Z]{3}\z/', $expected['currency'] )
			|| ! in_array( $expected['decimals'], array( 0, 2, 3 ), true ) ) {
			throw RuleException::invalid( 'Supply the exact currency and supported decimal precision for a fixed-money rule.' );
		}
		return array( 'currency' => $expected['currency'], 'decimals' => $expected['decimals'] );
	}

	private static function validateWrite(
		RuleStore $store,
		array $config,
		?array $live,
		array $body,
		?string $id = null,
		?array $expectedBinding = null
	): ?array {
		$fixed = RuleDefinition::hasFixedAmount( $body );
		if ( $fixed || 'active' === $body['status'] ) {
			$live = WooBinding::verified( $store, $live );
			if ( null !== $expectedBinding && $expectedBinding !== $live ) {
				throw new RuleException( 'tmx_rule_binding_conflict', 409, 'Store currency or precision changed. Review the current binding and the fixed amounts before saving.' );
			}
			if ( null !== $config['binding_pending_token'] || WooBinding::stored( $config ) !== $live ) {
				throw RuleException::conflict( 'Review the store currency and precision before saving this rule.' );
			}
		}

		self::input(
			static function () use ( $fixed, $live, $store, $body ): void {
				if ( $fixed ) {
					RuleDefinition::validateScale( $body, $live['decimals'] );
				}
				$store->validateTargets( $body['target'] );
			}
		);
		if ( 'active' === $body['status'] && $store->activeCount( $id ) >= 500 ) {
			throw RuleException::conflict( 'The active rule limit has been reached.' );
		}

		return $fixed ? $live : null;
	}

	private static function requireRule( RuleStore $store, string $id ): array {
		$rule = $store->get( $id );
		if ( null === $rule ) {
			throw new RuleException( 'tmx_rule_missing', 404, 'The requested rule does not exist.' );
		}
		return $rule;
	}

	private static function expectedRule( RuleStore $store, string $id, string $expectedVersion ): array {
		$rule = self::requireRule( $store, $id );
		self::assertVersion( $rule, $expectedVersion );
		if ( 'archived' === $rule['body']['status'] ) {
			throw RuleException::conflict( 'Archived rules cannot be changed.' );
		}
		return $rule;
	}

	private static function assertVersion( array $rule, string $expectedVersion ): void {
		if ( $rule['version'] !== $expectedVersion ) {
			throw RuleException::conflict( 'The rule changed. Reload its current version.' );
		}
	}

	private static function validateReference( string $id, string $expectedVersion ): void {
		self::input(
			static function () use ( $id, $expectedVersion ): void {
				RuleDefinition::positiveId( $id );
				RuleDefinition::positiveId( $expectedVersion );
			}
		);
	}

	private static function ruleReadMetadata( RuleStore $store, array $config, ?array $live ): array {
		return self::metadata( $config ) + array( 'current_binding' => WooBinding::verified( $store, $live ) );
	}

	private static function metadata( array $config ): array {
		return array( 'epoch' => bin2hex( $config['cache_epoch'] ), 'revision' => (string) $config['pricing_revision'] );
	}

	private static function result( RuleStore $store, array $config, string $id, string $version ): array {
		return array( 'id' => $id, 'version' => $version, 'revision' => $store->advanceRevision( $config ) );
	}

	private static function input( Closure $validate ): mixed {
		try {
			return $validate();
		} catch ( InvalidArgumentException $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Only fixed validation messages reach the JSON response.
			throw RuleException::invalid( $error->getMessage() );
		}
	}
}
