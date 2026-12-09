<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Command;

use Brick\Money\Money;

/**
 * Instruct the gateway to capture (part of) an authorized hold.
 */
final readonly class RequestCapture
{
    public function __construct(
        public Money $amount,
    ) {}
}
