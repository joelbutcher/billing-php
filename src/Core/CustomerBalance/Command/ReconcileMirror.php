<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Command;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;

final readonly class ReconcileMirror
{
    public function __construct(
        public CustomerBalanceId $customerBalanceId,
        public Money $gatewayBalance,
    ) {}
}
