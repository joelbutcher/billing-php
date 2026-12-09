<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Command;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;

/**
 * Debit the internal balance for a reason other than funding an order, such as
 * paying credit back out to the customer. To fund an order, use
 * {@see ApplyBalanceToOrder}.
 */
final readonly class DebitBalance
{
    public function __construct(
        public CustomerBalanceId $customerBalanceId,
        public Money $amount,
    ) {}
}
