<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Allocation\Command;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\AllocatedAmount;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingCapacity;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;

/**
 * Apply `$offered` of a funding source across an order's lines as one operation.
 * The `$lines` slices must sum exactly to `$offered`, and the whole of `$offered`
 * must fit the source's `$capacity`; see
 * {@see \JoelButcher\Billing\Contracts\Allocation\AllocationAggregateRoot::allocateAcrossLines()}.
 */
final readonly class AllocateFundingAcrossLines
{
    /**
     * @param list<AllocatedAmount> $lines
     */
    public function __construct(
        public AllocationId $allocationId,
        public FundingSourceRef $source,
        public Money $offered,
        public FundingCapacity $capacity,
        public array $lines,
    ) {}
}
