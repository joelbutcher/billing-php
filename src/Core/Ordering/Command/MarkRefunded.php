<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Command;

use Brick\Money\Money;

/**
 * Record — from an external reversal fact — that the Order is fully refunded.
 */
final readonly class MarkRefunded
{
    public function __construct(
        public Money $amountRefunded,
    ) {}
}
