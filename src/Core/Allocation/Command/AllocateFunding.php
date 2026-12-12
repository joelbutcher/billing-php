<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Allocation\Command;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingCapacity;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;

/**
 * Apply `$offered` of a funding source to the whole order. The aggregate caps it
 * at what the order still owes, worked out from its own history rather than from
 * the caller, and records any excess as an overpayment fact.
 *
 * `$capacity` bounds the source across every obligation it funds: an offer it does
 * not permit is refused whole. See {@see FundingCapacity}.
 */
final readonly class AllocateFunding
{
    public function __construct(
        public AllocationId $allocationId,
        public FundingSourceRef $source,
        public Money $offered,
        public FundingCapacity $capacity,
    ) {}
}
