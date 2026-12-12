<?php

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Database;

final class SchemaInspection {

	private readonly array $names;

	public function __construct(
		private readonly Connection $db,
		private readonly Tables $tables
	) {
		$variable = $this->db->row( 'SELECT @@lower_case_table_names AS table_names' );
		$names    = array();
		foreach ( Tables::KEYS as $key ) {
			$raw           = $tables->raw( $key );
			$names[ $key ] = (int) $variable['table_names'] === 1 ? strtolower( $raw ) : $raw;
		}
		$this->names = $names;
	}

	public function inventory(): array {
		return $this->metadata(
			'SELECT TABLE_NAME AS table_name, TABLE_TYPE AS object_type, ENGINE AS engine, TABLE_COLLATION AS collation_name'
				. ' FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()',
			Tables::KEYS
		);
	}

	public function hasBindingObservationColumn(): bool {
		$row = $this->db->row(
			'SELECT COLUMN_NAME AS column_name FROM information_schema.COLUMNS'
				. ' WHERE TABLE_SCHEMA = DATABASE() AND BINARY TABLE_NAME = ? AND COLUMN_NAME = ?',
			array( $this->names['config'], 'binding_pending_token' )
		);
		return $row !== null;
	}

	public function assertTables( array $keys, int $version = Schema::VERSION ): void {
		$found      = $this->inventory();
		$columns    = $this->metadata(
			'SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name, COLUMN_TYPE AS column_type,'
				. ' IS_NULLABLE AS nullable, COLUMN_DEFAULT AS default_value, EXTRA AS extra, COLLATION_NAME AS collation_name'
				. ' FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()',
			$keys,
			' ORDER BY ORDINAL_POSITION'
		);
		$indexes    = $this->metadata(
			'SELECT TABLE_NAME AS table_name, INDEX_NAME AS index_name, COLUMN_NAME AS column_name, NON_UNIQUE AS non_unique,'
				. ' SUB_PART AS sub_part, INDEX_TYPE AS index_type, COLLATION AS column_order'
				. ' FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()',
			$keys,
			' ORDER BY INDEX_NAME, SEQ_IN_INDEX'
		);
		$checks     = $this->metadata(
			'SELECT TABLE_NAME AS table_name, CONSTRAINT_NAME AS constraint_name, CHECK_CLAUSE AS expression'
				. ' FROM information_schema.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()',
			$keys
		);
		$references = $this->metadata(
			'SELECT k.TABLE_NAME AS table_name, k.CONSTRAINT_NAME AS constraint_name, k.COLUMN_NAME AS column_name,'
				. ' k.REFERENCED_TABLE_NAME AS reference_table, k.REFERENCED_COLUMN_NAME AS reference_column,'
				. ' k.REFERENCED_TABLE_SCHEMA = DATABASE() AS same_database, r.UPDATE_RULE AS update_rule,'
				. ' r.DELETE_RULE AS delete_rule FROM information_schema.KEY_COLUMN_USAGE k'
				. ' JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA'
				. ' AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME'
				. ' WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL',
			$keys,
			'',
			'k.TABLE_NAME'
		);

		foreach ( $keys as $key ) {
			$table = $found[ $key ][0] ?? null;
			if (
				$table === null || $table['object_type'] !== 'BASE TABLE'
				|| $table['engine'] !== 'InnoDB' || $table['collation_name'] !== $this->tables->collation()
				|| ! $this->columnsMatch( $key, $columns[ $key ] ?? array(), $version )
				|| ! self::indexesMatch( $key, $indexes[ $key ] ?? array() )
				|| ! self::checksMatch( $key, $checks[ $key ] ?? array(), $version )
				|| ! $this->referencesMatch( $key, $references[ $key ] ?? array() )
			) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Table keys are fixed by the caller and the schema map.
				throw new SchemaException( 'The TradeMatrix ' . $key . ' table does not match the expected schema.' );
			}
		}
	}

	private function metadata( string $sql, array $keys, string $suffix = '', string $tableField = 'TABLE_NAME' ): array {
		$names        = array_intersect_key( $this->names, array_fill_keys( $keys, true ) );
		$placeholders = implode( ',', array_fill( 0, count( $names ), '?' ) );
		$rows         = $this->db->rows( $sql . " AND BINARY {$tableField} IN ({$placeholders})" . $suffix, array_values( $names ) );
		$result       = array();
		$keysByName   = array_flip( $names );
		foreach ( $rows as $row ) {
			$result[ $keysByName[ $row['table_name'] ] ][] = $row;
		}

		return $result;
	}

	private function columnsMatch( string $key, array $columns, int $version ): bool {
		$expected = SchemaDefinition::COLUMNS[ $key ];
		if ( 1 === $version && 'config' === $key ) {
			unset( $expected['binding_pending_token'] );
		}
		if ( array_column( $columns, 'column_name' ) !== array_keys( $expected ) ) {
			return false;
		}
		foreach ( $columns as $column ) {
			$sql           = $expected[ $column['column_name'] ];
			$type          = strtolower( (string) preg_replace( '/ (?:CHARACTER SET|NOT NULL|NULL).*$/', '', $sql ) );
			$actualType    = (string) preg_replace( '/^(tinyint|smallint|int|bigint)\(\d+\)/', '$1', $column['column_type'] );
			$nullable      = ! str_contains( $sql, 'NOT NULL' );
			$default       = str_contains( $sql, 'DEFAULT 0' ) ? '0' : null;
			$actualDefault = $column['default_value'] === 'NULL' ? null : $column['default_value'];
			$collation     = match ( true ) {
				str_contains( $sql, 'COLLATE ascii_bin' ) => 'ascii_bin',
				str_starts_with( $sql, 'VARCHAR' ) => $this->tables->collation(),
				default => null,
			};
			if (
				$type !== $actualType || ( $column['nullable'] === 'YES' ) !== $nullable
				|| $actualDefault !== $default || $column['collation_name'] !== $collation
				|| $column['extra'] !== ( str_contains( $sql, 'AUTO_INCREMENT' ) ? 'auto_increment' : '' )
			) {
				return false;
			}
		}

		return true;
	}

	private static function indexesMatch( string $key, array $indexes ): bool {
		$actual = array();
		foreach ( $indexes as $index ) {
			$name = $index['index_name'];
			$unique = 'PRIMARY' === $name || in_array( $name, SchemaDefinition::UNIQUE_INDEXES[ $key ] ?? [], true );
			if (
				( (int) $index['non_unique'] === 0 ) !== $unique || $index['sub_part'] !== null
				|| $index['index_type'] !== 'BTREE' || $index['column_order'] !== 'A'
			) {
				return false;
			}
			$actual[ $name ][] = $index['column_name'];
		}

		$expected = SchemaDefinition::INDEXES[ $key ];
		ksort( $actual );
		ksort( $expected );
		return $actual === $expected;
	}

	private static function checksMatch( string $key, array $checks, int $version ): bool {
		$actual = array();
		foreach ( $checks as $check ) {
			$actual[ $check['constraint_name'] ] = self::normalizeCheck( $check['expression'] );
		}

		$expected = array_map( self::normalizeCheck( ... ), SchemaDefinition::CHECKS[ $key ] );
		if ( 1 === $version && 'config' === $key ) {
			unset( $expected['tmx_config_pending_binding'] );
		}
		ksort( $actual );
		ksort( $expected );
		return $actual === $expected;
	}

	private static function normalizeCheck( string $expression ): string {
		return (string) preg_replace_callback(
			"/'[^']*'|[\s\x60]+|[A-Z]+/",
			static fn ( array $tokens ): string => str_starts_with( $tokens[0], "'" )
				? $tokens[0]
				: strtolower( (string) preg_replace( '/[\s\x60]+/', '', $tokens[0] ) ),
			$expression
		);
	}

	private function referencesMatch( string $key, array $references ): bool {
		$foreign = SchemaDefinition::foreignKey( $key );
		if ( null === $foreign ) {
			return $references === array();
		}
		if ( count( $references ) !== 1 ) {
			return false;
		}
		$reference = $references[0];
		[ $column, $parent, $referencedColumn ] = $foreign;

		return $reference['constraint_name'] === SchemaDefinition::foreignKeyName( $this->tables, $key )
			&& $reference['column_name'] === $column
			&& $reference['reference_table'] === $this->names[ $parent ]
			&& $reference['reference_column'] === $referencedColumn
			&& (int) $reference['same_database'] === 1
			&& $reference['update_rule'] === 'RESTRICT'
			&& $reference['delete_rule'] === 'RESTRICT';
	}
}
