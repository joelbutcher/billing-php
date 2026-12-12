<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Command;

use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;

/**
 * Make new credit on the balance spendable at once again. Apply with
 * `stopSettlingShortfallsFromCredit()`.
 */
final readonly class StopSettlingShortfallsFromCredit
{
    public function __construct(
        public CustomerBalanceId $customerBalanceId,
    ) {}
}
