<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Command;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;

final readonly class PushGatewayCredit
{
    public function __construct(
        public CustomerBalanceId $customerBalanceId,
        public Money $amount,
        public CreditOrigin $origin,
        public ExternalRef $customer,
    ) {}
}
