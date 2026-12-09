<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Command;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;

/**
 * Apply internal balance to an order. Comes back as an `insufficient_balance`
 * rejection, recording nothing, when the amount exceeds the available balance in
 * that currency. The resulting funding fact is offered to the order's allocation by
 * {@see \JoelButcher\Billing\Core\Process\OrderSettlementProcess}.
 */
final readonly class ApplyBalanceToOrder
{
    public function __construct(
        public CustomerBalanceId $customerBalanceId,
        public OrderId $orderId,
        public Money $amount,
    ) {}
}
