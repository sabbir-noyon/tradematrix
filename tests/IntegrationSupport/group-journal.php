<?php
/**
 * Synthetic membership and advisory-lock loss checks on an isolated lane.
 *
 * @package TradeMatrix
 */

use SabbirTechLabs\TradeMatrix\Application\Security\GroupException;
use SabbirTechLabs\TradeMatrix\Application\Security\GroupService;
use SabbirTechLabs\TradeMatrix\Application\Security\Roles;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Connection;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\DatabaseException;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Tables;
use SabbirTechLabs\TradeMatrix\Infrastructure\Groups\Journal;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\actor;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\check;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\nativePrices;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\readEvidence;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\receiptCount;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\request;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\requireTestSite;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\writeEvidence;

require_once dirname( __DIR__ ) . '/Integration/Support.php';

requireTestSite();
check(
	in_array( DB_NAME . '@' . DB_HOST, [ 'tmx_current@127.0.0.1:13781', 'tmx_minimum@127.0.0.1:13782' ], true ),
	'Use the exact established synthetic TradeMatrix runtime database.'
);

$action    = $args[0] ?? '';
$directory = $args[1] ?? '';
$admin     = actor( 'lane_admin', 'administrator' )->ID;
$groups    = new GroupService();
$tables    = Tables::forSite();

$newUser = static function ( string $role ): WP_User {
	$suffix = bin2hex( random_bytes( 6 ) );
	$login  = 'tmx_journal_' . $suffix;
	$id     = wp_insert_user(
		[
			'user_login' => $login,
			'user_pass'  => wp_generate_password( 24 ),
			'user_email' => $login . '@example.invalid',
			'role'       => $role,
		]
	);
	check( is_int( $id ), 'Could not create the synthetic membership fixture.' );
	$user = get_userdata( $id );
	check( $user instanceof WP_User, 'The synthetic membership fixture is missing.' );
	return $user;
};

$expect = static function ( string $code, int $status, Closure $work ): void {
	try {
		$work();
	} catch ( GroupException $error ) {
		check( $error->errorCode === $code && $error->httpStatus === $status, 'Unexpected membership error.' );
		return;
	}
	check( false, 'The membership operation unexpectedly succeeded.' );
};

$verifyRoles = static function ( int $id, string $managed, string $other ): void {
	clean_user_cache( $id );
	$user = get_userdata( $id );
	check(
		$user instanceof WP_User
			&& in_array( 'customer', $user->roles, true )
			&& in_array( 'subscriber', $user->roles, true )
			&& in_array( $managed, $user->roles, true )
			&& ! in_array( $other, $user->roles, true )
			&& user_can( $user, 'read' )
			&& ! user_can( $user, 'manage_options' )
			&& ! user_can( $user, 'manage_woocommerce' ),
		'Managed assignment changed an unrelated role or granted privilege.'
	);
};

if ( 'prepare' === $action ) {
	nativePrices();
	$customer = $newUser( 'customer' );
	$customer->add_role( 'subscriber' );
	$manager = $newUser( 'shop_manager' );
	$manager->add_cap( Roles::GROUPS );
	$expect( 'tradematrix_forbidden', 403, static fn () => $groups->get( $manager->ID, $customer->ID ) );
	$expect( 'tradematrix_forbidden', 403, static fn () => $groups->get( $customer->ID, $manager->ID ) );
	$expect( 'tradematrix_forbidden', 403, static fn () => $groups->get( $admin, $admin ) );
	$expect( 'tradematrix_forbidden', 403, static fn () => $groups->get( $admin, $manager->ID ) );

	$route = '/customers/' . $customer->ID . '/group';
	request( 0, 'GET', $route, 401 );
	request( $manager->ID, 'GET', $route, 403 );
	$original = request( $admin, 'GET', $route, 200 )->get_data();
	check( 'none' === $original['group'] && ! $original['pending'], 'Unexpected initial membership state.' );
	$uuid = wp_generate_uuid4();
	$body = [
		'epoch'            => $original['epoch'],
		'request_id'       => $uuid,
		'membership_token' => $original['token'],
		'group'            => 'standard',
	];
	$changed = request( $admin, 'PATCH', $route, 200, $body )->get_data();
	check( 'standard' === $changed['current']['group'] && ! $changed['replayed'], 'The first assignment was not applied.' );
	$verifyRoles( $customer->ID, Roles::STANDARD, Roles::VIP );

	$replayed = request( $admin, 'PATCH', $route, 200, $body )->get_data();
	check( $replayed['replayed'] && $replayed['revision'] === $changed['revision'] && 1 === receiptCount( $uuid ), 'Membership replay did not preserve its durable outcome.' );
	request( $manager->ID, 'PATCH', $route, 403, $body );
	request( $admin, 'PATCH', $route, 409, array_replace( $body, [ 'group' => 'vip' ] ) );
	$stale = wp_generate_uuid4();
	request( $admin, 'PATCH', $route, 409, array_replace( $body, [ 'request_id' => $stale, 'group' => 'vip' ] ) );
	check( 0 === receiptCount( $stale ), 'A stale operation wrote a receipt.' );

	$fresh = request( $admin, 'PATCH', $route, 200, array_replace( $body, [
		'request_id'       => wp_generate_uuid4(),
		'membership_token' => $changed['current']['token'],
		'group'            => 'vip',
	] ) )->get_data();
	check( 'vip' === $fresh['current']['group'], 'The fresh switch did not apply.' );
	$verifyRoles( $customer->ID, Roles::VIP, Roles::STANDARD );

	$target = $newUser( 'customer' );
	$target->add_role( 'subscriber' );
	$seed = $groups->get( $admin, $target->ID );
	writeEvidence( $directory, 'group-journal-seed.json', [
		'target'   => $target->ID,
		'uuid'     => wp_generate_uuid4(),
		'revision' => $seed['revision'],
	] );
	echo "Group REST permissions, self/privileged denial, stale and durable replay checks passed.\n";
	return;
}

$seed   = readEvidence( $directory, 'group-journal-seed.json' );
$target = $seed['target'];
$uuid   = $seed['uuid'];
check( is_int( $target ) && $target > 0 && wp_is_uuid( $uuid, 4 ), 'Invalid scoped membership fixture input.' );
$lock = 'tmx_g_' . substr( hash( 'sha256', DB_NAME . ':' . $tables->name( 'group_state' ) . ':' . $target ), 0, 56 );

if ( 'writer' === $action ) {
	global $wpdb;
	$paused = false;
	$wordpressId = $wpdb->dbh->thread_id;
	$view   = $groups->get( $admin, $target );
	check( 'none' === $view['group'] && $seed['revision'] === $view['revision'], 'The lock-loss fixture was changed before the worker started.' );
	add_action(
		'add_user_role',
		static function ( int $userId, string $role ) use ( $target, $uuid, $lock, $directory, $wordpressId, &$paused ): void {
			if ( $userId !== $target || $role !== Roles::VIP ) {
				return;
			}
			$observer = Connection::open();
			try {
				$owner     = (int) ( $observer->row( 'SELECT IS_USED_LOCK(?) AS owner', [ $lock ] )['owner'] ?? 0 );
				$observerId = (int) $observer->row( 'SELECT CONNECTION_ID() AS id' )['id'];
				check( $owner > 0 && $owner !== $observerId && $owner !== $wordpressId && 1 === receiptCount( $uuid ), 'The writer has no distinct lock and durable receipt.' );
			} finally {
				$observer->close();
			}
			$paused = true;
			writeEvidence( $directory, 'group-journal-writer-ready.json', [ 'pid' => getmypid(), 'owner' => $owner, 'wordpress_connection' => $wordpressId ] );
			$until = hrtime( true ) + 40_000_000_000;
			do {
				if ( is_file( $directory . DIRECTORY_SEPARATOR . 'group-journal-release.json' ) ) {
					return;
				}
				usleep( 25_000 );
			} while ( hrtime( true ) < $until );
			throw new RuntimeException( 'Timed out while pausing the synthetic role writer.' );
		},
		10,
		2
	);
	try {
		$groups->assign( $admin, $target, $view['epoch'], $uuid, $view['token'], 'vip' );
	} catch ( DatabaseException $error ) {
		check( $paused && 1 === receiptCount( $uuid ), 'The pin loss did not leave exactly one durable pending receipt.' );
		$verifyRoles( $target, Roles::VIP, Roles::STANDARD );
		check( $wordpressId === $wpdb->dbh->thread_id, 'The original WordPress session did not survive the isolated lock loss.' );
		writeEvidence( $directory, 'group-journal-writer-stopped.json', [ 'pid' => getmypid(), 'connection_failed' => true ] );
		return;
	}
	throw new RuntimeException( 'A writer with a lost pin unexpectedly settled the membership operation.' );
}

if ( 'contender' === $action ) {
	$barrier = readEvidence( $directory, 'group-journal-writer-ready.json' );
	check( (string) $barrier['pid'] === ( $args[2] ?? '' ), 'The barrier is not from the expected test process.' );
	$db = Connection::open();
	try {
		$journal  = new Journal( $db, $tables );
		$recorded = $journal->receipt( str_replace( '-', '', $uuid ) );
		$pending  = $journal->subject( $target );
		$owner    = (int) ( $db->row( 'SELECT IS_USED_LOCK(?) AS owner', [ $lock ] )['owner'] ?? 0 );
		$own      = (int) $db->row( 'SELECT CONNECTION_ID() AS id' )['id'];
		check(
			$owner > 0 && $owner === $barrier['owner'] && $owner !== $own && $owner !== $barrier['wordpress_connection']
				&& $recorded !== null && 3 === (int) $recorded['resource_type'] && 0 === (int) $recorded['outcome']
				&& $target === (int) $recorded['resource_id'] && str_replace( '-', '', $uuid ) === $pending['operation'],
			'The advisory-lock owner is not the prepared pending membership writer.'
		);
		// Only the numeric connection ID verified against this synthetic subject's lock is used.
		$db->execute( 'KILL CONNECTION ' . $owner );
		check( $db->row( 'SELECT IS_USED_LOCK(?) AS owner', [ $lock ] )['owner'] === null, 'The synthetic advisory lock did not release.' );
	} finally {
		$db->close();
	}

	$visible = $groups->get( $admin, $target );
	check( $visible['pending'] && $visible['token'] === null, 'A pending subject was presented as available.' );
	$replacement = wp_generate_uuid4();
	$expect( 'tradematrix_membership_pending', 409, static fn () => $groups->assign( $admin, $target, $visible['epoch'], $replacement, str_repeat( 'a', 64 ), 'standard' ) );
	check( 0 === receiptCount( $replacement ) && 1 === receiptCount( $uuid ), 'A replacement writer reserved a journal entry.' );
	$verifyRoles( $target, Roles::VIP, Roles::STANDARD );
	writeEvidence( $directory, 'group-journal-contender.json', [ 'pid' => getmypid(), 'original_writer_pid' => $barrier['pid'], 'replacement_refused' => true ] );
	echo "Native session loss released the advisory lock, while the durable journal refused a replacement writer.\n";
	return;
}

if ( 'verify-pending' === $action ) {
	$stillPending = $groups->get( $admin, $target );
	check( $stillPending['pending'] && $stillPending['revision'] === $seed['revision']
		&& $stillPending['token'] === null && 1 === receiptCount( $uuid ),
		'A CLI call without explicit drain confirmation advanced the pending operation.' );
	return;
}

if ( 'verify-recovered' === $action ) {
	$old    = readEvidence( $directory, 'group-journal-writer-stopped.json' );
	$second = readEvidence( $directory, 'group-journal-contender.json' );
	check( $second['pid'] !== $old['pid'] && $second['original_writer_pid'] === $old['pid'] && $old['connection_failed'], 'Independent writer and contender evidence is incomplete.' );
	$fresh = $groups->get( $admin, $target );
	check(
		! $fresh['pending'] && 'vip' === $fresh['group'] && is_string( $fresh['token'] )
			&& (int) $fresh['revision'] === (int) $seed['revision'] + 1
			&& 1 === receiptCount( $uuid ),
		'Drained reconciliation did not advance exactly the scoped subject revision.'
	);
	$db = Connection::open();
	try {
		$op      = str_replace( '-', '', $uuid );
		$journal = new Journal( $db, $tables );
		$receipt = $journal->receipt( $op );
		$audit   = $tables->name( 'group_audit' );
		$settled = $db->row( "SELECT outcome, completed_at FROM {$audit} WHERE operation_id = UNHEX(?) AND subject_id = ?", [ $op, $target ] );
		check( 1 === (int) $receipt['outcome'] && (string) $receipt['resource_version'] === $fresh['revision']
			&& 1 === (int) $settled['outcome'] && $settled['completed_at'] !== null, 'The audit and receipt were not settled together.' );
	} finally {
		$db->close();
	}
	$verifyRoles( $target, Roles::VIP, Roles::STANDARD );
	nativePrices();
	echo "Drained reconciliation settled the matching audit and receipt exactly once and preserved unrelated roles and native prices.\n";
	return;
}

throw new InvalidArgumentException( 'Unknown synthetic group journal test action.' );
