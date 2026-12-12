<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Allocation\Command;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\AllocatedAmount;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;

/**
 * Open an allocation for an order, seeding the cap it enforces: `$obligationTotal`,
 * plus optional per-line caps (which must sum to the total). Passing line caps
 * means the allocation is then funded line by line.
 *
 * An allocation that is open but unfunded is a valid state, so open it when the
 * order is placed and fund it as payments capture.
 */
final readonly class OpenAllocation
{
    /**
     * @param list<AllocatedAmount> $lineCaps
     */
    public function __construct(
        public AllocationId $allocationId,
        public OrderId $order,
        public Money $obligationTotal,
        public array $lineCaps = [],
    ) {}
}
