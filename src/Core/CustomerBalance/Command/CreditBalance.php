<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Command;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;

/**
 * Credit the internal balance, which the core holds. When the provider holds the
 * customer's balance instead, use {@see PushGatewayCredit}.
 */
final readonly class CreditBalance
{
    public function __construct(
        public CustomerBalanceId $customerBalanceId,
        public Money $amount,
        public CreditOrigin $origin,
    ) {}
}
