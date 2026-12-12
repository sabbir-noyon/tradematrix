<?php

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Database;

final class SchemaDefinition {

	public const COLUMNS = array(
		'config'       => array(
			'id'                 => 'TINYINT UNSIGNED NOT NULL',
			'enabled'            => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
			'schema_version'     => 'SMALLINT UNSIGNED NOT NULL',
			'schema_state'       => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
			'pricing_revision'   => 'BIGINT NOT NULL',
			'cache_epoch'        => 'BINARY(16) NOT NULL',
			'currency'           => 'CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
			'price_decimals'     => 'TINYINT UNSIGNED NOT NULL',
			'review_required'    => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
			'purge_on_uninstall' => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
			'updated_at'         => 'DATETIME(6) NOT NULL',
			'binding_pending_token' => 'BINARY(16) NULL',
		),
		'rules'        => array(
			'id'             => 'BIGINT NOT NULL AUTO_INCREMENT',
			'label'          => 'VARCHAR(120) NOT NULL',
			'status'         => 'TINYINT UNSIGNED NOT NULL',
			'priority'       => 'SMALLINT NOT NULL',
			'group_selector' => 'TINYINT UNSIGNED NOT NULL',
			'target_type'    => 'TINYINT UNSIGNED NOT NULL',
			'price_mode'     => 'TINYINT UNSIGNED NOT NULL',
			'allow_zero'     => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
			'version'        => 'BIGINT NOT NULL',
			'currency'       => 'CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NULL',
			'price_decimals' => 'TINYINT UNSIGNED NULL',
			'created_at'     => 'DATETIME(6) NOT NULL',
			'updated_at'     => 'DATETIME(6) NOT NULL',
		),
		'rule_groups'  => array(
			'rule_id'   => 'BIGINT NOT NULL',
			'group_key' => 'TINYINT UNSIGNED NOT NULL',
		),
		'rule_targets' => array(
			'rule_id'     => 'BIGINT NOT NULL',
			'target_kind' => 'TINYINT UNSIGNED NOT NULL',
			'object_id'   => 'BIGINT NOT NULL',
		),
		'rule_tiers'   => array(
			'rule_id'          => 'BIGINT NOT NULL',
			'min_qty'          => 'SMALLINT UNSIGNED NOT NULL',
			'adjustment_kind'  => 'TINYINT UNSIGNED NOT NULL',
			'adjustment_value' => 'DECIMAL(9,3) UNSIGNED NOT NULL',
		),
		'mutations'    => array(
			'operation_id'     => 'BINARY(16) NOT NULL',
			'request_digest'   => 'BINARY(32) NOT NULL',
			'resource_type'    => 'TINYINT UNSIGNED NOT NULL',
			'resource_id'      => 'BIGINT NOT NULL',
			'resource_version' => 'BIGINT NOT NULL',
			'pricing_revision' => 'BIGINT NULL',
			'outcome'          => 'TINYINT UNSIGNED NOT NULL',
			'created_at'       => 'DATETIME(6) NOT NULL',
		),
		'group_state'  => array(
			'subject_id'           => 'BIGINT NOT NULL',
			'revision'             => 'BIGINT NOT NULL',
			'pending_operation_id' => 'BINARY(16) NULL',
		),
		'group_audit'  => array(
			'operation_id'   => 'BINARY(16) NOT NULL',
			'request_digest' => 'BINARY(32) NOT NULL',
			'actor_id'       => 'BIGINT NOT NULL',
			'subject_id'     => 'BIGINT NOT NULL',
			'from_mask'      => 'TINYINT UNSIGNED NOT NULL',
			'desired_group'  => 'TINYINT UNSIGNED NOT NULL',
			'outcome'        => 'TINYINT UNSIGNED NOT NULL',
			'created_at'     => 'DATETIME(6) NOT NULL',
			'completed_at'   => 'DATETIME(6) NULL',
		),
		'checkout_owner' => [
			'owner_digest' => 'BINARY(32) NOT NULL',
			'active_fence' => 'BINARY(32) NULL',
		],
		'checkout_quote' => [
			'quote_digest'    => 'BINARY(32) NOT NULL',
			'owner_digest'    => 'BINARY(32) NOT NULL',
			'epoch'           => 'BINARY(16) NOT NULL',
			'channel'         => 'VARCHAR(7) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
			'revision'        => 'BIGINT UNSIGNED NOT NULL',
			'claim_revision'  => 'BIGINT UNSIGNED NULL',
			'shopper_id'      => 'BIGINT UNSIGNED NOT NULL',
			'shopper_revision' => 'BIGINT UNSIGNED NOT NULL',
			'shopper_roles_digest' => 'BINARY(32) NOT NULL',
			'material_digest' => 'BINARY(32) NOT NULL',
			'cart_digest'     => 'BINARY(32) NOT NULL',
			'expires_at'      => 'BIGINT UNSIGNED NOT NULL',
			'state'           => 'VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
			'fence'           => 'BINARY(32) NULL',
			'order_id'        => 'BIGINT UNSIGNED NULL',
		],
		'checkout_run' => [
			'fence'          => 'BINARY(32) NOT NULL',
			'run_number'     => 'INT UNSIGNED NOT NULL',
			'run_id'         => 'BINARY(32) NOT NULL',
			'order_id'       => 'BIGINT UNSIGNED NOT NULL',
			'branch'         => 'VARCHAR(4) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
			'gateway'        => 'VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL',
			'currency'       => 'CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
			'price_decimals' => 'TINYINT UNSIGNED NOT NULL',
			'amount_minor'   => 'BIGINT NOT NULL',
			'state'          => 'VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
			'evidence_digest' => 'BINARY(32) NULL',
			'created_at'     => 'DATETIME(6) NOT NULL',
			'resolved_at'    => 'DATETIME(6) NULL',
		],
	);

	public const INDEXES = array(
		'config'       => array(
			'PRIMARY' => array( 'id' ),
		),
		'rules'        => array(
			'PRIMARY'         => array( 'id' ),
			'status_priority' => array( 'status', 'priority', 'id' ),
		),
		'rule_groups'  => array(
			'PRIMARY'    => array( 'rule_id', 'group_key' ),
			'group_rule' => array( 'group_key', 'rule_id' ),
		),
		'rule_targets' => array(
			'PRIMARY'     => array( 'rule_id', 'target_kind', 'object_id' ),
			'target_rule' => array( 'target_kind', 'object_id', 'rule_id' ),
		),
		'rule_tiers'   => array(
			'PRIMARY' => array( 'rule_id', 'min_qty' ),
		),
		'mutations'    => array(
			'PRIMARY' => array( 'operation_id' ),
		),
		'group_state'  => array(
			'PRIMARY' => array( 'subject_id' ),
		),
		'group_audit'  => array(
			'PRIMARY'         => array( 'operation_id' ),
			'subject_outcome' => array( 'subject_id', 'outcome' ),
			'retention'       => array( 'completed_at' ),
		),
		'checkout_owner' => [
			'PRIMARY'      => [ 'owner_digest' ],
			'active_fence' => [ 'active_fence' ],
		],
		'checkout_quote' => [
			'PRIMARY'    => [ 'quote_digest' ],
			'fence'      => [ 'fence' ],
			'order_id'   => [ 'order_id' ],
			'owner_live' => [ 'owner_digest', 'epoch', 'channel', 'state', 'expires_at' ],
		],
		'checkout_run' => [
			'PRIMARY' => [ 'fence', 'run_number' ],
			'run_id'  => [ 'run_id' ],
		],
	);

	public const UNIQUE_INDEXES = [
		'checkout_owner' => [ 'active_fence' ],
		'checkout_quote' => [ 'fence', 'order_id' ],
		'checkout_run' => [ 'run_id' ],
	];

	// MariaDB renders CHECK expressions using the normal AND-before-OR precedence.
	public const CHECKS = array(
		'config'       => array(
			'tmx_config_id'       => 'id = 1',
			'tmx_config_flags'    => 'enabled IN (0,1) AND schema_state IN (0,1) AND review_required IN (0,1) AND purge_on_uninstall IN (0,1)',
			'tmx_config_revision' => 'schema_version >= 1 AND pricing_revision >= 1',
			'tmx_config_binding'  => "currency REGEXP '^[A-Z]{3}$' AND price_decimals IN (0,2,3)",
			'tmx_config_pending_binding' => 'binding_pending_token IS NULL OR enabled = 0 AND review_required = 1',
		),
		'rules'        => array(
			'tmx_rules_label'   => 'CHAR_LENGTH(label) >= 1',
			'tmx_rules_values'  => 'status IN (0,1,2,3) AND group_selector IN (0,1) AND target_type IN (0,1,2) AND price_mode IN (0,1) AND allow_zero IN (0,1) AND version >= 1',
			'tmx_rules_binding' => "currency IS NULL AND price_decimals IS NULL OR currency IS NOT NULL AND price_decimals IS NOT NULL AND currency REGEXP '^[A-Z]{3}$' AND price_decimals IN (0,2,3)",
		),
		'rule_groups'  => array(
			'tmx_rule_groups_values' => 'rule_id >= 1 AND group_key IN (1,2)',
		),
		'rule_targets' => array(
			'tmx_rule_targets_values' => 'rule_id >= 1 AND target_kind IN (1,2) AND object_id >= 1',
		),
		'rule_tiers'   => array(
			'tmx_rule_tiers_values'  => 'rule_id >= 1 AND min_qty BETWEEN 1 AND 10000 AND adjustment_kind IN (1,2,3)',
			'tmx_rule_tiers_percent' => 'adjustment_kind <> 1 OR adjustment_value <= 100 AND adjustment_value = ROUND(adjustment_value,2)',
		),
		'mutations'    => array(
			'tmx_mutations_identity' => 'resource_type IN (1,2,3) AND resource_id >= 1 AND resource_version >= 1',
			'tmx_mutations_shape'    => 'resource_type IN (1,2) AND pricing_revision IS NOT NULL AND pricing_revision >= 1 AND outcome = 1 OR resource_type = 3 AND pricing_revision IS NULL AND outcome IN (0,1,2)',
		),
		'group_state'  => array(
			'tmx_group_state_values' => 'subject_id >= 1 AND revision >= 1',
		),
		'group_audit'  => array(
			'tmx_group_audit_values'     => 'actor_id >= 1 AND subject_id >= 1 AND from_mask BETWEEN 0 AND 3 AND desired_group IN (0,1,2)',
			'tmx_group_audit_completion' => 'outcome = 0 AND completed_at IS NULL OR outcome IN (1,2) AND completed_at IS NOT NULL',
		),
		'checkout_owner' => [],
		'checkout_quote' => [
			'tmx_checkout_quote_values' => "channel IN ('classic','blocks') AND revision >= 1 AND expires_at >= 1 AND shopper_id >= 1 AND shopper_revision >= 1",
			'tmx_checkout_quote_shape'  => "state = 'presented' AND fence IS NULL AND order_id IS NULL AND claim_revision IS NULL OR state = 'claimed' AND fence IS NOT NULL AND order_id IS NULL AND claim_revision IS NOT NULL AND claim_revision >= 1 OR state IN ('order_bound','payment_may_have_started') AND fence IS NOT NULL AND order_id IS NOT NULL AND order_id >= 1 AND claim_revision IS NOT NULL AND claim_revision >= 1",
		],
		'checkout_run' => [
			'tmx_checkout_run_values' => "run_number >= 1 AND order_id >= 1 AND currency REGEXP '^[A-Z]{3}$' AND price_decimals IN (0,2,3)",
			'tmx_checkout_run_branch' => "branch = 'paid' AND amount_minor > 0 AND gateway IS NOT NULL AND CHAR_LENGTH(gateway) > 0 OR branch = 'zero' AND amount_minor = 0 AND gateway IS NULL",
			'tmx_checkout_run_outcome' => "state IN ('intent','unknown') AND evidence_digest IS NULL AND resolved_at IS NULL OR (state IN ('confirmed','not_executed') OR state = 'declined' AND branch = 'paid') AND evidence_digest IS NOT NULL AND resolved_at IS NOT NULL",
		],
	);

	public const RULE_CHILDREN = array( 'rule_groups', 'rule_targets', 'rule_tiers' );

	public static function foreignKey( string $key ): ?array {
		if ( in_array( $key, self::RULE_CHILDREN, true ) ) {
			return [ 'rule_id', 'rules', 'id' ];
		}
		return match ( $key ) {
			'checkout_quote' => [ 'owner_digest', 'checkout_owner', 'owner_digest' ],
			'checkout_run'   => [ 'fence', 'checkout_quote', 'fence' ],
			default          => null,
		};
	}

	public static function foreignKeyName( Tables $tables, string $key ): string {
		return 'tmx_fk_' . substr( hash( 'sha256', $tables->raw( $key ) ), 0, 24 );
	}

	public static function create( Tables $tables, string $key ): string {
		$table = $tables->name( $key );
		$parts = array();
		foreach ( self::COLUMNS[ $key ] as $column => $definition ) {
			$parts[] = Tables::quote( $column ) . ' ' . $definition;
		}
		foreach ( self::INDEXES[ $key ] as $name => $columns ) {
			$unique  = in_array( $name, self::UNIQUE_INDEXES[ $key ] ?? [], true );
			$index   = $name === 'PRIMARY' ? 'PRIMARY KEY' : ( $unique ? 'UNIQUE KEY ' : 'KEY ' ) . Tables::quote( $name );
			$parts[] = $index . ' (' . implode( ',', array_map( Tables::quote( ... ), $columns ) ) . ')';
		}
		foreach ( self::CHECKS[ $key ] as $name => $expression ) {
			$parts[] = 'CONSTRAINT ' . Tables::quote( $name ) . ' CHECK (' . $expression . ')';
		}
		$foreign = self::foreignKey( $key );
		if ( null !== $foreign ) {
			[ $column, $parent, $reference ] = $foreign;
			$parts[] = 'CONSTRAINT ' . Tables::quote( self::foreignKeyName( $tables, $key ) )
				. ' FOREIGN KEY (' . Tables::quote( $column ) . ') REFERENCES ' . $tables->name( $parent ) . ' (' . Tables::quote( $reference ) . ')'
				. ' ON DELETE RESTRICT ON UPDATE RESTRICT';
		}

		return 'CREATE TABLE ' . $table . " (\n    " . implode( ",\n    ", $parts )
			. "\n) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE " . $tables->collation();
	}
}
