<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Command;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * Settle a charge your own billing system raised from the internal balance. The
 * charge reference makes a redelivered command a no-op. Handle it with
 * `CustomerBalance::debitFor()`.
 */
final readonly class DebitBalanceForCharge
{
    public function __construct(
        public CustomerBalanceId $customerBalanceId,
        public ExternalRef $charge,
        public Money $amount,
    ) {}
}
