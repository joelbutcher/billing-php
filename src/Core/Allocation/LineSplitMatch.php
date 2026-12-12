<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Allocation;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\AllocatedAmount;

/**
 * The outcome of matching a line-level split: the per-line `$applied` amounts to
 * record, and the total `$excess` no targeted line could absorb. It is
 * {@see AllocationMatch} for a whole split rather than one obligation, built by
 * {@see AllocationPolicy::assertLineSplitAllowed()}, so the excess can be recorded
 * as a single overpayment fact.
 */
final readonly class LineSplitMatch
{
    /**
     * @param list<AllocatedAmount> $applied
     */
    public function __construct(
        public array $applied,
        public Money $excess,
    ) {}

    public function hasOverpayment(): bool
    {
        return $this->excess->isPositive();
    }
}
