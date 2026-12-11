<?php
/**
 * Verify the review identity boundary using native WordPress login sessions.
 */

use SabbirTechLabs\TradeMatrix\Infrastructure\Checkout\ReviewIdentity;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || getenv( 'TRADEMATRIX_INTEGRATION' ) !== '1'
	|| 'local' !== wp_get_environment_type() || ! in_array( DB_NAME, [ 'tmx_current', 'tmx_minimum' ], true ) ) {
	throw new RuntimeException( 'Use a verified isolated CLI lane.' );
}

class TradeMatrix_Review_Identity_Session extends WC_Session_Handler {
	public function setFixtureCustomer( int $id ): void {
		$this->_customer_id = (string) $id;
	}
}

$fixture = get_current_user_id();
$user = get_userdata( $fixture );
if ( ! $user instanceof WP_User || ! str_starts_with( $user->user_login, 'phase3b_standard_' ) ) {
	throw new RuntimeException( 'The review test needs a known synthetic shopper.' );
}

$woo = new TradeMatrix_Review_Identity_Session();
$woo->setFixtureCustomer( $fixture );
WC()->session = $woo;
$sessions = WP_Session_Tokens::get_instance( $fixture );
$expires = time() + 120;
$tokens = [];
$material = hash( 'sha256', 'synthetic cart material', true );
$denied = static function ( callable $call ): void {
	try {
		$call();
	} catch ( UnexpectedValueException $expected ) {
		return;
	}
	throw new RuntimeException( 'An unmatched checkout session was accepted.' );
};

try {
	$reviews = [];
	for ( $i = 0; $i < 2; ++$i ) {
		$token = $sessions->create( $expires );
		$tokens[] = $token;
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $fixture, $expires, 'logged_in', $token );
		$reviews[] = ReviewIdentity::current( false );
	}
	if ( ! hash_equals( $reviews[0]->owner, $reviews[1]->owner )
		|| hash_equals( $reviews[0]->bindMaterial( $material ), $reviews[1]->bindMaterial( $material ) ) ) {
		throw new RuntimeException( 'Review login and shared cart owner were not separately bound.' );
	}
	$denied( static fn () => ReviewIdentity::current( true ) );
	$woo->setFixtureCustomer( $fixture + 1 );
	$denied( static fn () => ReviewIdentity::current( false ) );
	$woo->setFixtureCustomer( $fixture );
	$sessions->destroy( $tokens[1] );
	$denied( static fn () => ReviewIdentity::current( false ) );
	echo "Verified distinct login binding, stable owner, and denial for token transport, mismatched Woo session and revoked login.\n";
} finally {
	foreach ( $tokens as $token ) {
		$sessions->destroy( $token );
	}
	unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
}
