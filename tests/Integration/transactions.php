<?php
/**
 * Pinned database tests with independent WP-CLI reader and writer processes.
 *
 * @package TradeMatrix
 */

require_once __DIR__ . '/Support.php';

use SabbirTechLabs\TradeMatrix\Application\Rules\RuleException;
use SabbirTechLabs\TradeMatrix\Application\Rules\RuleService;
use SabbirTechLabs\TradeMatrix\Application\Security\Authorization;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Connection;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\DatabaseException;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Tables;
use SabbirTechLabs\TradeMatrix\Infrastructure\Rules\RuleStore;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\actor;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\check;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\readEvidence;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\receiptCount;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\requireTestSite;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\sampleRule;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\writeEvidence;

requireTestSite();
$action    = $args[0] ?? '';
$directory = $args[1] ?? '';
$admin     = actor( 'lane_admin', 'administrator' );
$service   = new RuleService( Authorization::rules(...) );
$tables    = Tables::forSite();

// Barriers are only exchanged through the caller's unique, local evidence directory.
$waitFor = static function ( string $name ) use ( $directory ): void {
	$until = hrtime( true ) + 25_000_000_000;
	do {
		if ( is_file( $directory . DIRECTORY_SEPARATOR . $name ) ) {
			return;
		}
		usleep( 25_000 );
	} while ( hrtime( true ) < $until );
	throw new RuntimeException( 'Timed out waiting for an independent test process.' );
};

if ( 'prepare' === $action ) {
	$metadata = $service->list( $admin->ID );
	$body     = sampleRule( 'Transaction ' . wp_generate_uuid4(), 'active' );
	$created  = $service->create( $admin->ID, $metadata['epoch'], wp_generate_uuid4(), $body );
	writeEvidence( $directory, 'race.json', $created );
	return;
}

$seed = readEvidence( $directory, 'race.json' );
$id   = $seed['id'];

if ( 'writer' === $action ) {
	$writer = $args[2] ?? '';
	check( in_array( $writer, [ 'first', 'second' ], true ), 'Specify the writer identity.' );
	$before = $service->get( $admin->ID, $id );
	check( $before['rule'] === $seed['rule'] && $before['revision'] === $seed['revision'], 'Writer did not independently observe the original aggregate.' );
	$uuid = wp_generate_uuid4();
	writeEvidence( $directory, $writer . '-ready.json', [ 'pid' => getmypid(), 'version' => $before['rule']['version'] ] );
	$waitFor( 'start-writers.json' );
	$body = $seed['rule']['body'];
	$body['label'] .= ' ' . $writer;
	$body['groups'] = [ 'vip' ];
	$body['target']['ids'] = array_slice( $body['target']['ids'], 1 );
	$body['tiers'][1]['value'] = '5.00';
	try {
		$result = $service->update( $admin->ID, $seed['epoch'], $uuid, $id, $seed['version'], $body );
		writeEvidence( $directory, $writer . '-done.json', [ 'status' => 200, 'request_id' => $uuid, 'rule' => $result['rule'], 'revision' => $result['revision'] ] );
	} catch ( RuleException $error ) {
		check( 409 === $error->httpStatus, 'Unexpected concurrent update error.' );
		writeEvidence( $directory, $writer . '-done.json', [ 'status' => 409, 'request_id' => $uuid ] );
	}
	return;
}

if ( 'reader' === $action ) {
	$db = Connection::open();
	try {
		$store = new RuleStore( $db, $tables );
		$db->transaction(
			static function () use ( $db, $store, $seed, $id, $directory, $waitFor ): void {
				$first = $store->config();
				check( (string) $first['pricing_revision'] === $seed['revision'] && $store->get( $id ) === $seed['rule'], 'Initial pinned snapshot disagrees with the original aggregate.' );
				$beforeId = $db->row( 'SELECT CONNECTION_ID() AS id' );
				writeEvidence( $directory, 'reader-ready.json', [ 'pid' => getmypid(), 'connection' => (string) $beforeId['id'] ] );
				$waitFor( 'writers-finished.json' );
				check( $store->config() === $first && $store->get( $id ) === $seed['rule'], 'Concurrent commit changed the pinned snapshot.' );
				check( $db->row( 'SELECT CONNECTION_ID() AS id' ) === $beforeId, 'The pinned reader connection changed.' );
			},
			true
		);
	} finally {
		$db->close();
	}
	$fresh = $service->get( $admin->ID, $id );
	check( (int) $fresh['rule']['version'] === (int) $seed['version'] + 1 && (int) $fresh['revision'] === (int) $seed['revision'] + 1, 'Fresh reader did not observe exactly one commit.' );
	writeEvidence( $directory, 'reader-done.json', [ 'rule' => $fresh['rule'], 'revision' => $fresh['revision'] ] );
	return;
}

check( 'verify' === $action, 'Invalid transaction test action.' );
$first    = readEvidence( $directory, 'first-done.json' );
$second   = readEvidence( $directory, 'second-done.json' );
$reader   = readEvidence( $directory, 'reader-done.json' );
$statuses = [ $first['status'], $second['status'] ];
sort( $statuses );
check( $statuses === [ 200, 409 ], 'Two writers with the same version did not produce one commit and one conflict.' );
$workers = [];
foreach ( [ 'first-ready.json', 'second-ready.json', 'reader-ready.json' ] as $name ) {
	$workers[] = readEvidence( $directory, $name )['pid'];
}
check( 3 === count( array_unique( $workers ) ), 'Independent writer and reader processes were not observed.' );
$winner = $first['status'] === 200 ? $first : $second;
$loser  = $first['status'] === 409 ? $first : $second;
check( $winner['rule'] === $reader['rule'] && $winner['revision'] === $reader['revision'], 'Fresh aggregate is different from the committed update.' );
check( 1 === receiptCount( $winner['request_id'] ) && 0 === receiptCount( $loser['request_id'] ), 'Unexpected durable receipt count after concurrent mutation.' );

$before = $service->get( $admin->ID, $id );
$cases  = [
	'rule_groups' => 'INSERT INTO %s (rule_id,group_key) VALUES (?,99)',
	'rule_targets' => 'INSERT INTO %s (rule_id,target_kind,object_id) VALUES (?,99,1)',
	'rule_tiers' => 'INSERT INTO %s (rule_id,min_qty,adjustment_kind,adjustment_value) VALUES (?,0,1,1.000)',
];
$body = $before['rule']['body'];
$body['label'] .= ' rollback';
$body['groups'] = [ 'standard', 'vip' ];
$body['target']['ids'] = $seed['rule']['body']['target']['ids'];
$body['tiers'][1]['value'] = '6.00';
foreach ( $cases as $child => $statement ) {
	$db = Connection::open();
	$uuid = wp_generate_uuid4();
	$receiptId = hex2bin( str_replace( '-', '', $uuid ) );
	$reference = [];
	try {
		$store = new RuleStore( $db, $tables );
		try {
			$db->transaction(
				static function () use ( $db, $store, $tables, $id, $before, $body, $receiptId, $child, $statement, &$reference ): void {
					$config = $store->config( true );
					$version = (string) ( (int) $before['rule']['version'] + 1 );
					$store->replace( $id, $before['rule']['version'], $version, $body, $before['rule']['binding'] );
					$reference = [ 'id' => $id, 'version' => $version, 'revision' => $store->advanceRevision( $config ) ];
					$store->addReceipt( $receiptId, hash( 'sha256', $receiptId, true ), RuleStore::RULE_RESOURCE, $reference );
					$db->execute( sprintf( $statement, $tables->name( $child ) ), [ $id ] );
				}
			);
			throw new RuntimeException( 'The database accepted an invalid aggregate child.' );
		} catch ( DatabaseException $error ) {
			check( $reference !== [] && $error->getCode() === 4025, 'Expected a CHECK violation after staging the complete aggregate.' );
		}
	} finally {
		$db->close();
	}
	check( $service->get( $admin->ID, $id ) === $before && 0 === receiptCount( $uuid ), 'Failed aggregate write changed the rule, revision, or receipt state.' );
}
$service->archive( $admin->ID, $seed['epoch'], wp_generate_uuid4(), $id, $winner['rule']['version'] );
writeEvidence( $directory, 'transactions-result.json', [ 'statuses' => $statuses, 'independent_worker_count' => count( $workers ), 'snapshot_preserved' => true, 'rollback_constraints' => array_keys( $cases ) ] );
echo "Independent writer conflict, coherent old and new snapshots, and aggregate rollback verified.\n";
