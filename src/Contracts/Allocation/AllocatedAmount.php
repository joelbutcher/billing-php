<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Allocation;

use Brick\Money\Money;

/**
 * An amount against one obligation: the order, or one of its lines.
 *
 * It is the slice you pass to {@see AllocationAggregateRoot::allocateAcrossLines()},
 * the per-line cap you seed an allocation with when you open it, and the shape the
 * matched per-line amounts come back in before they are recorded.
 */
final readonly class AllocatedAmount
{
    public function __construct(
        public ObligationRef $obligation,
        public Money $amount,
    ) {}

    public function equals(self $other): bool
    {
        return $this->obligation->equals($other->obligation) && $this->amount->isEqualTo($other->amount);
    }
}
