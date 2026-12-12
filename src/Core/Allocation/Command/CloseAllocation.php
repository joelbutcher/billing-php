<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Allocation\Command;

use JoelButcher\Billing\Contracts\Allocation\AllocationId;

/**
 * Stop the allocation taking funding because its order has ended. Funding offered
 * afterwards is recorded whole as an overpayment. Closing a closed allocation records
 * nothing.
 */
final readonly class CloseAllocation
{
    public function __construct(
        public AllocationId $allocationId,
    ) {}
}
