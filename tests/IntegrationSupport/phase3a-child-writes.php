<?php
/**
 * Exercise each real aggregate child INSERT inside a rollback-only fixture.
 */

use SabbirTechLabs\TradeMatrix\Domain\RuleDefinition;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Connection;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\DatabaseException;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Schema;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Tables;
use SabbirTechLabs\TradeMatrix\Infrastructure\Rules\RuleStore;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\check;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\requireTestSite;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\sampleRule;

require_once __DIR__ . '/../Integration/Support.php';
requireTestSite();
check( in_array( DB_NAME, [ 'tmx_current', 'tmx_minimum' ], true ), 'Use an established synthetic lane.' );

$connection = Connection::open();
$tables = Tables::forSite();
try {
	( new Schema( $connection, $tables ) )->assertReady();
	$store = new RuleStore( $connection, $tables );
	$observe = static function () use ( $connection, $tables, $store ): array {
		$state = [ 'config' => $store->config() ];
		foreach ( [ 'rules', 'rule_groups', 'rule_targets', 'rule_tiers', 'mutations' ] as $table ) {
			$state[ $table ] = $connection->row( 'SELECT COUNT(*) AS total FROM ' . $tables->name( $table ) );
		}
		return $state;
	};
	$before = $observe();
	$base = RuleDefinition::normalize( sampleRule( 'Rollback-only child write' ) );
	foreach ( [ 'groups', 'targets', 'tiers' ] as $case ) {
		$body = $base;
		if ( $case === 'groups' ) {
			$body['groups'][] = $body['groups'][0];
		} elseif ( $case === 'targets' ) {
			$body['target']['ids'][] = $body['target']['ids'][0];
		} else {
			$body['tiers'][] = $body['tiers'][0];
		}
		try {
			$connection->transaction(
				static function () use ( $store, $body ): void {
					$config = $store->config( true );
					$store->advanceRevision( $config );
					$store->insert( $body, [ 'currency' => $config['currency'], 'decimals' => (int) $config['price_decimals'] ] );
					throw new RuntimeException( 'Invalid synthetic child insert unexpectedly succeeded.' );
				}
			);
		} catch ( DatabaseException $error ) {
			check( $error->getCode() === 1062, 'Expected a duplicate key at the real child INSERT.' );
		}
		check( $observe() === $before, 'Child failure did not fully roll back configuration, header, children or receipts.' );
		echo "Actual $case child INSERT rejected with 1062. Rollback verified.\n";
	}

	$observer = Connection::open();
	try {
		$observedStore = new RuleStore( $observer, $tables );
		$identity = $connection->row( 'SELECT CONNECTION_ID() AS id, DATABASE() AS db' );
		$otherIdentity = $observer->row( 'SELECT CONNECTION_ID() AS id, DATABASE() AS db' );
		check( $identity['db'] === DB_NAME && $otherIdentity['db'] === DB_NAME
			&& (int) $identity['id'] > 0 && $identity['id'] !== $otherIdentity['id'], 'Unexpected test session identity.' );
		$lost = false;
		try {
			$connection->transaction(
				static function () use ( $store, $observer, $identity, $base ): void {
					$config = $store->config( true );
					$store->advanceRevision( $config );
					$store->insert( $base, [ 'currency' => $config['currency'], 'decimals' => (int) $config['price_decimals'] ] );
					$observer->execute( 'KILL CONNECTION ' . (int) $identity['id'] );
				}
			);
		} catch ( DatabaseException $error ) {
			$lost = true;
		}
		check( $lost, 'A killed owned connection appeared to confirm commit.' );
		check( $observedStore->config() === $before['config'], 'Connection loss advanced the durable revision.' );
		foreach ( [ 'rules', 'rule_groups', 'rule_targets', 'rule_tiers', 'mutations' ] as $table ) {
			check( $observer->row( 'SELECT COUNT(*) AS total FROM ' . $tables->name( $table ) ) === $before[ $table ],
				'Connection loss left durable aggregate or receipt changes.' );
		}
		echo "Owned transaction connection terminated before COMMIT; independent-session readback verified rollback.\n";
	} finally {
		$observer->close();
	}
} finally {
	$connection->close();
}
