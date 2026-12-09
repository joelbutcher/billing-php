<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Command;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;

/**
 * Reverse an earlier balance application to an order, restoring the credit, for
 * example when the allocation it funded is undone on a refund or chargeback.
 */
final readonly class ReverseApplication
{
    public function __construct(
        public CustomerBalanceId $customerBalanceId,
        public OrderId $orderId,
        public Money $amount,
    ) {}
}
