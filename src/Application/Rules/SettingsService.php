<?php
/**
 * Authorized foundation settings, binding review, and restore epoch rotation.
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
use SabbirTechLabs\TradeMatrix\Infrastructure\Rules\RuleStore;
use SabbirTechLabs\TradeMatrix\Infrastructure\Rules\WooBinding;

final class SettingsService {

	private readonly MutationRunner $mutations;

	public function __construct( Closure $authorize ) {
		$this->mutations = new MutationRunner( $authorize );
	}

	public function get( int $actorId ): array {
		$this->mutations->assertAuthorized( $actorId );
		$live = WooBinding::current();
		return $this->mutations->read(
			static fn ( RuleStore $store, array $config ): array => self::projection( $store, $config, $live )
		);
	}

	public function update( int $actorId, string $epoch, string $requestId, string $expectedRevision, array $body ): array {
		$this->mutations->assertAuthorized( $actorId );
		$expectedRevision = self::revision( $expectedRevision );
		$input            = self::normalize( $body );
		$live             = WooBinding::current();

		return $this->mutations->mutate(
			$actorId,
			$epoch,
			$requestId,
			'PATCH /settings',
			RuleStore::CONFIG_RESOURCE,
			array( $expectedRevision, $input ),
			static function ( RuleStore $store, array $config ) use ( $expectedRevision, $input, $live ): array {
				self::requireRevision( $config, $expectedRevision );
				$binding  = WooBinding::stored( $config );
				$live     = WooBinding::verified( $store, $live );
				$pending  = null !== $config['binding_pending_token'];
				$review   = $pending || (bool) $config['review_required'] || $binding !== $live;
				$enabled  = $input['enabled'] ?? (bool) $config['enabled'];

				if ( $pending && ( isset( $input['acknowledge_binding'] ) || true === $enabled ) ) {
					throw RuleException::conflict( 'Resolve the pending monetary option write before acknowledging or enabling pricing.' );
				}

				if ( isset( $input['acknowledge_binding'] ) ) {
					if ( $input['acknowledge_binding'] !== $live ) {
						throw RuleException::conflict( 'The submitted currency and precision do not match current WooCommerce settings.' );
					}
					if ( $store->hasIncompatibleActiveFixedRules( $live['currency'], $live['decimals'] ) ) {
						throw RuleException::conflict( 'Disable or archive incompatible fixed-money rules before acknowledging the binding.' );
					}
					$binding = $live;
					$enabled = false;
					$review  = false;
				} elseif ( true === ( $input['enabled'] ?? null ) && ( $review || $store->hasIncompatibleActiveFixedRules( $binding['currency'], $binding['decimals'] ) ) ) {
					throw RuleException::conflict( 'Review the store binding before enabling pricing configuration.' );
				}

				$revision = $store->updateConfig( $config, $enabled && ! $review, $binding['currency'], $binding['decimals'], $review, $config['cache_epoch'] );

				return array( 'id' => '1', 'version' => $revision, 'revision' => $revision );
			},
			static function ( RuleStore $store, array $reference ) use ( $live ): array {
				$config = $store->config();
				if ( (string) $config['pricing_revision'] === $reference['revision'] ) {
					$reference['settings'] = self::projection( $store, $config, $live );
				}
				return $reference;
			}
		);
	}

	/**
	 * Rotate after restoring data and before admitting traffic. Call from a trusted operator CLI.
	 *
	 * @param int    $actorId Authorized settings operator.
	 * @param string $expectedRevision Current restored revision supplied by the operator.
	 * @return array
	 */
	public function rotateEpoch( int $actorId, string $expectedRevision ): array {
		$this->mutations->assertAuthorized( $actorId );
		$expectedRevision = self::revision( $expectedRevision );
		$epoch            = random_bytes( 16 );
		$live             = WooBinding::current();

		try {
			return $this->mutations->withConnection(
				static function ( Connection $db, RuleStore $store ) use ( $expectedRevision, $epoch, $live ): array {
					return $db->transaction(
						static function () use ( $store, $expectedRevision, $epoch, $live ): array {
							$config  = $store->config( true );
							$binding = WooBinding::stored( $config );
							self::requireRevision( $config, $expectedRevision );
							if ( null !== $config['binding_pending_token'] ) {
								throw RuleException::conflict( 'Resolve the pending monetary option write before rotating the restore epoch.' );
							}
							if ( $store->hasPendingGroupOperations() ) {
								throw RuleException::conflict( 'Resolve pending group operations before rotating the restore epoch.' );
							}
							$store->updateConfig( $config, false, $binding['currency'], $binding['decimals'], true, $epoch );
							return self::projection( $store, $store->config(), $live );
						}
					);
				}
			);
		} catch ( AmbiguousCommit $error ) {
			$this->mutations->assertAuthorized( $actorId );

			try {
				return $this->mutations->withConnection(
					static function ( Connection $db, RuleStore $store ) use ( $epoch, $live ): array {
						return $db->transaction(
							static function () use ( $store, $epoch, $live ): array {
								$config = $store->config( true );
								if ( ! hash_equals( $epoch, $config['cache_epoch'] ) ) {
									throw RuleException::unavailable();
								}
								return self::projection( $store, $config, $live );
							}
						);
					}
				);
			} catch ( RuntimeException | InvalidArgumentException $reconciliation ) {
				throw new RuleException( 'tmx_indeterminate', 503, 'Epoch rotation outcome is indeterminate. Inspect current configuration before taking further action.' );
			}
		} catch ( RuleException $error ) {
			throw $error;
		} catch ( RuntimeException | InvalidArgumentException $error ) {
			throw RuleException::unavailable();
		}
	}

	/**
	 * Inspect the durable observation as an authorized operator.
	 *
	 * @param int $actorId Settings actor.
	 * @return array
	 */
	public function bindingObservation( int $actorId ): array {
		$this->mutations->assertAuthorized( $actorId );
		return $this->mutations->read(
			static fn ( RuleStore $store, array $config ): array => array(
				'revision' => (string) $config['pricing_revision'],
				'token'    => null === $config['binding_pending_token'] ? null : bin2hex( $config['binding_pending_token'] ),
			)
		);
	}

	/**
	 * Resolve a pending observation only after the operator has drained prior option writers.
	 *
	 * @param int    $actorId Settings actor.
	 * @param string $expectedRevision Revision observed after draining writers.
	 * @param string $expectedToken Token observed after draining writers.
	 * @return array
	 */
	public function reconcileBindingAfterDrain( int $actorId, string $expectedRevision, string $expectedToken ): array {
		$this->mutations->assertAuthorized( $actorId );
		$expectedRevision = self::revision( $expectedRevision );
		if ( ! preg_match( '/\A[0-9a-f]{32}\z/', $expectedToken ) ) {
			throw RuleException::invalid( 'A valid observation token is required.' );
		}

		$live = WooBinding::current();
		try {
			return $this->mutations->withConnection(
				static function ( Connection $db, RuleStore $store ) use ( $expectedRevision, $expectedToken, $live ): array {
					return $db->transaction(
						static function () use ( $store, $expectedRevision, $expectedToken, $live ): array {
							$config = $store->config( true );
							self::requireRevision( $config, $expectedRevision );
							$token = $config['binding_pending_token'];
							if ( ! is_string( $token ) || ! hash_equals( bin2hex( $token ), $expectedToken ) ) {
								throw RuleException::conflict( 'The pending monetary observation changed. Inspect the current status.' );
							}
							$store->clearBindingObservation( $config, $token );

							return self::projection( $store, $store->config(), $live );
						}
					);
				}
			);
		} catch ( AmbiguousCommit $error ) {
			throw new RuleException( 'tmx_indeterminate', 503, 'The monetary observation outcome is indeterminate. Inspect the current status before taking further action.' );
		} catch ( RuleException $error ) {
			throw $error;
		} catch ( RuntimeException | InvalidArgumentException $error ) {
			throw RuleException::unavailable();
		}
	}

	private static function normalize( array $body ): array {
		$input = array();
		if ( array() === $body || array_diff( array_keys( $body ), array( 'enabled', 'acknowledge_binding' ) ) ) {
			throw RuleException::invalid( 'Settings accept an enabled flag or an explicit binding acknowledgement.' );
		}

		if ( array_key_exists( 'enabled', $body ) ) {
			if ( ! is_bool( $body['enabled'] ) ) {
				throw RuleException::invalid( 'The enabled flag must be a boolean.' );
			}
			$input['enabled'] = $body['enabled'];
		}

		if ( array_key_exists( 'acknowledge_binding', $body ) ) {
			$binding = $body['acknowledge_binding'];
			if ( ! is_array( $binding ) || 2 !== count( $binding ) || ! isset( $binding['currency'], $binding['decimals'] )
				|| ! is_string( $binding['currency'] ) || ! preg_match( '/\A[A-Z]{3}\z/', $binding['currency'] )
				|| ! in_array( $binding['decimals'], array( 0, 2, 3 ), true ) ) {
				throw RuleException::invalid( 'Supply the exact currency and supported decimal precision to acknowledge the binding.' );
			}
			if ( true === ( $input['enabled'] ?? null ) ) {
				throw RuleException::invalid( 'Acknowledge the binding before enabling pricing configuration.' );
			}

			$input['acknowledge_binding'] = array( 'currency' => $binding['currency'], 'decimals' => $binding['decimals'] );
		}

		return $input;
	}

	private static function projection( RuleStore $store, array $config, ?array $live ): array {
		$binding = WooBinding::stored( $config );
		$live    = WooBinding::verified( $store, $live );
		$pending = null !== $config['binding_pending_token'];
		$review  = $pending || (bool) $config['review_required'] || $binding !== $live
			|| $store->hasIncompatibleActiveFixedRules( $binding['currency'], $binding['decimals'] );

		return array(
			'epoch'              => bin2hex( $config['cache_epoch'] ),
			'revision'           => (string) $config['pricing_revision'],
			'binding'            => $binding,
			'current_binding'    => $live,
			'review_required'    => $review,
			'observation_pending' => $pending,
			'enabled'            => ! $review && (bool) $config['enabled'],
			'enabled_requested'  => (bool) $config['enabled'],
			'purge_on_uninstall' => false,
		);
	}

	private static function revision( string $value ): string {
		try {
			return RuleDefinition::positiveId( $value );
		} catch ( InvalidArgumentException $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Only fixed validation messages reach the JSON response.
			throw RuleException::invalid( $error->getMessage() );
		}
	}

	private static function requireRevision( array $config, string $expectedRevision ): void {
		if ( (string) $config['pricing_revision'] !== $expectedRevision ) {
			throw RuleException::conflict( 'TradeMatrix configuration changed. Reload the current revision.' );
		}
	}
}
