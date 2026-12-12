<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Command;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;

/**
 * Record that the balance could not cover `$amount` of an order, so later credit can pay
 * it. Emitted by {@see \JoelButcher\Billing\Core\Process\OrderSettlementProcess} when it
 * draws on a balance that settles shortfalls from credit; apply with `recordShortfall()`.
 */
final readonly class RecordBalanceShortfall
{
    public function __construct(
        public CustomerBalanceId $customerBalanceId,
        public OrderId $orderId,
        public Money $amount,
    ) {}
}
