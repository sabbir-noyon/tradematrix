<?php
/**
 * A review cannot be issued until a live reference slot is available.
 *
 * @package TradeMatrix
 */

declare(strict_types=1);

namespace SabbirTechLabs\TradeMatrix\Infrastructure\Checkout;

use UnexpectedValueException;

final class QuoteCapacityExhausted extends UnexpectedValueException {}
