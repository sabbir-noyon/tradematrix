<?php
/**
 * End-to-end administration and activation checks for a synthetic WooCommerce site.
 *
 * @package TradeMatrix
 */

require_once __DIR__ . '/Support.php';

use SabbirTechLabs\TradeMatrix\Application\Security\Authorization;
use SabbirTechLabs\TradeMatrix\Application\Security\Roles;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Connection;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Schema;
use SabbirTechLabs\TradeMatrix\Infrastructure\Database\Tables;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\actor;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\check;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\nativePrices;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\readEvidence;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\receiptCount;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\request;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\requireTestSite;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\sampleRule;
use function SabbirTechLabs\TradeMatrix\Tests\Integration\writeEvidence;

requireTestSite();
$action    = $args[0] ?? '';
$directory = $args[1] ?? '';
check( in_array( $action, [ 'exercise', 'verify-reactivation' ], true ), 'Specify a supported foundation test action.' );
$admin    = actor( 'lane_admin', 'administrator' );
$manager  = actor( 'phase0b_shop_manager', 'shop_manager' );
$customer = actor( 'phase0b_customer', 'customer' );
$db       = Connection::open();
try {
	( new Schema( $db, Tables::forSite() ) )->assertReady();
} finally {
	$db->close();
}
$settings = request( $admin->ID, 'GET', '/settings', 200 )->get_data();
check( $settings['binding'] === [ 'currency' => 'USD', 'decimals' => 2 ], 'Unexpected synthetic currency binding.' );
check( $settings['enabled'] === false && $settings['enabled_requested'] === false, 'Pricing configuration did not start disabled.' );
check( ( new Roles() )->ready(), 'Managed roles are not ready.' );
check( ! Authorization::rules( $manager->ID ) && ! Authorization::settings( $manager->ID ) && ! Authorization::groups( $manager->ID ), 'Shop manager has unauthorized default capabilities.' );
check( Authorization::managesCustomer( $admin->ID, $customer->ID ) && ! Authorization::managesCustomer( $admin->ID, $admin->ID ), 'Native customer object authorization differs from the fixture.' );
$baseline = nativePrices();

if ( 'verify-reactivation' === $action ) {
	$prior = readEvidence( $directory, 'foundation-before-reactivation.json' );
	$rule  = request( $admin->ID, 'GET', '/rules/' . $prior['rule']['id'], 200 )->get_data();
	$clone = request( $admin->ID, 'GET', '/rules/' . $prior['clone']['id'], 200 )->get_data();
	$expected = $prior['settings'];
	$expected['revision'] = (string) ( (int) $expected['revision'] + 1 );
	$expected['review_required'] = true;
	check( $settings === $expected, 'Reactivation did not disarm pricing for unobserved offline changes, or changed unrelated settings.' );
	check( $rule['rule'] === $prior['rule'] && $clone['rule'] === $prior['clone'], 'Activation changed or lost stored rule aggregates.' );
	$replay = request( $admin->ID, 'POST', '/rules', 200, $prior['create_request'] )->get_data();
	check( $replay['replayed'] && $replay['id'] === $prior['rule']['id'] && $replay['version'] === '1', 'Replay in a separate process did not return the original receipt.' );
	check( 1 === receiptCount( $prior['create_request']['request_id'] ) && $baseline === $prior['baseline'], 'Receipt or native price changed after activation.' );
	request( $admin->ID, 'PATCH', '/settings', 200, [
		'epoch' => $settings['epoch'], 'request_id' => wp_generate_uuid4(), 'expected_revision' => $settings['revision'],
		'settings' => [ 'acknowledge_binding' => $settings['current_binding'] ],
	] );
	$acknowledged = request( $admin->ID, 'GET', '/settings', 200 )->get_data();
	$expected['review_required'] = false;
	$expected['revision'] = (string) ( (int) $expected['revision'] + 1 );
	check( $acknowledged === $expected, 'Acknowledgement changed unrelated settings or did not keep pricing disabled.' );
	writeEvidence( $directory, 'foundation-after-reactivation.json', [ 'schema_ready' => true, 'binding_review_latched' => true, 'acknowledged_disabled' => true, 'same_rules' => true, 'replay_after_reactivation' => true, 'native_prices' => $baseline ] );
	echo "Repeat activation latched binding review and retained rules, receipts, roles and native prices. Explicit acknowledgement kept pricing disabled.\n";
	return;
}

$epoch = $settings['epoch'];
$label = 'Integration ' . wp_generate_uuid4();
$body  = sampleRule( $label );
$input = [ 'epoch' => $epoch, 'request_id' => wp_generate_uuid4(), 'rule' => $body ];
request( 0, 'GET', '/rules', 401 );
request( 0, 'POST', '/rules', 401, $input );
request( $customer->ID, 'GET', '/rules', 403 );
request( $manager->ID, 'GET', '/rules', 403 );
request( $manager->ID, 'GET', '/settings', 403 );
$grant = static function ( array $capabilities, array $requested, array $context, WP_User $user ) use ( $manager ): array {
	if ( $user->ID === $manager->ID ) {
		$capabilities[ Roles::RULES ] = true;
	}
	return $capabilities;
};
// The grant is scoped to this synthetic request process.
add_filter( 'user_has_cap', $grant, 10, 4 );
try {
	request( $manager->ID, 'GET', '/rules', 200 );
	request( $manager->ID, 'GET', '/settings', 403 );
} finally {
	remove_filter( 'user_has_cap', $grant, 10 );
}
request( $admin->ID, 'GET', '/rules', 400, null, [ 'per_page' => '101' ] );

$invalid = $input;
$invalid['rule']['tiers'][0]['value'] = 12.5;
request( $admin->ID, 'POST', '/rules', 400, $invalid );
$invalid = $input;
$invalid['rule']['target']['ids'] = [ (string) PHP_INT_MAX ];
request( $admin->ID, 'POST', '/rules', 400, $invalid );
$invalid = $input;
$invalid['rule']['currency'] = 'CHF';
request( $admin->ID, 'POST', '/rules', 400, $invalid );
check( 0 === receiptCount( $input['request_id'] ), 'Rejected request created a mutation receipt.' );

$response = request( $admin->ID, 'POST', '/rules', 200, $input );
$created  = $response->get_data();
check( 'private, no-store' === $response->get_headers()['Cache-Control'], 'Rule response cache policy was not private.' );
check( ! $created['replayed'] && $created['version'] === '1' && (int) $created['revision'] === (int) $settings['revision'] + 1, 'Create did not advance exactly one revision.' );
check( $created['rule']['body'] === $body && $created['rule']['binding'] === $settings['binding'], 'Rule aggregate or fixed-money binding did not round-trip.' );
$rulePath = '/rules/' . $created['id'];
$read     = request( $admin->ID, 'GET', $rulePath, 200 )->get_data();
check( $read['rule'] === $created['rule'], 'Read did not return the stored aggregate.' );
$list = request( $admin->ID, 'GET', '/rules', 200, null, [ 'search' => $label ] )->get_data();
check( $list['total'] === '1' && $list['rules'][0]['id'] === $created['id'], 'Filtered list did not return the expected rule.' );

$canonicalReplay = $input;
$canonicalReplay['rule']['groups'] = array_reverse( $body['groups'] );
$canonicalReplay['rule']['target']['ids'] = array_reverse( $body['target']['ids'] );
$canonicalReplay['rule']['tiers'] = array_reverse( $body['tiers'] );
$replay = request( $admin->ID, 'POST', '/rules', 200, $canonicalReplay )->get_data();
check( $replay['replayed'] && $replay['id'] === $created['id'] && $replay['revision'] === $created['revision'], 'Canonical replay did not return the original reference.' );
request( $manager->ID, 'POST', '/rules', 403, $input );
$conflict = $input;
$conflict['rule']['label'] .= ' conflict';
request( $admin->ID, 'POST', '/rules', 409, $conflict );

$body['label'] .= ' updated';
$body['groups'] = [ 'vip' ];
$body['target']['ids'] = array_slice( $body['target']['ids'], 1 );
$body['tiers'][1]['value'] = '4.00';
$update = [ 'epoch' => $epoch, 'request_id' => wp_generate_uuid4(), 'expected_version' => '1', 'rule' => $body ];
$changed = request( $admin->ID, 'PATCH', $rulePath, 200, $update )->get_data();
check( $changed['version'] === '2' && $changed['rule']['body'] === $body, 'Update did not replace the complete aggregate.' );
$stale = $update;
$stale['request_id'] = wp_generate_uuid4();
request( $admin->ID, 'PATCH', $rulePath, 409, $stale );
check( 0 === receiptCount( $stale['request_id'] ), 'Stale update created a mutation receipt.' );

$cloneRequest = [ 'epoch' => $epoch, 'request_id' => wp_generate_uuid4(), 'expected_version' => '2', 'label' => $label . ' clone' ];
$clone = request( $admin->ID, 'POST', $rulePath . '/clone', 200, $cloneRequest )->get_data();
check( $clone['id'] !== $created['id'] && $clone['rule']['body']['status'] === 'draft', 'Clone did not create a new draft.' );

$result = $changed;
foreach ( [ 'enable' => 'active', 'disable' => 'disabled', 'archive' => 'archived' ] as $operation => $status ) {
	$payload = [ 'epoch' => $epoch, 'request_id' => wp_generate_uuid4(), 'expected_version' => $result['version'] ];
	$next = request( $admin->ID, 'POST', $rulePath . '/' . $operation, 200, $payload )->get_data();
	check( $next['rule']['body']['status'] === $status && (int) $next['version'] === (int) $result['version'] + 1, 'Rule state transition failed.' );
	if ( 'active' === $status ) {
		$view = request( $admin->ID, 'GET', '/settings', 200 )->get_data();
		$enable = [ 'epoch' => $epoch, 'request_id' => wp_generate_uuid4(), 'expected_revision' => $view['revision'], 'settings' => [ 'enabled' => true ] ];
		$enabled = request( $admin->ID, 'PATCH', '/settings', 200, $enable )->get_data()['settings'];
		try {
			check( $enabled['enabled'] && nativePrices() === $baseline, 'Enabling configuration changed a native WooCommerce price.' );
		} finally {
			$disable = [ 'epoch' => $epoch, 'request_id' => wp_generate_uuid4(), 'expected_revision' => $enabled['revision'], 'settings' => [ 'enabled' => false ] ];
			request( $admin->ID, 'PATCH', '/settings', 200, $disable );
		}
	}
	$result = $next;
}
$attempt = [ 'epoch' => $epoch, 'request_id' => wp_generate_uuid4(), 'expected_version' => $result['version'] ];
request( $admin->ID, 'POST', $rulePath . '/enable', 409, $attempt );
$clonePath = '/rules/' . $clone['id'];
$clone = request( $admin->ID, 'POST', $clonePath . '/archive', 200, array_replace( $attempt, [ 'request_id' => wp_generate_uuid4(), 'expected_version' => '1' ] ) )->get_data();
check( 1 === receiptCount( $input['request_id'] ) && $baseline === nativePrices(), 'Receipt or native price changed unexpectedly.' );

writeEvidence(
	$directory,
	'foundation-before-reactivation.json',
	[
		'settings' => request( $admin->ID, 'GET', '/settings', 200 )->get_data(),
		'rule' => $result['rule'],
		'clone' => $clone['rule'],
		'create_request' => $input,
		'baseline' => $baseline,
	]
);
echo "REST permission, canonical input, rule CRUD, replay, stale versions and unchanged native prices verified.\n";
