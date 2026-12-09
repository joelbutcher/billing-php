<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Command;

use Brick\Money\Money;

/**
 * Record — from an external reversal fact — that the Order is partially
 * refunded, carrying the total refunded so far.
 */
final readonly class MarkPartiallyRefunded
{
    public function __construct(
        public Money $amountRefunded,
    ) {}
}
