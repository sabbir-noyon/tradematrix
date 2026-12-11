<?php
/**
 * Server-side checkout review identity for cookie-backed WooCommerce carts.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Checkout;

use InvalidArgumentException;
use UnexpectedValueException;
use WP_Session_Tokens;

final readonly class ReviewIdentity {

	private function __construct( public string $owner, private string $login ) {}

	public static function current( bool $cartTokenPresent ): self {
		$actor = get_current_user_id();
		$nativeOwner = WC()->session?->get_customer_id();
		$login = wp_get_session_token();
		if ( $cartTokenPresent || $actor < 1 || (string) $actor !== (string) $nativeOwner || '' === $login
			|| ! WP_Session_Tokens::get_instance( $actor )->verify( $login ) ) {
			throw new UnexpectedValueException( 'Checkout review requires a verified shopper session.' );
		}

		$key = wp_salt( 'auth' );
		$site = (string) get_current_blog_id();
		return new self(
			hash_hmac( 'sha256', "tmx-order-owner-v1\0{$site}\0{$actor}", $key, true ),
			hash_hmac( 'sha256', "tmx-review-login-v1\0{$site}\0{$actor}\0{$login}", $key, true )
		);
	}

	public function bindMaterial( string $material ): string {
		if ( 32 !== strlen( $material ) ) {
			throw new InvalidArgumentException( 'Invalid reviewed material fingerprint.' );
		}
		return hash_hmac( 'sha256', $material, $this->login, true );
	}
}
