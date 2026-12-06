<?php
/**
 * SQL storage for foundation rules and durable mutation receipts.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Rules;

use InvalidArgumentException;
use UnexpectedValueException;
use SabbirTechLabs\TradeMatrix\Domain\RuleDefinition;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Connection;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Schema;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Tables;

final class RuleStore {

	public const RULE_RESOURCE   = 1;
	public const CONFIG_RESOURCE = 2;

	public function __construct( private readonly Connection $db, private readonly Tables $tables ) {
	}

	public function config( bool $locked = false ): array {
		$table = $this->tables->name( 'config' );
		$row   = $this->db->row( "SELECT * FROM {$table} WHERE id = 1" . ( $locked ? ' FOR UPDATE' : '' ) );
		if ( null === $row || 1 !== (int) $row['schema_state'] || Schema::VERSION !== (int) $row['schema_version']
			|| 16 !== strlen( $row['cache_epoch'] ) || ! preg_match( '/\A[A-Z]{3}\z/', $row['currency'] )
			|| ! in_array( (int) $row['price_decimals'], array( 0, 2, 3 ), true ) ) {
			throw new UnexpectedValueException( 'Configuration unavailable.' );
		}
		RuleDefinition::positiveId( (string) $row['pricing_revision'] );

		return $row;
	}

	public function bindingOptions(): array {
		$table = $this->tables->siteName( 'options' );
		return array_column(
			$this->db->rows(
				"SELECT option_name, option_value FROM {$table} WHERE option_name IN (?, ?)",
				array( WooBinding::CURRENCY_OPTION, WooBinding::DECIMALS_OPTION )
			),
			'option_value',
			'option_name'
		);
	}

	public function beginBindingObservation( array $config, string $token ): void {
		$table    = $this->tables->name( 'config' );
		$revision = RuleDefinition::increment( (string) $config['pricing_revision'] );
		$changed  = $this->db->execute(
			"UPDATE {$table} SET pricing_revision = ?, binding_pending_token = ?, enabled = 0, review_required = 1, updated_at = UTC_TIMESTAMP(6)
			WHERE id = 1 AND pricing_revision = ? AND binding_pending_token IS NULL",
			array( $revision, $token, (string) $config['pricing_revision'] )
		);
		if ( 1 !== $changed ) {
			throw new UnexpectedValueException( 'A monetary binding observation is already pending.' );
		}
	}

	public function clearBindingObservation( array $config, string $token ): void {
		$table    = $this->tables->name( 'config' );
		$revision = RuleDefinition::increment( (string) $config['pricing_revision'] );
		$changed  = $this->db->execute(
			"UPDATE {$table} SET pricing_revision = ?, binding_pending_token = NULL, enabled = 0, review_required = 1, updated_at = UTC_TIMESTAMP(6)
			WHERE id = 1 AND pricing_revision = ? AND binding_pending_token = ?",
			array( $revision, (string) $config['pricing_revision'], $token )
		);
		if ( 1 !== $changed ) {
			throw new UnexpectedValueException( 'The pending monetary binding observation changed.' );
		}
	}

	public function receipt( string $operationId ): ?array {
		$table = $this->tables->name( 'mutations' );
		return $this->db->row( "SELECT * FROM {$table} WHERE operation_id = ?", array( $operationId ) );
	}

	public function addReceipt( string $operationId, string $digest, int $resourceType, array $reference ): void {
		$table = $this->tables->name( 'mutations' );
		$this->db->execute(
			"INSERT INTO {$table} (operation_id, request_digest, resource_type, resource_id, resource_version, pricing_revision, outcome, created_at)
			VALUES (?, ?, ?, ?, ?, ?, 1, UTC_TIMESTAMP(6))",
			array( $operationId, $digest, $resourceType, $reference['id'], $reference['version'], $reference['revision'] )
		);
	}

	public function advanceRevision( array $config ): string {
		$table = $this->tables->name( 'config' );
		$next  = RuleDefinition::increment( (string) $config['pricing_revision'] );
		$this->db->execute( "UPDATE {$table} SET pricing_revision = ?, updated_at = UTC_TIMESTAMP(6) WHERE id = 1", array( $next ) );
		return $next;
	}

	public function updateConfig( array $config, bool $enabled, string $currency, int $scale, bool $review, string $epoch ): string {
		$table = $this->tables->name( 'config' );
		$next  = RuleDefinition::increment( (string) $config['pricing_revision'] );
		$this->db->execute(
			"UPDATE {$table} SET pricing_revision = ?, enabled = ?, currency = ?, price_decimals = ?, review_required = ?,
			cache_epoch = ?, updated_at = UTC_TIMESTAMP(6) WHERE id = 1",
			array( $next, (int) $enabled, $currency, $scale, (int) $review, $epoch )
		);

		return $next;
	}

	public function summaries( int $page, int $perPage, ?int $status, ?string $search ): array {
		$table      = $this->tables->name( 'rules' );
		$conditions = array();
		$parameters = array();
		if ( null !== $status ) {
			$conditions[] = 'status = ?';
			$parameters[] = $status;
		}
		if ( null !== $search ) {
			$conditions[] = 'LOCATE(?, label) > 0';
			$parameters[] = $search;
		}
		$where = $conditions ? ' WHERE ' . implode( ' AND ', $conditions ) : '';

		$count = $this->db->row( "SELECT COUNT(*) AS total FROM {$table}{$where}", $parameters );
		$rows  = $this->db->rows(
			"SELECT id, label, status, priority, version FROM {$table}{$where} ORDER BY id LIMIT ? OFFSET ?",
			array( ...$parameters, $perPage, ( $page - 1 ) * $perPage )
		);

		return array(
			'total' => (string) $count['total'],
			'rules' => array_map(
				static fn ( array $row ): array => array(
					'id'       => RuleDefinition::positiveId( (string) $row['id'] ),
					'label'    => $row['label'],
					'status'   => RuleDefinition::enumName( $row['status'], RuleDefinition::STATUSES ),
					'priority' => (int) $row['priority'],
					'version'  => RuleDefinition::positiveId( (string) $row['version'] ),
				),
				$rows
			),
		);
	}

	public function get( string $id ): ?array {
		$table = $this->tables->name( 'rules' );
		$row   = $this->db->row( "SELECT * FROM {$table} WHERE id = ?", array( $id ) );
		return null === $row ? null : $this->aggregates( array( $row ) )[0];
	}

	public function active(): array {
		$table = $this->tables->name( 'rules' );
		$rows  = $this->db->rows( "SELECT * FROM {$table} WHERE status = 1 ORDER BY id LIMIT 501" );
		if ( count( $rows ) > 500 ) {
			throw new UnexpectedValueException( 'The active rule limit is exceeded.' );
		}

		return $this->aggregates( $rows );
	}

	public function activeCount( ?string $excludeId ): int {
		$table = $this->tables->name( 'rules' );
		$row   = null === $excludeId
			? $this->db->row( "SELECT COUNT(*) AS total FROM {$table} WHERE status = 1" )
			: $this->db->row( "SELECT COUNT(*) AS total FROM {$table} WHERE status = 1 AND id <> ?", array( $excludeId ) );

		return (int) $row['total'];
	}

	public function hasPendingGroupOperations(): bool {
		$state = $this->tables->name( 'group_state' );
		$audit = $this->tables->name( 'group_audit' );
		return null !== $this->db->row( "SELECT subject_id FROM {$state} WHERE pending_operation_id IS NOT NULL LIMIT 1" )
			|| null !== $this->db->row( "SELECT operation_id FROM {$audit} WHERE outcome = 0 LIMIT 1" );
	}

	public function hasIncompatibleActiveFixedRules( string $currency, int $scale ): bool {
		$table = $this->tables->name( 'rules' );
		return null !== $this->db->row(
			"SELECT id FROM {$table} WHERE status = 1 AND currency IS NOT NULL AND (currency <> ? OR price_decimals <> ?) LIMIT 1",
			array( $currency, $scale )
		);
	}

	public function insert( array $body, ?array $binding ): string {
		$table  = $this->tables->name( 'rules' );
		$values = $this->columns( $body, $binding );
		$this->db->execute(
			"INSERT INTO {$table} (label, status, priority, group_selector, target_type, price_mode, allow_zero, currency, price_decimals,
			version, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))",
			$values
		);
		$id = RuleDefinition::positiveId( $this->db->insertId() );
		$this->writeChildren( $id, $body );
		return $id;
	}

	public function replace( string $id, string $expectedVersion, string $version, array $body, ?array $binding ): void {
		$table  = $this->tables->name( 'rules' );
		$values = $this->columns( $body, $binding );
		$affected = $this->db->execute(
			"UPDATE {$table} SET label = ?, status = ?, priority = ?, group_selector = ?, target_type = ?, price_mode = ?,
			allow_zero = ?, currency = ?, price_decimals = ?, version = ?, updated_at = UTC_TIMESTAMP(6) WHERE id = ? AND version = ?",
			array( ...$values, $version, $id, $expectedVersion )
		);
		if ( 1 !== $affected ) {
			throw new UnexpectedValueException( 'The stored rule changed outside the locked write.' );
		}
		foreach ( array( 'rule_groups', 'rule_targets', 'rule_tiers' ) as $child ) {
			$childTable = $this->tables->name( $child );
			$this->db->execute( "DELETE FROM {$childTable} WHERE rule_id = ?", array( $id ) );
		}
		$this->writeChildren( $id, $body );
	}

	public function setStatus( string $id, string $expectedVersion, string $version, string $status ): void {
		$table    = $this->tables->name( 'rules' );
		$affected = $this->db->execute(
			"UPDATE {$table} SET status = ?, version = ?, updated_at = UTC_TIMESTAMP(6) WHERE id = ? AND version = ?",
			array( RuleDefinition::STATUSES[ $status ], $version, $id, $expectedVersion )
		);
		if ( 1 !== $affected ) {
			throw new UnexpectedValueException( 'The stored rule changed outside the locked write.' );
		}
	}

	/**
	 * Validate targets on the same database session while the config lock is held.
	 *
	 * @param array $target Canonical target.
	 */
	public function validateTargets( array $target ): void {
		if ( 'all' === $target['type'] ) {
			return;
		}

		$terms    = $this->tables->siteName( 'terms' );
		$taxonomy = $this->tables->siteName( 'term_taxonomy' );
		$marks    = $this->marks( $target['ids'] );

		if ( 'category' === $target['type'] ) {
			$sql = "SELECT t.term_id AS id FROM {$terms} t INNER JOIN {$taxonomy} tx ON tx.term_id = t.term_id
				WHERE tx.taxonomy = 'product_cat' AND t.term_id IN ({$marks})";
		} else {
			$posts         = $this->tables->siteName( 'posts' );
			$relationships = $this->tables->siteName( 'term_relationships' );
			$sql           = "SELECT p.ID AS id FROM {$posts} p LEFT JOIN {$posts} parent ON parent.ID = p.post_parent
				WHERE p.ID IN ({$marks}) AND p.post_status NOT IN ('trash', 'auto-draft') AND (
					(p.post_type = 'product' AND NOT EXISTS (
						SELECT 1 FROM {$relationships} tr JOIN {$taxonomy} tx ON tr.term_taxonomy_id = tx.term_taxonomy_id
						JOIN {$terms} t ON t.term_id = tx.term_id
						WHERE tr.object_id = p.ID AND tx.taxonomy = 'product_type' AND t.slug NOT IN ('simple', 'variable')
					)) OR (
						p.post_type = 'product_variation' AND parent.post_type = 'product' AND parent.post_status NOT IN ('trash', 'auto-draft')
						AND EXISTS (
							SELECT 1 FROM {$relationships} tr JOIN {$taxonomy} tx ON tr.term_taxonomy_id = tx.term_taxonomy_id
							JOIN {$terms} t ON t.term_id = tx.term_id
							WHERE tr.object_id = parent.ID AND tx.taxonomy = 'product_type' AND t.slug = 'variable'
						)
					)
				)";
		}
		$ids = array_unique( array_column( $this->db->rows( $sql, $target['ids'] ), 'id' ) );
		if ( count( $target['ids'] ) !== count( $ids ) ) {
			throw new InvalidArgumentException( 'A product or category target is unavailable or unsupported.' );
		}
	}

	private function aggregates( array $rows ): array {
		if ( array() === $rows ) {
			return array();
		}

		$ids      = array_column( $rows, 'id' );
		$groups   = $this->children( 'rule_groups', $ids );
		$targets  = $this->children( 'rule_targets', $ids );
		$tiers    = $this->children( 'rule_tiers', $ids );
		$compiled = array();

		foreach ( $rows as $row ) {
			$id         = RuleDefinition::positiveId( (string) $row['id'] );
			$targetType = RuleDefinition::enumName( $row['target_type'], RuleDefinition::TARGETS );
			$groupRows  = $groups[ $id ] ?? array();
			$allGroups  = 0 === (int) $row['group_selector'];

			if ( $allGroups && array() !== $groupRows ) {
				throw new UnexpectedValueException( 'Stored wildcard group has members.' );
			}

			$targetIds = array();
			foreach ( $targets[ $id ] ?? array() as $target ) {
				if ( (int) $row['target_type'] !== (int) $target['target_kind'] ) {
					throw new UnexpectedValueException( 'Stored target kind is inconsistent.' );
				}
				$targetIds[] = (string) $target['object_id'];
			}

			$ruleTiers = array();
			$scale     = null === $row['price_decimals'] ? null : (int) $row['price_decimals'];
			foreach ( $tiers[ $id ] ?? array() as $tier ) {
				$kind = RuleDefinition::enumName( $tier['adjustment_kind'], RuleDefinition::KINDS );
				if ( 'percent' !== $kind && null === $scale ) {
					throw new UnexpectedValueException( 'Stored fixed rule lacks a currency binding.' );
				}

				$ruleTiers[] = array(
					'kind'    => $kind,
					'min_qty' => (int) $tier['min_qty'],
					'value'   => RuleDefinition::storedDecimal( $tier['adjustment_value'], 'percent' === $kind ? 2 : $scale ),
				);
			}

			$body = RuleDefinition::normalize(
				array(
					'label'      => $row['label'],
					'status'     => RuleDefinition::enumName( $row['status'], RuleDefinition::STATUSES ),
					'priority'   => (int) $row['priority'],
					'groups'     => $allGroups ? 'all' : array_map( static fn ( array $group ): string => RuleDefinition::enumName( $group['group_key'], RuleDefinition::GROUPS ), $groupRows ),
					'target'     => array( 'type' => $targetType, 'ids' => $targetIds ),
					'mode'       => RuleDefinition::enumName( $row['price_mode'], RuleDefinition::MODES ),
					'allow_zero' => (bool) $row['allow_zero'],
					'tiers'      => $ruleTiers,
				),
				true
			);
			$binding = null;
			if ( RuleDefinition::hasFixedAmount( $body ) ) {
				if ( ! is_string( $row['currency'] ) || ! preg_match( '/\A[A-Z]{3}\z/', $row['currency'] ) || ! in_array( $scale, array( 0, 2, 3 ), true ) ) {
					throw new UnexpectedValueException( 'Stored fixed rule contains an invalid binding.' );
				}
				$binding = array( 'currency' => $row['currency'], 'decimals' => $scale );
			} elseif ( null !== $row['currency'] || null !== $scale ) {
				throw new UnexpectedValueException( 'Stored percent-only rule has a currency binding.' );
			}

			$compiled[] = array(
				'id'      => $id,
				'version' => RuleDefinition::positiveId( (string) $row['version'] ),
				'binding' => $binding,
				'body'    => $body,
			);
		}

		return $compiled;
	}

	private function children( string $name, array $ids ): array {
		$table  = $this->tables->name( $name );
		$marks  = $this->marks( $ids );
		$result = array();
		foreach ( $this->db->rows( "SELECT * FROM {$table} WHERE rule_id IN ({$marks})", $ids ) as $row ) {
			$result[ $row['rule_id'] ][] = $row;
		}
		return $result;
	}

	private function columns( array $body, ?array $binding ): array {
		return array(
			$body['label'],
			RuleDefinition::STATUSES[ $body['status'] ],
			$body['priority'],
			'all' === $body['groups'] ? 0 : 1,
			RuleDefinition::TARGETS[ $body['target']['type'] ],
			RuleDefinition::MODES[ $body['mode'] ],
			(int) $body['allow_zero'],
			$binding['currency'] ?? null,
			$binding['decimals'] ?? null,
		);
	}

	private function writeChildren( string $id, array $body ): void {
		$groups  = $this->tables->name( 'rule_groups' );
		$targets = $this->tables->name( 'rule_targets' );
		$tiers   = $this->tables->name( 'rule_tiers' );

		foreach ( 'all' === $body['groups'] ? array() : $body['groups'] as $group ) {
			$this->db->execute( "INSERT INTO {$groups} (rule_id, group_key) VALUES (?, ?)", array( $id, RuleDefinition::GROUPS[ $group ] ) );
		}
		foreach ( $body['target']['ids'] as $target ) {
			$this->db->execute(
				"INSERT INTO {$targets} (rule_id, target_kind, object_id) VALUES (?, ?, ?)",
				array( $id, RuleDefinition::TARGETS[ $body['target']['type'] ], $target )
			);
		}
		foreach ( $body['tiers'] as $tier ) {
			$this->db->execute(
				"INSERT INTO {$tiers} (rule_id, min_qty, adjustment_kind, adjustment_value) VALUES (?, ?, ?, ?)",
				array( $id, $tier['min_qty'], RuleDefinition::KINDS[ $tier['kind'] ], $tier['value'] )
			);
		}
	}

	private function marks( array $values ): string {
		return implode( ', ', array_fill( 0, count( $values ), '?' ) );
	}
}
