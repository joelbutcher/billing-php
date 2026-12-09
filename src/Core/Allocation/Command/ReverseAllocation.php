<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Allocation\Command;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;

/**
 * Undo `$amount` that `$source` allocated to `$obligation` (the order, or one of
 * its lines), on a refund or chargeback. Bounded by what that source allocated
 * there, so an unrelated source cannot reverse it.
 */
final readonly class ReverseAllocation
{
    public function __construct(
        public AllocationId $allocationId,
        public FundingSourceRef $source,
        public ObligationRef $obligation,
        public Money $amount,
    ) {}
}
