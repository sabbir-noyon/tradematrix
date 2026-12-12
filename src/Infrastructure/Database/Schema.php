<?php

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Database;

use SabbirTechLabs\TradeMatrix\Domain\RuleDefinition;

final class Schema {

	public const VERSION       = 4;
	private const OWNER_OPTION = 'tmx_schema_owner_v1';

	public function __construct(
		private readonly Connection $db,
		private readonly Tables $tables
	) {
	}

	public function install( string $currency, int $scale ): void {
		if ( ! preg_match( '/\A[A-Z]{3}\z/', $currency ) || ! in_array( $scale, array( 0, 2, 3 ), true ) ) {
			throw new SchemaException( 'The store currency or decimal scale is unsupported.' );
		}
		if ( $this->tables->sitePrefix() !== Tables::forSite()->sitePrefix() ) {
			throw new SchemaException( 'The requested migration does not belong to the current site.' );
		}

		$identity = $this->db->row( 'SELECT DATABASE() AS current_database' );
		$lock     = 'tmx_schema_' . substr(
			hash( 'sha256', $identity['current_database'] . ':' . $this->tables->raw( 'config' ) ),
			0,
			48
		);

		$this->db->advisoryLock(
			$lock,
			function () use ( $currency, $scale, $lock ): void {
				$inspection = new SchemaInspection( $this->db, $this->tables );
				$found      = $inspection->inventory();
				$owner      = $this->owner();
				if ( $owner === null ) {
					if ( $found !== array() ) {
						throw new SchemaException( 'A TradeMatrix table name is already in use.' );
					}
					add_option( self::OWNER_OPTION, $this->ownerValue(), '', false );
				}
				$this->assertOwner();

				if ( ! isset( $found['config'] ) ) {
					if ( $found !== array() ) {
						throw new SchemaException( 'The TradeMatrix configuration table is missing.' );
					}
					$this->db->execute( SchemaDefinition::create( $this->tables, 'config' ) );
				}

				$bindingVersion = $inspection->hasBindingObservationColumn() ? 2 : 1;
				$inspection->assertTables( array( 'config' ), $bindingVersion );
				$config = $this->config();
				if ( $config === null ) {
					if ( 2 !== $bindingVersion || count( $found ) > ( isset( $found['config'] ) ? 1 : 0 ) ) {
						throw new SchemaException( 'Existing TradeMatrix data has no configuration row.' );
					}
					$this->db->execute(
						'INSERT INTO ' . $this->tables->name( 'config' )
						. ' (id, schema_version, pricing_revision, cache_epoch, currency, price_decimals, updated_at)'
						. ' VALUES (1, ?, 1, ?, ?, ?, UTC_TIMESTAMP(6))',
						array( self::VERSION, random_bytes( 16 ), $currency, $scale )
					);
					$config = $this->config();
				}

				$version = (int) ( $config['schema_version'] ?? 0 );
				$state   = (int) ( $config['schema_state'] ?? -1 );
				$review  = (int) ( $config['review_required'] ?? 0 );
				if ( ! in_array( $version, array( 1, 2, 3, self::VERSION ), true ) || ! in_array( $state, array( 0, 1 ), true )
					|| ( 0 === $state && 0 !== (int) $config['enabled'] )
					|| ( 1 === $bindingVersion && 1 !== $version )
					|| ( 2 === $bindingVersion && 1 === $version && ( 0 !== $state || 1 !== $review ) )
					|| ( self::VERSION === $version && 0 === $state && 0 !== $review )
				) {
					throw new SchemaException( 'The TradeMatrix migration state requires recovery.' );
				}

				if ( self::VERSION === $version && 1 === $state ) {
					$inspection->assertTables( Tables::KEYS );
					// Inactive WordPress requests cannot be observed. Every true reactivation requires a new review.
					$this->disarm( self::VERSION, false );
					return;
				}

				if ( 3 === $version ) {
					$this->upgradeCheckoutRuns( $inspection, $found, $state, $review );
					$this->markReady( $lock, $version );
					return;
				}

				$checkoutFound = array_intersect( Tables::CHECKOUT_KEYS, array_keys( $found ) );
				$checkoutResume = 0 === $state && ( 2 === $version || ( 1 === $version && 2 === $bindingVersion ) ) && 1 === $review;
				if ( $checkoutFound && ! $checkoutResume && ( self::VERSION !== $version || 0 !== $review ) ) {
					throw new SchemaException( 'A TradeMatrix checkout table name is already in use.' );
				}
				if ( $checkoutFound ) {
					$inspection->assertTables( $checkoutFound );
					foreach ( $checkoutFound as $key ) {
						if ( null !== $this->db->row( 'SELECT 1 FROM ' . $this->tables->name( $key ) . ' LIMIT 1' ) ) {
							throw new SchemaException( 'Checkout data already exists in an unfinished migration.' );
						}
					}
				}

				// Existing ready installations and interrupted upgrades cannot recreate missing foundation tables.
				if ( 0 === $state && 0 === $review ) {
					$this->createMissing( Tables::V2_KEYS, $found );
				}
				$inspection->assertTables( Tables::V2_KEYS, $bindingVersion );

				if ( 1 === $version ) {
					$this->upgradeBindingObservation( $bindingVersion );
				} elseif ( 2 === $version ) {
					$this->disarm( 2, true );
				}
				$this->createMissing( Tables::CHECKOUT_KEYS, $found );
				$inspection->assertTables( Tables::KEYS );
				$this->markReady( $lock, $version );
			}
		);
	}

	private function upgradeCheckoutRuns( SchemaInspection $inspection, array $found, int $state, int $review ): void {
		$inspection->assertTables( Tables::V3_KEYS, 3 );
		if ( 0 === $state && 1 !== $review ) {
			throw new SchemaException( 'The checkout receipt migration state requires recovery.' );
		}
		if ( isset( $found['checkout_run'] ) ) {
			if ( 1 === $state ) {
				throw new SchemaException( 'The checkout receipt table name is already in use.' );
			}
			$inspection->assertTables( [ 'checkout_run' ] );
			if ( null !== $this->db->row( 'SELECT 1 FROM ' . $this->tables->name( 'checkout_run' ) . ' LIMIT 1' ) ) {
				throw new SchemaException( 'Checkout receipts already exist in an unfinished migration.' );
			}
		}
		$this->disarm( 3, true );
		$this->createMissing( [ 'checkout_run' ], $found );
		$inspection->assertTables( Tables::KEYS );
	}

	private function markReady( string $lock, int $version ): void {
		if ( ! $this->db->ownsLock( $lock ) ) {
			throw new SchemaException( 'The TradeMatrix migration lock could not be verified.' );
		}
		$changed = $this->db->execute(
			'UPDATE ' . $this->tables->name( 'config' )
				. ' SET schema_version = ?, schema_state = 1, updated_at = UTC_TIMESTAMP(6)'
				. ' WHERE id = 1 AND schema_state = 0 AND schema_version = ? AND enabled = 0',
			array( self::VERSION, $version )
		);
		if ( $changed !== 1 ) {
			throw new SchemaException( 'The TradeMatrix schema could not be marked ready.' );
		}
	}

	private function createMissing( array $keys, array $found ): void {
		foreach ( $keys as $key ) {
			if ( 'config' !== $key && ! isset( $found[ $key ] ) ) {
				$this->db->execute( SchemaDefinition::create( $this->tables, $key ) );
			}
		}
	}

	public function assertReady(): void {
		$this->assertOwner();
		$config = $this->config();
		if ( (int) ( $config['schema_version'] ?? 0 ) !== self::VERSION || (int) ( $config['schema_state'] ?? 0 ) !== 1 ) {
			throw new SchemaException( 'The TradeMatrix schema is not ready.' );
		}
		( new SchemaInspection( $this->db, $this->tables ) )->assertTables( Tables::KEYS );
	}

	private function upgradeBindingObservation( int $physicalVersion ): void {
		$this->disarm( 1, true );
		if ( 1 === $physicalVersion ) {
			$this->db->execute(
				'ALTER TABLE ' . $this->tables->name( 'config' )
				. ' ADD COLUMN binding_pending_token BINARY(16) NULL,'
				. ' ADD CONSTRAINT tmx_config_pending_binding'
				. ' CHECK (binding_pending_token IS NULL OR enabled = 0 AND review_required = 1)'
			);
		}
	}

	private function disarm( int $expectedVersion, bool $maintenance ): void {
		$this->db->transaction(
			function () use ( $expectedVersion, $maintenance ): void {
				$config = $this->config( true );
				if ( (int) ( $config['schema_version'] ?? 0 ) !== $expectedVersion ) {
					throw new SchemaException( 'The TradeMatrix schema changed while preparing a migration.' );
				}
				if ( $maintenance && 0 === (int) $config['schema_state'] && 1 === (int) $config['review_required'] ) {
					return;
				}

				$revision = RuleDefinition::increment( (string) $config['pricing_revision'] );
				$changed  = $this->db->execute(
					'UPDATE ' . $this->tables->name( 'config' )
					. ' SET pricing_revision = ?, enabled = 0, review_required = 1, schema_state = ?, updated_at = UTC_TIMESTAMP(6) WHERE id = 1',
					array( $revision, $maintenance ? 0 : 1 )
				);
				if ( $changed !== 1 ) {
					throw new SchemaException( 'The TradeMatrix configuration could not be disarmed.' );
				}
			}
		);
	}

	private function config( bool $locked = false ): ?array {
		return $this->db->row(
			'SELECT schema_version, schema_state, enabled, review_required, pricing_revision FROM '
				. $this->tables->name( 'config' ) . ' WHERE id = 1' . ( $locked ? ' FOR UPDATE' : '' )
		);
	}

	private function assertOwner(): void {
		if ( $this->owner() !== $this->ownerValue() ) {
			throw new SchemaException( 'TradeMatrix database ownership could not be verified.' );
		}
	}

	private function owner(): ?string {
		$row = $this->db->row(
			'SELECT option_value FROM ' . $this->tables->siteName( 'options' ) . ' WHERE option_name = ?',
			array( self::OWNER_OPTION )
		);

		return isset( $row['option_value'] ) ? (string) $row['option_value'] : null;
	}

	private function ownerValue(): string {
		return hash( 'sha256', $this->tables->raw( 'config' ) );
	}
}
