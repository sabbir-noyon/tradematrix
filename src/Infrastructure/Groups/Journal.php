<?php

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Groups;

use SabbirTechLabs\TradeMatrix\Application\Security\GroupException;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Connection;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Tables;

final class Journal {
	public function __construct( private Connection $db, private Tables $tables ) {}

	public function configuration( bool $lock = false ): array {
		$table = $this->tables->name( 'config' );
		$sql = "SELECT LOWER(HEX(cache_epoch)) AS epoch FROM $table WHERE id = 1 AND schema_state = 1";
		$configuration = $this->db->row( $sql . ( $lock ? ' FOR UPDATE' : '' ) );
		if ( $configuration === null ) {
			throw GroupException::pending();
		}
		return $configuration;
	}

	public function subject( int $target, bool $lock = false ): array {
		$table = $this->tables->name( 'group_state' );
		$sql = "SELECT revision, LOWER(HEX(pending_operation_id)) AS operation FROM $table WHERE subject_id = ?";
		return $this->db->row( $sql . ( $lock ? ' FOR UPDATE' : '' ), [ $target ] )
			?? [ 'revision' => 1, 'operation' => null ];
	}

	public function receipt( string $uuid ): ?array {
		$table = $this->tables->name( 'mutations' );
		return $this->db->row(
			"SELECT resource_type, resource_id, resource_version, outcome, LOWER(HEX(request_digest)) AS digest
			FROM $table WHERE operation_id = UNHEX(?)",
			[ $uuid ]
		);
	}

	public function pending( string $uuid, int $target ): ?array {
		$table = $this->tables->name( 'group_audit' );
		return $this->db->row(
			"SELECT from_mask, desired_group FROM $table WHERE operation_id = UNHEX(?) AND subject_id = ? AND outcome = 0",
			[ $uuid, $target ]
		);
	}

	public function reserve( string $uuid, string $digest, int $actor, int $target, int $before, int $desired, int $revision ): void {
		$receipts = $this->tables->name( 'mutations' );
		$audit = $this->tables->name( 'group_audit' );
		$subjects = $this->tables->name( 'group_state' );
		$this->db->execute(
			"INSERT INTO $receipts (operation_id, request_digest, resource_type, resource_id, resource_version, pricing_revision, outcome, created_at)
			VALUES (UNHEX(?), UNHEX(?), 3, ?, ?, NULL, 0, UTC_TIMESTAMP(6))",
			[ $uuid, $digest, $target, $revision ]
		);
		$this->db->execute(
			"INSERT INTO $audit (operation_id, request_digest, actor_id, subject_id, from_mask, desired_group, outcome, created_at)
			VALUES (UNHEX(?), UNHEX(?), ?, ?, ?, ?, 0, UTC_TIMESTAMP(6))",
			[ $uuid, $digest, $actor, $target, $before, $desired ]
		);
		$this->db->execute(
			"INSERT INTO $subjects (subject_id, revision, pending_operation_id)
			VALUES (?, ?, UNHEX(?)) ON DUPLICATE KEY UPDATE pending_operation_id = VALUES(pending_operation_id)",
			[ $target, $revision, $uuid ]
		);
	}

	public function settle( string $uuid, int $target, int $next, int $outcome ): void {
		$receipts = $this->tables->name( 'mutations' );
		$audit = $this->tables->name( 'group_audit' );
		$subjects = $this->tables->name( 'group_state' );
		$receiptUpdated = $this->db->execute(
			"UPDATE $receipts SET outcome = ?, resource_version = ?
			WHERE operation_id = UNHEX(?) AND resource_type = 3 AND resource_id = ? AND outcome = 0",
			[ $outcome, $next, $uuid, $target ]
		);
		$auditUpdated = $this->db->execute(
			"UPDATE $audit SET outcome = ?, completed_at = UTC_TIMESTAMP(6)
			WHERE operation_id = UNHEX(?) AND subject_id = ? AND outcome = 0",
			[ $outcome, $uuid, $target ]
		);
		$subjectUpdated = $this->db->execute(
			"UPDATE $subjects SET revision = ?, pending_operation_id = NULL
			WHERE subject_id = ? AND pending_operation_id = UNHEX(?)",
			[ $next, $target, $uuid ]
		);
		if ( $receiptUpdated !== 1 || $auditUpdated !== 1 || $subjectUpdated !== 1 ) {
			throw GroupException::pending();
		}
	}
}
