<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Allocation;

use Brick\Money\Money;

/**
 * The outcome of {@see AllocationMatching::match()}: how much of an offer is
 * `$applied` to the obligation, and how much `$excess` is left over as
 * overpayment.
 */
final readonly class AllocationMatch
{
    public function __construct(
        public Money $applied,
        public Money $excess,
    ) {}

    public function hasOverpayment(): bool
    {
        return $this->excess->isPositive();
    }

    public function hasApplied(): bool
    {
        return $this->applied->isPositive();
    }
}
