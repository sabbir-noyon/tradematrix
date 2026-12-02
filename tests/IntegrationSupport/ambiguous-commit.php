<?php
/**
 * Exercise rule receipt reconciliation through real transactions with a simulated lost commit acknowledgement.
 *
 * @package TradeMatrix
 */

use SabbirTechLabs\TradeMatrix\Application\Rules\MutationRunner;
use SabbirTechLabs\TradeMatrix\Application\Rules\RuleException;
use SabbirTechLabs\TradeMatrix\Application\Rules\RuleService;
use SabbirTechLabs\TradeMatrix\Application\Security\Authorization;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\AmbiguousCommit;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\DatabaseException;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\actor;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\check;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\receiptCount;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\requireTestSite;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\sampleRule;

require_once dirname( __DIR__ ) . '/Integration/Support.php';
requireTestSite();

$account = actor( 'lane_admin', 'administrator' )->ID;
$allowed = true;
$authorize = static function ( int $actorId ) use ( &$allowed ): bool {
	return $allowed && Authorization::rules( $actorId );
};
$normal = new RuleService( $authorize );
$runner = new MutationRunner( $authorize );
$epoch  = $normal->list( $account )['epoch'];

$expect = static function ( string $code, int $status, Closure $work ): void {
	try {
		$work();
	} catch ( RuleException $error ) {
		check( $error->errorCode === $code && $error->httpStatus === $status, 'An unexpected redacted rule error was returned.' );
		return;
	}

	check( false, 'The operation unexpectedly succeeded.' );
};

$issue = static function ( string $topic ): array {
	$requestId = wp_generate_uuid4();
	return array( $requestId, sampleRule( 'Receipt check ' . $topic . ' ' . $requestId ) );
};

$archive = static function ( array $reference ) use ( $normal, $account, $epoch ): void {
	$normal->archive( $account, $epoch, wp_generate_uuid4(), $reference['id'], $reference['version'] );
};

list( $requestId, $body ) = $issue( 'committed' );
$calls = 0;
$lostAck = new RuleService(
	$authorize,
	static function ( Closure $work ) use ( $runner, &$calls ): array {
		$result = $runner->withConnection( $work );
		if ( 1 === ++$calls ) {
			throw new AmbiguousCommit( 'Test-only lost acknowledgement after a real commit.' );
		}
		return $result;
	}
);
$committed = $lostAck->create( $account, $epoch, $requestId, $body );
check( 2 === $calls && $committed['replayed'] && 1 === receiptCount( $requestId ), 'The committed receipt was not reconciled on a fresh session.' );
check( $committed['rule']['body']['label'] === $body['label'], 'The reconciled aggregate did not match the committed rule.' );
$archive( $committed );
$archivedReplay = $normal->create( $account, $epoch, $requestId, $body );
check( $archivedReplay['id'] === $committed['id'] && $archivedReplay['version'] === $committed['version']
	&& $archivedReplay['revision'] === $committed['revision'] && ! isset( $archivedReplay['rule'] ),
	'An updated aggregate must leave the original receipt reference intact.' );
$newBody          = $body;
$newBody['label'] .= ' changed';
$expect( 'tmx_conflict', 409, static fn (): array => $normal->create( $account, $epoch, $requestId, $newBody ) );

list( $requestId, $body ) = $issue( 'revoked' );
$calls = 0;
$revoked = new RuleService(
	$authorize,
	static function ( Closure $work ) use ( $runner, &$calls, &$allowed ): array {
		++$calls;
		$runner->withConnection( $work );
		$allowed = false;
		throw new AmbiguousCommit( 'Test-only lost acknowledgement, followed by a permission change.' );
	}
);
$expect( 'tmx_forbidden', 403, static fn (): array => $revoked->create( $account, $epoch, $requestId, $body ) );
check( 1 === $calls && 1 === receiptCount( $requestId ), 'Reconciliation unexpectedly bypassed current authorization.' );
$allowed = true;
$reference = $normal->create( $account, $epoch, $requestId, $body );
check( $reference['replayed'], 'The original receipt should remain after reauthorization.' );
$archive( $reference );

list( $requestId, $body ) = $issue( 'missing' );
$calls = 0;
$missing = new RuleService(
	$authorize,
	static function ( Closure $work ) use ( $runner, &$calls ): array {
		if ( 1 === ++$calls ) {
			throw new AmbiguousCommit( 'Test-only uncertain request whose write did not run.' );
		}
		return $runner->withConnection( $work );
	}
);
$revision = $normal->list( $account )['revision'];
$expect( 'tmx_retry_same_request', 503, static fn (): array => $missing->create( $account, $epoch, $requestId, $body ) );
check( 2 === $calls && 0 === receiptCount( $requestId ) && $revision === $normal->list( $account )['revision'],
	'Missing receipt reconciliation must not write or advance the revision automatically.' );
$reference = $normal->create( $account, $epoch, $requestId, $body );
check( ! $reference['replayed'] && 1 === receiptCount( $requestId ), 'Retry with the same request UUID should commit once.' );
$archive( $reference );

list( $requestId, $body ) = $issue( 'indeterminate' );
$calls = 0;
$unreadable = new RuleService(
	$authorize,
	static function ( Closure $work ) use ( $runner, &$calls ): array {
		if ( 1 === ++$calls ) {
			$runner->withConnection( $work );
			throw new AmbiguousCommit( 'Test-only lost acknowledgement after a real commit.' );
		}
		throw new DatabaseException( 'Test-only unavailable confirmation session.' );
	}
);
$expect( 'tmx_indeterminate', 503, static fn (): array => $unreadable->create( $account, $epoch, $requestId, $body ) );
check( 2 === $calls && 1 === receiptCount( $requestId ), 'Unavailable confirmation must preserve the original committed operation.' );
$reference = $normal->create( $account, $epoch, $requestId, $body );
check( $reference['replayed'], 'Retry with the same UUID should reconcile the indeterminate operation.' );
$archive( $reference );

echo "Real receipt writes with simulated lost acknowledgement: replay, stale projection, digest conflict, reauthorization, no receipt and indeterminate outcomes passed.\n";
