<?php
/**
 * Redacted rule service error.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Application\Rules;

final class RuleException extends \RuntimeException {

	public function __construct(
		public readonly string $errorCode,
		public readonly int $httpStatus,
		string $message
	) {
		parent::__construct( $message );
	}

	public static function invalid( string $message ): self {
		return new self( 'tmx_invalid_request', 400, $message );
	}

	public static function conflict( string $message ): self {
		return new self( 'tmx_conflict', 409, $message );
	}

	public static function unavailable(): self {
		return new self( 'tmx_unavailable', 503, 'TradeMatrix storage is temporarily unavailable.' );
	}
}
