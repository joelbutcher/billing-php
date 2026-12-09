<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Command;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;

final readonly class IngestGatewayApplication
{
    /**
     * @param non-empty-string $gatewayEventId
     */
    public function __construct(
        public CustomerBalanceId $customerBalanceId,
        public Money $amount,
        public ExternalRef $invoice,
        public string $gatewayEventId,
    ) {}
}
