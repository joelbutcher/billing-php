<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Command;

use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;

/**
 * Have new credit on the balance pay what the customer owes before it becomes spendable.
 * Apply with `settleShortfallsFromCredit()`.
 */
final readonly class SettleShortfallsFromCredit
{
    public function __construct(
        public CustomerBalanceId $customerBalanceId,
    ) {}
}
