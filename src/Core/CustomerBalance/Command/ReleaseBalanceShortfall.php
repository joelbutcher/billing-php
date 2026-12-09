<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Command;

use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\CustomerBalance\ShortfallReleaseReason;
use JoelButcher\Billing\Contracts\Ordering\OrderId;

/**
 * Give up what is left of an order's claim on the balance, because the order no longer
 * needs it, for the `$reason` given. Emitted by
 * {@see \JoelButcher\Billing\Core\Process\OrderSettlementProcess} once the order is paid, or
 * reached by other money while it is collected; apply with `releaseShortfall()`.
 */
final readonly class ReleaseBalanceShortfall
{
    public function __construct(
        public CustomerBalanceId $customerBalanceId,
        public OrderId $orderId,
        public ShortfallReleaseReason $reason,
    ) {}
}
