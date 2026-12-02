<?php

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Database;

final class Schema {

	public const VERSION       = 1;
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

				// The configuration table and row are always created before any other plugin table.
				if ( ! isset( $found['config'] ) ) {
					if ( $found !== array() ) {
						throw new SchemaException( 'The TradeMatrix configuration table is missing.' );
					}
					$this->db->execute( SchemaDefinition::create( $this->tables, 'config' ) );
				}
				$inspection->assertTables( array( 'config' ) );
				$config = $this->config();
				if ( $config === null ) {
					if ( count( $found ) > ( isset( $found['config'] ) ? 1 : 0 ) ) {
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
				if ( (int) ( $config['schema_version'] ?? 0 ) !== self::VERSION ) {
					throw new SchemaException( 'The TradeMatrix schema version is unsupported.' );
				}
				if ( (int) $config['schema_state'] === 1 ) {
					$inspection->assertTables( Tables::KEYS );
					return;
				}
				if ( (int) $config['schema_state'] !== 0 || (int) $config['enabled'] !== 0 ) {
					throw new SchemaException( 'The TradeMatrix migration state requires recovery.' );
				}

				foreach ( array_slice( Tables::KEYS, 1 ) as $key ) {
					if ( ! isset( $found[ $key ] ) ) {
						$this->db->execute( SchemaDefinition::create( $this->tables, $key ) );
					}
				}
				$inspection->assertTables( Tables::KEYS );
				if ( ! $this->db->ownsLock( $lock ) ) {
					throw new SchemaException( 'The TradeMatrix migration lock could not be verified.' );
				}
				$changed = $this->db->execute(
					'UPDATE ' . $this->tables->name( 'config' )
					. ' SET schema_state = 1, updated_at = UTC_TIMESTAMP(6)'
					. ' WHERE id = 1 AND schema_state = 0 AND schema_version = ? AND enabled = 0',
					array( self::VERSION )
				);
				if ( $changed !== 1 ) {
					throw new SchemaException( 'The TradeMatrix schema could not be marked ready.' );
				}
			}
		);
	}

	public function assertReady(): void {
		$this->assertOwner();
		$inspection = new SchemaInspection( $this->db, $this->tables );
		$inspection->assertTables( Tables::KEYS );
		$config = $this->config();
		if ( (int) ( $config['schema_version'] ?? 0 ) !== self::VERSION || (int) ( $config['schema_state'] ?? 0 ) !== 1 ) {
			throw new SchemaException( 'The TradeMatrix schema is not ready.' );
		}
	}

	private function config(): ?array {
		return $this->db->row(
			'SELECT schema_version, schema_state, enabled FROM ' . $this->tables->name( 'config' ) . ' WHERE id = 1'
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
