<?php
/**
 * Exercise shopper authority against native roles and the durable membership journal.
 */

use SabbirTechLabs\TradeMatrix\Application\Cart\Shopper;
use SabbirTechLabs\TradeMatrix\Application\Security\GroupService;
use SabbirTechLabs\TradeMatrix\Application\Security\Roles;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || getenv( 'TRADEMATRIX_INTEGRATION' ) !== '1'
	|| getenv( 'TRADEMATRIX_PHASE3C_MEMBERSHIP' ) !== '1'
	|| ! in_array( [ DB_NAME, home_url() ], [
		[ 'tmx_current', 'http://127.0.0.1:18781' ],
		[ 'tmx_minimum', 'http://127.0.0.1:18782' ],
	], true ) ) {
	throw new RuntimeException( 'Use an explicitly authorized isolated integration lane.' );
}

$check = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};
$admin = get_user_by( 'login', 'lane_admin' );
$check( $admin instanceof WP_User, 'Expected the isolated administrator fixture.' );
$original = get_current_user_id();
$target = wp_insert_user( [
	'user_login' => 'tmx_phase3c_membership_' . bin2hex( random_bytes( 8 ) ),
	'user_pass'  => wp_generate_password( 40, true, true ),
	'role'       => 'customer',
] );
$check( is_int( $target ) && $target > 0, 'Could not create the owned synthetic customer.' );
WP_CLI::log( "Owned membership fixture user ID: $target." );

$shopper = new Shopper();
$groups = new GroupService();
$read = static function ( bool $sessionMatches = true ) use ( $target, $shopper ): array {
	wp_set_current_user( 0 );
	wp_set_current_user( $target );
	return $shopper->read( $sessionMatches );
};
$ownedInterruption = new RuntimeException( 'Fixture paused after journal reservation.' );
$pause = static function ( mixed $value, int $userId, string $key ) use ( $target, $ownedInterruption ): mixed {
	global $wpdb;
	if ( $target === $userId && $wpdb->get_blog_prefix() . 'capabilities' === $key ) {
		throw $ownedInterruption;
	}
	return $value;
};

try {
	$user = get_userdata( $target );
	$user->add_role( Roles::STANDARD );
	$check( 'standard' === $read()['group'], 'The Standard role did not provide Standard authority.' );
	$user->add_role( Roles::VIP );
	$check( 'vip' === $read()['group'], 'An otherwise eligible dual-role shopper must use VIP.' );
	$check( 'unresolved' === $read( false )['group'], 'An unmatched native session must not provide wholesale authority.' );

	$user->add_role( 'shop_manager' );
	$check( 'retail' === $read()['group'], 'A privileged dual-role shopper acquired wholesale authority.' );
	$user->remove_role( 'shop_manager' );
	$user->remove_role( Roles::VIP );

	wp_set_current_user( $admin->ID );
	$before = $groups->get( $admin->ID, $target );
	add_filter( 'update_user_metadata', $pause, PHP_INT_MAX, 3 );
	try {
		$groups->assign( $admin->ID, $target, $before['epoch'], wp_generate_uuid4(), $before['token'], 'vip' );
		throw new RuntimeException( 'The test did not interrupt the owned membership write.' );
	} catch ( RuntimeException $error ) {
		if ( $error !== $ownedInterruption ) {
			throw $error;
		}
	} finally {
		remove_filter( 'update_user_metadata', $pause, PHP_INT_MAX );
	}

	$check( 'unresolved' === $read()['group'], 'A durable pending membership unexpectedly authorized the shopper.' );
	wp_set_current_user( $admin->ID );
	$groups->reconcileAfterDrain( $admin->ID, $target );
	$after = $read();
	$check( 'standard' === $after['group'] && (int) $after['subject'] === (int) $before['revision'] + 1,
		'Pending membership did not reconcile to the unchanged native role and next revision.' );
	WP_CLI::success( 'Verified Standard, dual-role VIP, privileged retail denial, session mismatch and durable pending-journal denial.' );
} finally {
	remove_filter( 'update_user_metadata', $pause, PHP_INT_MAX );
	wp_set_current_user( $admin->ID );
	try {
		if ( ! empty( $groups->get( $admin->ID, $target )['pending'] ) ) {
			$groups->reconcileAfterDrain( $admin->ID, $target );
		}
	} finally {
		// Retain the owned account and committed journal evidence without wholesale or privileged roles.
		get_userdata( $target )->set_role( 'customer' );
		wp_set_current_user( $original );
	}
}
