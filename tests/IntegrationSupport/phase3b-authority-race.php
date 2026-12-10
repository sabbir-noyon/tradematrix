<?php
/**
 * Exercise a real cart against a concurrent, authorized decision change.
 *
 * Run through phase3b-authority-race-run.ps1 on an isolated enabled preview.
 *
 * @package TradeMatrix
 */

use SabbirTechLabs\TradeMatrix\Application\Cart\Shopper;
use SabbirTechLabs\TradeMatrix\Application\Rules\RuleService;
use SabbirTechLabs\TradeMatrix\Application\Rules\SettingsService;
use SabbirTechLabs\TradeMatrix\Application\Security\Authorization;
use SabbirTechLabs\TradeMatrix\Application\Security\GroupService;
use SabbirTechLabs\TradeMatrix\Infrastructure\Cart\CartPricing;

$laneUrls = [
	'tmx_current' => 'http://127.0.0.1:18781',
	'tmx_minimum' => 'http://127.0.0.1:18782',
];
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || getenv( 'TRADEMATRIX_INTEGRATION' ) !== '1'
	|| ! CartPricing::previewEnabled() || ( $laneUrls[ DB_NAME ] ?? null ) !== home_url()
	|| ! has_filter( 'pre_wp_mail' ) || ! has_filter( 'pre_http_request' ) ) {
	throw new RuntimeException( 'Use a guarded TradeMatrix integration lane.' );
}

class TradeMatrix_Authority_Race_Session extends WC_Session_Handler {
	public function init() {
		$this->_customer_id = (string) get_current_user_id();
	}
	public function save_data( $old_session_key = '' ) {}
	public function destroy_session() {}
	public function set_customer_session_cookie( $set ) {}
}

$check = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};

[ $action, $case, $group, $evidence ] = array_pad( $args, 4, '' );
$evidence = realpath( $evidence );
$runtime = realpath( dirname( ABSPATH, 2 ) );
$check( in_array( $action, [ 'worker', 'mutate', 'restore', 'prepare-binding', 'retire-binding' ], true )
	&& in_array( $case, [ 'rule', 'membership', 'binding' ], true )
	&& in_array( $group, [ 'standard', 'vip' ], true )
	&& is_string( $evidence ) && is_string( $runtime )
	&& dirname( $evidence ) === $runtime . DIRECTORY_SEPARATOR . 'evidence'
	&& preg_match( '/\Aphase-03b-authority-race-(current|minimum)-[0-9a-f]{8}\z/', basename( $evidence ) ) === 1,
	'Invalid race action or evidence directory.' );

$write = static function ( string $name, array $record ) use ( $evidence, $check ): void {
	$file = $evidence . DIRECTORY_SEPARATOR . $name . '.json';
	$check( ! file_exists( $file ), 'Refusing to replace a race marker.' );
	$bytes = wp_json_encode( $record );
	$check( is_string( $bytes ) && file_put_contents( $file . '.tmp', $bytes ) === strlen( $bytes )
		&& rename( $file . '.tmp', $file ), 'Could not publish the race marker.' );
};
$read = static function ( string $name ) use ( $evidence ): array {
	$file = $evidence . DIRECTORY_SEPARATOR . $name . '.json';
	return json_decode( file_get_contents( $file ), true, 32, JSON_THROW_ON_ERROR );
};

$fixture = get_option( 'tmx_phase3b_test_fixture_v1', [] );
$actor = get_user_by( 'login', 'lane_admin' );
$shopperId = $fixture['users'][ $group ] ?? 0;
$shopper = get_userdata( $shopperId );
$check( $actor instanceof WP_User && $shopper instanceof WP_User && $shopper->ID !== $actor->ID
	&& preg_match( '/\Aphase3b_' . $group . '_[0-9a-f]{8}\z/', $shopper->user_login ) === 1
	&& count( $fixture['rules'] ?? [] ) === 3, 'The prepared synthetic shopper and rules are required.' );

global $wpdb;
$process = [
	'pid' => getmypid(),
	'db_connection' => (string) $wpdb->get_var( 'SELECT CONNECTION_ID()' ),
];
$check( $process['pid'] > 0 && ctype_digit( $process['db_connection'] ), 'Could not establish the process and database identities.' );

$expectedPrice = 'binding' === $case || 'standard' === $group ? '9.00' : '6.00';
$expectedVariation = 'binding' === $case ? '18.00' : '15.00';
if ( in_array( $action, [ 'prepare-binding', 'retire-binding' ], true ) ) {
	$check( 'binding' === $case, 'This fixture is isolated to the binding case.' );
	$settings = new SettingsService( Authorization::settings(...) );
	$groups = new GroupService();
	$rules = new RuleService( Authorization::rules(...) );
	$view = $settings->get( $actor->ID );
	$subject = $groups->get( $actor->ID, $shopperId );
	$usd2 = [ 'currency' => 'USD', 'decimals' => 2 ];
	$check( ! $view['observation_pending'] && $usd2 === $view['current_binding'] && ! $subject['pending'],
		'Reconcile the binding or membership before preparing or retiring a fixture.' );
	if ( 'prepare-binding' === $action ) {
		$check( ! $view['enabled_requested'] && [] === $rules->snapshot()['rules'] && 'none' === $subject['group'],
			'Expected an idle lane and a retired synthetic shopper.' );
		$label = 'Binding authority race ' . basename( $evidence );
		$write( 'fixture-intent', [ 'label' => $label, 'shopper_id' => $shopperId ] );
		if ( $view['review_required'] ) {
			$settings->update( $actor->ID, $view['epoch'], wp_generate_uuid4(), $view['revision'], [ 'acknowledge_binding' => $usd2 ] );
		}
		$groups->assign( $actor->ID, $shopperId, $subject['epoch'], wp_generate_uuid4(), $subject['token'], $group );
		$rule = $rules->create( $actor->ID, $view['epoch'], wp_generate_uuid4(), [
			'label' => $label, 'status' => 'active', 'priority' => 32767, 'groups' => [ $group ],
			'target' => [ 'type' => 'product', 'ids' => [ (string) wc_get_product_id_by_sku( 'p0b-simple' ) ] ],
			'mode' => 'flat', 'allow_zero' => false,
			'tiers' => [ [ 'min_qty' => 1, 'kind' => 'percent', 'value' => '25' ] ],
		] );
		$write( 'fixture-owned', [ 'id' => $rule['id'], 'version' => $rule['version'], 'label' => $label, 'subject_revision' => $groups->get( $actor->ID, $shopperId )['revision'] ] );
		$current = $settings->get( $actor->ID );
		$settings->update( $actor->ID, $current['epoch'], wp_generate_uuid4(), $current['revision'], [ 'enabled' => true ] );
		return;
	}
	$owned = $read( 'fixture-owned' );
	$rule = $rules->get( $actor->ID, $owned['id'] )['rule'];
	$check( $rule['body']['label'] === $owned['label'] && 'active' === $rule['body']['status']
		&& $rule['version'] === $owned['version'] && $group === $subject['group']
		&& $owned['subject_revision'] === $subject['revision'], 'Inspect changed fixture ownership before retiring.' );
	if ( $view['enabled_requested'] ) {
		$settings->update( $actor->ID, $view['epoch'], wp_generate_uuid4(), $view['revision'], [ 'enabled' => false ] );
	}
	$rules->archive( $actor->ID, $view['epoch'], wp_generate_uuid4(), $owned['id'], $owned['version'] );
	$groups->assign( $actor->ID, $shopperId, $subject['epoch'], wp_generate_uuid4(), $subject['token'], 'none' );
	$write( 'fixture-retired', [ 'archived_rule' => $owned['id'], 'membership' => 'none' ] );
	return;
}
if ( 'worker' === $action ) {
	wp_set_current_user( $shopperId );
	add_filter( 'woocommerce_session_handler', static fn () => TradeMatrix_Authority_Race_Session::class );
	add_filter( 'woocommerce_persistent_cart_enabled', '__return_false' );
	wc_load_cart();
	$parent = (int) wc_get_product_id_by_sku( 'p0b-variable' );
	$simple = (int) wc_get_product_id_by_sku( 'p0b-simple' );
	$variation = (int) wc_get_product_id_by_sku( 'p0b-blue' );
	$plainKey = WC()->cart->add_to_cart( $simple, 3 );
	$variationKey = WC()->cart->add_to_cart( $parent, 1, $variation, [ 'attribute_color' => 'Blue' ] );
	$check( is_string( $plainKey ) && is_string( $variationKey ), 'Could not load the native cart lines.' );
	WC()->cart->calculate_totals();

	$prices = static fn (): array => [
		wc_format_decimal( WC()->cart->get_cart_item( $plainKey )['data']->get_price( 'edit' ), 2 ),
		wc_format_decimal( WC()->cart->get_cart_item( $variationKey )['data']->get_price( 'edit' ), 2 ),
	];
	$authority = ( new Shopper() )->read( true );
	$check( $group === $authority['group'] && [ $expectedPrice, $expectedVariation ] === $prices(), 'The initial wholesale cart was not established.' );

	$reads = 0;
	$resumed = false;
	$barrier = static function ( string $currency ) use ( &$reads, &$resumed, $process, $authority, $prices, $expectedPrice, $expectedVariation, $write, $read, $evidence, $check ): string {
		$stack = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 12 );
		foreach ( $stack as $frame ) {
			if ( Shopper::class === ( $frame['class'] ?? null ) && 'read' === $frame['function'] ) {
				++$reads;
				break;
			}
		}
		if ( 2 !== $reads || $resumed ) {
			return $currency;
		}
		$check( 'USD' === $currency && [ $expectedPrice, $expectedVariation ] === $prices(), 'The final-authority barrier did not retain the previously priced cart.' );
		$write( 'ready', $process + [ 'pricing_revision' => $authority['revision'], 'subject_revision' => $authority['subject'] ] );
		$deadline = microtime( true ) + 20;
		do {
			clearstatcache();
			if ( is_file( $evidence . DIRECTORY_SEPARATOR . 'release.json' ) ) {
				$changed = $read( 'mutated' );
				$check( $changed['pid'] !== $process['pid'] && $changed['db_connection'] !== $process['db_connection'],
					'The authority change did not use an independent process and connection.' );
				$resumed = true;
				return $currency;
			}
			usleep( 25000 );
		} while ( microtime( true ) < $deadline );
		throw new RuntimeException( 'The independent mutation did not complete at the barrier.' );
	};
	add_filter( 'woocommerce_currency', $barrier, 20 );
	try {
		WC()->cart->calculate_totals();
	} finally {
		remove_filter( 'woocommerce_currency', $barrier, 20 );
	}

	$checkoutHeld = false;
	try {
		// Exercise the registered Classic guard without starting an order or payment.
		do_action( 'woocommerce_after_checkout_validation', [], new WP_Error() );
	} catch ( RuntimeException $error ) {
		$checkoutHeld = str_contains( $error->getMessage(), 'Checkout is temporarily unavailable' );
	}
	$check( $resumed && [ '12.00', '18.00' ] === $prices()
		&& '54.00' === wc_format_decimal( WC()->cart->get_total( 'edit' ), 2 )
		&& $checkoutHeld && 2 === count( WC()->cart->get_cart_contents() ),
		'A changed authority must reinstate both native prices and retain the checkout restriction.' );
	$write( 'worker-result', $process + [ 'shopper_reads' => $reads, 'line_prices' => $prices(), 'total' => '54.00', 'checkout_held' => $checkoutHeld ] );
	return;
}

$ready = $read( 'ready' );
$rules = new RuleService( Authorization::rules(...) );
$groups = new GroupService();
$settings = new SettingsService( Authorization::settings(...) );
$view = $settings->get( $actor->ID );
if ( 'binding' === $case ) {
	$usd2 = [ 'currency' => 'USD', 'decimals' => 2 ];
	$usd3 = [ 'currency' => 'USD', 'decimals' => 3 ];
	$held = static fn ( array $state ): bool => ! $state['enabled'] && ! $state['enabled_requested']
		&& $state['review_required'] && ! $state['observation_pending'];
	if ( 'mutate' === $action ) {
		$check( $view['enabled'] && ! $view['review_required'] && ! $view['observation_pending']
			&& $usd2 === $view['current_binding'] && $view['revision'] === $ready['pricing_revision']
			&& $ready['pid'] !== $process['pid'] && $ready['db_connection'] !== $process['db_connection'],
			'Expected the independently verified enabled USD/2 fixture.' );
		$write( 'mutation-intent', $process + [ 'case' => $case, 'version' => $view['revision'] ] );
		wp_set_current_user( $actor->ID );
		$check( update_option( 'woocommerce_price_num_decimals', 3 ), 'Could not persist the native precision transition.' );
		$next = $settings->get( $actor->ID );
		$check( $held( $next ) && $usd2 === $next['binding'] && $usd3 === $next['current_binding']
			&& (int) $next['revision'] === (int) $view['revision'] + 2, 'The observer did not durably disarm changed pricing.' );
		$write( 'mutated', $process + [ 'case' => $case, 'version' => $next['revision'] ] );
		return;
	}
	$changed = $read( 'mutated' );
	$check( $case === $changed['case'] && $view['revision'] === $changed['version'] && $held( $view )
		&& $usd2 === $view['binding'] && $usd3 === $view['current_binding'], 'Inspect the intervening binding state before restoring.' );
	wp_set_current_user( $actor->ID );
	$check( update_option( 'woocommerce_price_num_decimals', 2 ), 'Could not restore native fixture precision.' );
	$next = $settings->get( $actor->ID );
	$check( $held( $next ) && $usd2 === $next['binding'] && $usd2 === $next['current_binding']
		&& (int) $next['revision'] === (int) $view['revision'] + 2, 'The restoration did not retain durable review and disabled pricing.' );
	$write( 'restored', $process + [ 'case' => $case, 'fixture_restored' => true, 'revision' => $next['revision'], 'review_required' => true ] );
	return;
}
$check( $view['enabled'] && ! $view['review_required'] && ! $view['observation_pending']
	&& [ 'currency' => 'USD', 'decimals' => 2 ] === $view['current_binding'],
	'Expected the enabled, reviewed USD/2 preview.' );

if ( 'rule' === $case ) {
	$id = $fixture['rules'][ 'standard' === $group ? 0 : 1 ];
	$rule = $rules->get( $actor->ID, $id )['rule'];
	$revision = $view['revision'];
	$version = $rule['version'];
	$check( 'Cart integration ' . $group . '-simple' === $rule['body']['label'], 'Refusing to change a non-fixture rule.' );
} else {
	$subject = $groups->get( $actor->ID, $shopperId );
	$revision = $subject['revision'];
	$version = $revision;
	$check( ! $subject['pending'], 'The synthetic shopper already has a pending membership operation.' );
}

if ( 'mutate' === $action ) {
	$expectedRevision = 'rule' === $case ? $ready['pricing_revision'] : $ready['subject_revision'];
	$initialState = 'rule' === $case ? $rule['body']['status'] : $subject['group'];
	$check( $revision === $expectedRevision && $initialState === ( 'rule' === $case ? 'active' : $group )
		&& $ready['pid'] !== $process['pid'] && $ready['db_connection'] !== $process['db_connection'],
		'The independent writer did not observe the expected fixture state.' );
	$requestId = wp_generate_uuid4();
	$write( 'mutation-intent', $process + [ 'case' => $case, 'request_id' => $requestId, 'version' => $version ] );
	if ( 'rule' === $case ) {
		$rules->disable( $actor->ID, $view['epoch'], $requestId, $id, $version );
		$expected = $rules->get( $actor->ID, $id )['rule'];
		$check( 'disabled' === $expected['body']['status'], 'The authorized rule disable did not take effect.' );
		$changedVersion = $expected['version'];
	} else {
		$groups->assign( $actor->ID, $shopperId, $subject['epoch'], $requestId, $subject['token'], 'none' );
		$expected = $groups->get( $actor->ID, $shopperId );
		$check( ! $expected['pending'] && 'none' === $expected['group'], 'The authorized membership revocation did not settle.' );
		$changedVersion = $expected['revision'];
	}
	$write( 'mutated', $process + [ 'case' => $case, 'version' => $changedVersion ] );
	return;
}

$changed = $read( 'mutated' );
$check( $changed['case'] === $case && $changed['version'] === $version,
	'The fixture version differs from the completed race operation. Inspect before restoring.' );
if ( 'rule' === $case ) {
	$check( 'disabled' === $rule['body']['status'], 'The fixture rule no longer has the expected race status.' );
	$rules->enable( $actor->ID, $view['epoch'], wp_generate_uuid4(), $id, $version );
	$restored = $rules->get( $actor->ID, $id )['rule'];
	$check( 'active' === $restored['body']['status'] && $version !== $restored['version'], 'The fixture rule was not restored.' );
} else {
	$check( 'none' === $subject['group'], 'The shopper no longer has the expected revoked membership.' );
	$groups->assign( $actor->ID, $shopperId, $subject['epoch'], wp_generate_uuid4(), $subject['token'], $group );
	$restored = $groups->get( $actor->ID, $shopperId );
	$check( ! $restored['pending'] && $group === $restored['group'] && $version !== $restored['revision'], 'The shopper membership was not restored.' );
}
$write( 'restored', $process + [ 'case' => $case, 'fixture_restored' => true ] );
