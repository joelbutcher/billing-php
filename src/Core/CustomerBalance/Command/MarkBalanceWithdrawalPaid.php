<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Command;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalId;

/**
 * Record that the gateway confirmed a withdrawal's refund, usually translated from
 * its webhook. Handle it with `CustomerBalance::markWithdrawalPaid()`.
 */
final readonly class MarkBalanceWithdrawalPaid
{
    public function __construct(
        public CustomerBalanceId $customerBalanceId,
        public WithdrawalId $withdrawalId,
        public Instant $paidAt,
    ) {}
}
