<?php

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Application\Security;

use RuntimeException;

final class GroupException extends RuntimeException {
	public function __construct( public readonly string $errorCode, public readonly int $httpStatus, string $message ) {
		parent::__construct( $message );
	}

	public static function stale(): self {
		return new self( 'tradematrix_membership_conflict', 409, __( 'The customer membership changed. Reload the customer and try again.', 'tradematrix' ) );
	}

	public static function pending(): self {
		return new self( 'tradematrix_membership_pending', 409, __( 'The customer has an unresolved membership operation.', 'tradematrix' ) );
	}

	public static function forbidden(): self {
		return new self( 'tradematrix_forbidden', 403, __( 'You cannot manage membership for this user.', 'tradematrix' ) );
	}
}
