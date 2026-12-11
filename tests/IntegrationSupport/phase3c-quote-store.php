<?php
/**
 * Run reviewed quote persistence checks in the named offline v3 copy.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

use SabbirTechLabs\TradeMatrix\Application\Cart\Shopper;
use SabbirTechLabs\TradeMatrix\Application\Rules\SettingsService;
use SabbirTechLabs\TradeMatrix\Application\Security\Authorization;
use SabbirTechLabs\TradeMatrix\Application\Security\GroupService;
use SabbirTechLabs\TradeMatrix\Domain\Checkout\AttemptOutcome;
use SabbirTechLabs\TradeMatrix\Infrastructure\Checkout\QuoteCapacityExhausted;
use SabbirTechLabs\TradeMatrix\Infrastructure\Checkout\QuoteStore;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Connection;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Schema;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Tables;
use SabbirTechLabs\TradeMatrix\Infrastructure\Groups\Journal;

if ( PHP_SAPI !== 'cli' || ! defined( 'TMX_QUOTE_OFFLINE_PROBE' ) || ! TMX_QUOTE_OFFLINE_PROBE
	|| ! defined( 'DB_NAME' ) || DB_USER !== DB_NAME
	|| ! in_array( [ DB_NAME, DB_HOST ], [
		[ 'tmxv3probecurrentda98e3a789ee', '127.0.0.1:13781' ],
		[ 'tmxv3probeminimumfdcbdaa3fac3', '127.0.0.1:13782' ],
	], true ) || 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'Refusing to run outside the named offline quote probe.' );
}

$check = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};
$deny = static function ( callable $action, string $message ) use ( $check ): void {
	try {
		$action();
	} catch ( UnexpectedValueException $error ) {
		$check( $error->getMessage() === $message, 'Unexpected denial boundary.' );
		return;
	}
	throw new RuntimeException( 'Expected fail-closed quote decision.' );
};
$db = Connection::open();
$tables = Tables::forSite();
$quoteTable = $tables->name( 'checkout_quote' );
$ownerTable = $tables->name( 'checkout_owner' );
( new Schema( $db, $tables ) )->assertReady();
$prior = $db->row( "SELECT * FROM {$quoteTable} WHERE order_id=999999" );
$check( $prior !== null && 'payment_may_have_started' === $prior['state'], 'Missing prior protected attempt.' );
$priorOwner = $db->row( "SELECT * FROM {$ownerTable} WHERE owner_digest=?", [ $prior['owner_digest'] ] );
$check( $prior['fence'] === $priorOwner['active_fence'], 'Missing prior owner fence.' );
$admin = get_user_by( 'login', 'lane_admin' );
$check( $admin instanceof WP_User && Authorization::settings( $admin->ID ), 'Missing synthetic operator.' );
$settings = new SettingsService( Authorization::settings(...) );
$state = $settings->get( $admin->ID );
$check( ! $state['enabled_requested'] && $state['review_required'] && [ 'currency' => 'USD', 'decimals' => 2 ] === $state['binding'], 'Unsafe fixture preflight.' );
$nonce = bin2hex( random_bytes( 6 ) );
$shopperId = wp_insert_user( [
	'user_login' => 'tmx3c_quote_' . $nonce,
	'user_pass' => wp_generate_password( 48, true, true ),
	'user_email' => 'tmx3c-quote-' . $nonce . '@example.test',
	'role' => 'customer',
] );
$check( is_int( $shopperId ), 'Could not create a scoped synthetic shopper.' );
$groups = new GroupService();
$assign = static function ( string $group ) use ( $groups, $admin, $shopperId ): void {
	$view = $groups->get( $admin->ID, $shopperId );
	$groups->assign( $admin->ID, $shopperId, $view['epoch'], wp_generate_uuid4(), $view['token'], $group );
};
$assign( 'standard' );
$owner = random_bytes( 32 );
$cart = random_bytes( 32 );
$material = random_bytes( 32 );
$store = new QuoteStore( $db, $tables );
$orderId = null;
$change = static function ( array $changes ) use ( $settings, $admin ): array {
	$view = $settings->get( $admin->ID );
	return $settings->update( $admin->ID, $view['epoch'], wp_generate_uuid4(), $view['revision'], $changes );
};
try {
	$change( [ 'acknowledge_binding' => [ 'currency' => 'USD', 'decimals' => 2 ] ] );
	$change( [ 'enabled' => true ] );
	wp_set_current_user( $shopperId );
	$shopper = ( new Shopper() )->read( true );
	$check( 'standard' === $shopper['group'], 'Synthetic shopper did not have standard authority.' );
	$epoch = hex2bin( $shopper['epoch'] );
	$revision = $shopper['revision'];
	$authorityDenial = 'Checkout attempt cannot be authorized.';
	$classic = $store->issue( $owner, $epoch, 'classic', $revision, $cart, $material, $shopper );
	$blocks = $store->issue( $owner, $epoch, 'blocks', $revision, $cart, $material, $shopper );
	for ( $i = 1; $i < 5; ++$i ) {
		$store->issue( $owner, $epoch, 'classic', $revision, $cart, $material, $shopper );
	}
	$beforeReuse = $db->rows( "SELECT * FROM {$quoteTable} WHERE owner_digest=? ORDER BY quote_digest", [ $owner ] );
	try {
		$store->issue( $owner, $epoch, 'classic', $revision, $cart, $material, $shopper );
		throw new RuntimeException( 'Sixth live quote acquired capacity.' );
	} catch ( QuoteCapacityExhausted $expected ) {
		$check( 'The reviewed quote limit was reached.' === $expected->getMessage(), 'Unexpected quote capacity outcome.' );
	}
	for ( $i = 0; $i < 7; ++$i ) {
		$check( $store->reuse( $classic, $owner, $epoch, 'classic', $revision, $cart, $material, $shopper ), 'A repeated equivalent review could not reuse its current reference.' );
	}
	$check( $store->reuse( $blocks, $owner, $epoch, 'blocks', $revision, $cart, $material, $shopper ), 'Classic capacity affected Blocks reuse.' );
	$check( ! $store->reuse( $classic, $owner, $epoch, 'blocks', $revision, $cart, $material, $shopper ), 'Cross-channel reuse accepted.' );
	$check( ! $store->reuse( $classic, random_bytes( 32 ), $epoch, 'classic', $revision, $cart, $material, $shopper ), 'Wrong owner reuse accepted.' );
	$check( ! $store->reuse( $classic, $owner, $epoch, 'classic', $revision, random_bytes( 32 ), $material, $shopper ), 'Wrong cart reuse accepted.' );
	$check( ! $store->reuse( $classic, $owner, $epoch, 'classic', $revision, $cart, random_bytes( 32 ), $shopper ), 'Wrong material reuse accepted.' );
	$check( $beforeReuse === $db->rows( "SELECT * FROM {$quoteTable} WHERE owner_digest=? ORDER BY quote_digest", [ $owner ] ), 'Reuse changed quote rows, capacity or expiration.' );
	$deny( static fn () => $store->claim( $classic, $owner, $epoch, 'blocks', $revision, $cart, $material, $shopper ), $authorityDenial );
	$deny( static fn () => $store->claim( $classic, $owner, $epoch, 'classic', $revision, random_bytes( 32 ), $material, $shopper ), $authorityDenial );
	$deny( static fn () => $store->claim( $classic, $owner, $epoch, 'classic', $revision, $cart, random_bytes( 32 ), $shopper ), $authorityDenial );

	$mismatch = $shopper;
	$mismatch['binding']['decimals'] = 3;
	$deny( static fn () => $store->claim( $classic, $owner, $epoch, 'classic', $revision, $cart, $material, $mismatch ), 'Checkout monetary authority changed.' );

	// Observe a real, committed membership transition while native roles are being written.
	$observed = false;
	$observe = static function ( int $id, string $role ) use ( $db, $tables, $shopperId, $store, $classic, $owner, $epoch, $revision, $cart, $material, $shopper, $check, $deny, &$observed ): void {
		if ( $id !== $shopperId || 'tmx_wholesale_vip' !== $role ) {
			return;
		}
		$check( null !== ( new Journal( $db, $tables ) )->subject( $id )['operation'], 'Expected durable pending membership.' );
		$deny( static fn () => $store->claim( $classic, $owner, $epoch, 'classic', $revision, $cart, $material, $shopper ), 'Checkout membership authority changed.' );
		$observed = true;
	};
	add_action( 'add_user_role', $observe, 10, 2 );
	try {
		$assign( 'vip' );
	} finally {
		remove_action( 'add_user_role', $observe, 10 );
	}
	$check( $observed, 'Pending membership callback did not execute.' );
	$assign( 'standard' );
	wp_set_current_user( 0 );
	wp_set_current_user( $shopperId );
	$shopper = ( new Shopper() )->read( true );
	$revision = $shopper['revision'];
	$deny( static fn () => $store->claim( $classic, $owner, $epoch, 'classic', $revision, $cart, $material, $shopper ), $authorityDenial );

	// A distinct owner and fresh reviewed quote prove the successful transition.
	$claimOwner = random_bytes( 32 );
	$classic = $store->issue( $claimOwner, $epoch, 'classic', $revision, $cart, $material, $shopper );
	$blocks = $store->issue( $claimOwner, $epoch, 'blocks', $revision, $cart, $material, $shopper );
	$fence = $store->claim( $classic, $claimOwner, $epoch, 'classic', $revision, $cart, $material, $shopper );
	$check( strlen( $fence ) === 32, 'Invalid fence length.' );
	$check( ! $store->reuse( $classic, $claimOwner, $epoch, 'classic', $revision, $cart, $material, $shopper ), 'A claimed quote became reusable.' );
	$check( ! $store->reuse( $blocks, $claimOwner, $epoch, 'blocks', $revision, $cart, $material, $shopper ), 'An active checkout owner acquired a review reference.' );
	$deny( static fn () => $store->claim( $classic, $claimOwner, $epoch, 'classic', $revision, $cart, $material, $shopper ), $authorityDenial );
	$deny( static fn () => $store->claim( $blocks, $claimOwner, $epoch, 'blocks', $revision, $cart, $material, $shopper ), $authorityDenial );
	$order = wc_create_order( [ 'status' => 'checkout-draft', 'customer_id' => $shopperId, 'created_via' => 'tmx-quote-store-probe' ] );
	$check( $order instanceof WC_Order && 'checkout-draft' === $order->get_status(), 'Missing offline checkout draft.' );
	$orderId = (string) $order->get_id();
	$deny( static fn () => $store->bindOrder( $classic, $claimOwner, $epoch, $revision, random_bytes( 32 ), $orderId, $shopper ), $authorityDenial );
	$store->bindOrder( $classic, $claimOwner, $epoch, $revision, $fence, $orderId, $shopper );
	$store->markPaymentMayHaveStarted( $classic, $claimOwner, $epoch, $revision, $fence, $orderId, $shopper );
	$deny( static fn () => $store->markPaymentMayHaveStarted( $classic, $claimOwner, $epoch, $revision, $fence, $orderId, $shopper ), $authorityDenial );
	$row = $db->row( "SELECT state, order_id, claim_revision FROM {$quoteTable} WHERE quote_digest=?", [ $classic->digest() ] );
	$check( 'payment_may_have_started' === $row['state'] && $orderId === (string) $row['order_id'] && $revision === (string) $row['claim_revision'], 'Missing durable fenced payment marker.' );

	$releaseDenial = 'Checkout attempt cannot be released.';
	$deny( static fn () => $store->releaseBeforeOrder( $classic, $claimOwner, $fence, AttemptOutcome::VerifiedNoOrderOrPayment, true ), $releaseDenial );
	$recoveryOwner = random_bytes( 32 );
	$abandoned = $store->issue( $recoveryOwner, $epoch, 'classic', $revision, $cart, $material, $shopper );
	$oldFence = $store->claim( $abandoned, $recoveryOwner, $epoch, 'classic', $revision, $cart, $material, $shopper );
	$deny( static fn () => $store->releaseBeforeOrder( $abandoned, $recoveryOwner, $oldFence, AttemptOutcome::Unknown, true ), $releaseDenial );
	$deny( static fn () => $store->releaseBeforeOrder( $abandoned, $recoveryOwner, $oldFence, AttemptOutcome::VerifiedNoOrderOrPayment, false ), $releaseDenial );
	$store->releaseBeforeOrder( $abandoned, $recoveryOwner, $oldFence, AttemptOutcome::VerifiedNoOrderOrPayment, true );
	$deny( static fn () => $store->claim( $abandoned, $recoveryOwner, $epoch, 'classic', $revision, $cart, $material, $shopper ), $authorityDenial );
	$fresh = $store->issue( $recoveryOwner, $epoch, 'blocks', $revision, $cart, $material, $shopper );
	$freshFence = $store->claim( $fresh, $recoveryOwner, $epoch, 'blocks', $revision, $cart, $material, $shopper );
	$check( $oldFence !== $freshFence, 'The new attempt reused the old fence.' );
	$deny( static fn () => $store->bindOrder( $abandoned, $recoveryOwner, $epoch, $revision, $oldFence, $orderId, $shopper ), $authorityDenial );
	$store->releaseBeforeOrder( $fresh, $recoveryOwner, $freshFence, AttemptOutcome::VerifiedNoOrderOrPayment, true );

	$expiryOwner = random_bytes( 32 );
	$beforeIssue = $db->row( 'SELECT UNIX_TIMESTAMP() AS ts' );
	$expiring = $store->issue( $expiryOwner, $epoch, 'classic', $revision, $cart, $material, $shopper );
	$afterIssue = $db->row( 'SELECT UNIX_TIMESTAMP() AS ts' );
	$expiry = $db->row( "SELECT expires_at FROM {$quoteTable} WHERE quote_digest=?", [ $expiring->digest() ] );
	$check( (int) $expiry['expires_at'] >= (int) $beforeIssue['ts'] + 900
		&& (int) $expiry['expires_at'] <= (int) $afterIssue['ts'] + 900, 'Unexpected native quote lifetime.' );
	$check( 1 === $db->execute( "UPDATE {$quoteTable} SET expires_at=UNIX_TIMESTAMP()-1 WHERE quote_digest=? AND owner_digest=? AND state='presented' AND fence IS NULL",
		[ $expiring->digest(), $expiryOwner ] ), 'Could not age the owned unclaimed fixture.' );
	$check( ! $store->reuse( $expiring, $expiryOwner, $epoch, 'classic', $revision, $cart, $material, $shopper ), 'An expired quote was reusable.' );
	$deny( static fn () => $store->claim( $expiring, $expiryOwner, $epoch, 'classic', $revision, $cart, $material, $shopper ), $authorityDenial );
	$oldEpochQuote = $store->issue( $expiryOwner, $epoch, 'classic', $revision, $cart, $material, $shopper );
	$check( null === $db->row( "SELECT 1 FROM {$quoteTable} WHERE quote_digest=?", [ $expiring->digest() ] ), 'Expired unclaimed fixture was not cleaned up.' );

	wp_set_current_user( $admin->ID );
	$rotated = $settings->rotateEpoch( $admin->ID, $settings->get( $admin->ID )['revision'] );
	$check( $rotated['epoch'] !== bin2hex( $epoch ) && !$rotated['enabled_requested'] && $rotated['review_required'], 'Epoch rotation did not invalidate checkout authority.' );
	$change( [ 'acknowledge_binding' => [ 'currency' => 'USD', 'decimals' => 2 ] ] );
	$change( [ 'enabled' => true ] );
	wp_set_current_user( $shopperId );
	$rebased = ( new Shopper() )->read( true );
	$newEpoch = hex2bin( $rebased['epoch'] );
	$check( ! $store->reuse( $oldEpochQuote, $expiryOwner, $newEpoch, 'classic', $rebased['revision'], $cart, $material, $rebased ), 'An old-epoch quote was reusable.' );
	$deny( static fn () => $store->claim( $oldEpochQuote, $expiryOwner, $newEpoch, 'classic', $rebased['revision'], $cart, $material, $rebased ), $authorityDenial );
	$check( $row === $db->row( "SELECT state, order_id, claim_revision FROM {$quoteTable} WHERE quote_digest=?", [ $classic->digest() ] ), 'Payment marker changed across restore epoch.' );
} finally {
	wp_set_current_user( $admin->ID );
	$change( [ 'enabled' => false ] );
	$assign( 'none' );
	( new Schema( $db, $tables ) )->install( 'USD', 2 );
	$check( $prior === $db->row( "SELECT * FROM {$quoteTable} WHERE order_id=999999" ), 'The prior unresolved attempt changed.' );
	$check( $priorOwner === $db->row( "SELECT * FROM {$ownerTable} WHERE owner_digest=?", [ $prior['owner_digest'] ] ), 'The prior unresolved owner changed.' );
	$final = $settings->get( $admin->ID );
	$check( ! $final['enabled_requested'] && $final['review_required'], 'Offline scope did not return to disabled with review.' );
	$db->close();
}

echo wp_json_encode( [
	'schema' => DB_NAME,
	'checkout_draft' => $orderId,
	'five_quote_limit' => true,
	'read_only_exact_quote_reuse' => true,
	'material_cart_and_channel_denial' => true,
	'pinned_binding_denial' => true,
	'pending_membership_denial' => true,
	'changed_membership_denial' => true,
	'duplicate_and_cross_channel_claim_denial' => true,
	'wrong_fence_denial' => true,
	'payment_marker_cas' => true,
	'guarded_pre_order_release' => true,
	'native_900_second_expiry_and_cleanup' => true,
	'old_epoch_quote_denial' => true,
	'prior_unresolved_preserved' => true,
	'final_disabled_review' => true,
] ), PHP_EOL;
