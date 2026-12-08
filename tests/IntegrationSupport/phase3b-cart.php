<?php

use SabbirTechLabs\TradeMatrix\Application\Rules\RuleService;
use SabbirTechLabs\TradeMatrix\Application\Rules\SettingsService;
use SabbirTechLabs\TradeMatrix\Application\Security\Authorization;
use SabbirTechLabs\TradeMatrix\Application\Security\GroupService;
use SabbirTechLabs\TradeMatrix\Infrastructure\Cart\CartPricing;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || getenv( 'TRADEMATRIX_INTEGRATION' ) !== '1' || ! CartPricing::previewEnabled()
	|| ! in_array( DB_NAME, [ 'tmx_current', 'tmx_minimum' ], true )
	|| ! in_array( home_url(), [ 'http://127.0.0.1:18781', 'http://127.0.0.1:18782' ], true ) ) {
	throw new RuntimeException( 'Use an explicitly enabled isolated preview lane.' );
}
$mode = $args[0] ?? '';
$actor = get_user_by( 'login', 'lane_admin' )->ID;
$rules = new RuleService( Authorization::rules(...) );
$settings = new SettingsService( Authorization::settings(...) );
$groups = new GroupService();
$option = 'tmx_phase3b_test_fixture_v1';
$fixture = get_option( $option, [] );
$simple = (int) wc_get_product_id_by_sku( 'p0b-simple' );
$blue = (int) wc_get_product_id_by_sku( 'p0b-blue' );
$parent = wc_get_product( $blue )->get_parent_id();
$assert = static function ( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
};
$change = static function ( array $input ) use ( $settings, $actor ): array {
	$state = $settings->get( $actor );
	return $settings->update( $actor, $state['epoch'], wp_generate_uuid4(), $state['revision'], $input );
};
$assign = static function ( int $user, string $group ) use ( $groups, $actor ): void {
	$subject = $groups->get( $actor, $user );
	$groups->assign( $actor, $user, $subject['epoch'], wp_generate_uuid4(), $subject['token'], $group );
};

if ( in_array( $mode, [ 'seed', 'resume-seed' ], true ) ) {
	$directory = realpath( $args[1] ?? '' );
	$runtime = realpath( dirname( ABSPATH, 2 ) );
	$assert( $directory && $runtime && dirname( $directory ) === $runtime . DIRECTORY_SEPARATOR . 'evidence'
		&& str_starts_with( basename( $directory ), 'phase-03b-cart-' ), 'Evidence directory must be owned.' );
	$activeIds = array_column( $rules->snapshot()['rules'], 'id' );
	$state = $settings->get( $actor );
	$assert( ! $state['enabled_requested'] && ! $state['observation_pending']
		&& [ 'currency' => 'USD', 'decimals' => 2 ] === $state['current_binding'], 'Unexpected entry configuration.' );
	if ( 'seed' === $mode ) {
		$assert( [] === $fixture && [] === $activeIds && ! file_exists( $directory . '/shopper.local.json' ), 'Unexpected fixture or active rules.' );
		$fixture = [ 'users' => [], 'rules' => [] ];
		$secrets = [];
		foreach ( [ 'retail', 'standard', 'vip' ] as $group ) {
			$login = 'phase3b_' . $group . '_' . bin2hex( random_bytes( 4 ) );
			$password = bin2hex( random_bytes( 24 ) );
			$id = wp_insert_user( [ 'user_login' => $login, 'user_pass' => $password, 'user_email' => $login . '@example.test', 'role' => 'customer' ] );
			$assert( is_int( $id ), 'Synthetic shopper creation failed.' );
			$fixture['users'][ $group ] = $id;
			update_option( $option, $fixture, false );
			$secrets[ $group ] = [ 'login' => $login, 'password' => $password ];
			if ( 'retail' !== $group ) {
				$assign( $id, $group );
			}
		}
		$assert( false !== file_put_contents( $directory . '/shopper.local.json', wp_json_encode( $secrets ) ), 'Could not record synthetic browser credentials.' );
	} else {
		$assert( isset( $fixture['users'], $fixture['rules'] ) && 3 === count( $fixture['users'] )
			&& $activeIds === $fixture['rules'] && is_file( $directory . '/shopper.local.json' ), 'Interrupted fixture differs from the recorded state.' );
	}
	if ( $state['review_required'] ) {
		$change( [ 'acknowledge_binding' => $state['current_binding'] ] );
	}
	foreach ( [
		[ 'standard-simple', [ 'standard' ], 'product', $simple, 'tiered', [ [ 1, 'percent', '10' ], [ 3, 'percent', '25' ] ] ],
		[ 'vip-simple', [ 'vip' ], 'product', $simple, 'flat', [ [ 1, 'amount_off', '6.00' ] ] ],
		[ 'blue-only', 'all', 'product', $blue, 'flat', [ [ 1, 'fixed_price', '15.00' ] ] ],
	] as $index => [ $label, $ruleGroups, $target, $id, $ruleMode, $tiers ] ) {
		if ( isset( $fixture['rules'][ $index ] ) ) {
			$stored = $rules->get( $actor, $fixture['rules'][ $index ] )['rule'];
			$assert( 'Cart integration ' . $label === $stored['body']['label'], 'Interrupted rule does not match its intended fixture.' );
			continue;
		}
		$current = $settings->get( $actor );
		$rule = $rules->create( $actor, $current['epoch'], wp_generate_uuid4(), [
			'label' => 'Cart integration ' . $label, 'status' => 'active', 'priority' => 32767,
			'groups' => $ruleGroups, 'target' => [ 'type' => $target, 'ids' => [ (string) $id ] ],
			'mode' => $ruleMode, 'allow_zero' => false,
			'tiers' => array_map( static fn ( $tier ) => [ 'min_qty' => $tier[0], 'kind' => $tier[1], 'value' => $tier[2] ], $tiers ),
		] );
		$fixture['rules'][] = $rule['id'];
		update_option( $option, $fixture, false );
	}
	$change( [ 'enabled' => true ] );
	echo wp_json_encode( [ 'simple' => $simple, 'parent' => $parent, 'blue' => $blue ] ), PHP_EOL;
	return;
}
$assert( isset( $fixture['users']['standard'], $fixture['users']['vip'], $fixture['users']['retail'], $fixture['rules'] ), 'Missing owned cart fixture.' );

if ( 'probe' === $mode ) {
	foreach ( [ 'retail' => '12.00', 'standard' => '10.80', 'vip' => '6.00' ] as $group => $expected ) {
		wp_set_current_user( $fixture['users'][ $group ] );
		WC()->session = null;
		WC()->initialize_session();
		WC()->customer = new WC_Customer( get_current_user_id() );
		WC()->cart = new WC_Cart();
		$one = WC()->cart->add_to_cart( $simple, 1, 0, [], [ 'tmx_test_line' => 'one' ] );
		$assert( is_string( $one ), 'Cannot prepare simple cart.' );
		WC()->cart->calculate_totals();
		$assert( number_format( (float) WC()->cart->get_cart()[ $one ]['data']->get_price( 'edit' ), 2, '.', '' ) === $expected, 'Wrong single-line price for ' . $group );
		$split = WC()->cart->add_to_cart( $simple, 2, 0, [], [ 'tmx_test_line' => 'split' ] );
		$variant = WC()->cart->add_to_cart( $parent, 1, $blue, [ 'attribute_color' => 'Blue' ] );
		$assert( is_string( $split ) && is_string( $variant ), 'Cannot prepare split-line/variation cart.' );
		$expect = 'standard' === $group ? '9.00' : $expected;
		foreach ( range( 1, 3 ) as $pass ) {
			WC()->cart->calculate_totals();
			$lines = WC()->cart->get_cart();
			foreach ( [ $one => $expect, $split => $expect, $variant => 'retail' === $group ? '18.00' : '15.00' ] as $key => $amount ) {
				$assert( number_format( (float) $lines[ $key ]['data']->get_price( 'edit' ), 2, '.', '' ) === $amount, 'Unexpected repeat line price for ' . $group . ' at pass ' . $pass );
			}
		}
		WC()->cart->set_quantity( $split, 1 );
		$assert( number_format( (float) WC()->cart->get_cart()[ $one ]['data']->get_price( 'edit' ), 2, '.', '' ) === $expected, 'Quantity decrease did not restore the correct tier.' );
		$assert( wc_get_product( $simple )->get_price( 'edit' ) === '12.00' && wc_get_product( $blue )->get_price( 'edit' ) === '18.00', 'Stored or shared catalog price changed.' );
	}
	echo "Native WC_Cart passed retail/Standard/VIP, exact split tiers, simple and variation amounts, three repeat passes, tier reduction and shared catalog isolation.\n";
	return;
}
if ( 'membership-standard' === $mode ) {
	$group = $args[1] ?? '';
	$assert( in_array( $group, [ 'none', 'standard', 'vip' ], true ), 'Unsupported owned membership test.' );
	$assign( $fixture['users']['standard'], $group );
	echo "Synthetic membership changed through GroupService.\n";
	return;
}
if ( 'finish' === $mode ) {
	$state = $settings->get( $actor );
	if ( $state['enabled_requested'] ) {
		$change( [ 'enabled' => false ] );
	}
	foreach ( $fixture['rules'] as $id ) {
		$rule = $rules->get( $actor, $id )['rule'];
		if ( 'archived' !== $rule['body']['status'] ) {
			$rules->archive( $actor, $state['epoch'], wp_generate_uuid4(), $id, $rule['version'] );
		}
	}
	foreach ( [ 'standard', 'vip' ] as $group ) {
		if ( 'none' !== $groups->get( $actor, $fixture['users'][ $group ] )['group'] ) {
			$assign( $fixture['users'][ $group ], 'none' );
		}
	}
	echo "Owned fixture rules archived and memberships retired. Pricing disabled.\n";
	return;
}
throw new RuntimeException( 'Unrecognized fixture operation.' );
