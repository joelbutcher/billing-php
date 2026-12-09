<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Command;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;

/**
 * Give up part of a chargeback recovery's debt as uncollectable. Apply with `writeOffOwed()`.
 */
final readonly class WriteOffOwed
{
    /**
     * @param non-empty-string $dispute the gateway event id of the `billing.payment.disputed` that made the claim
     * @param non-empty-string $reference the write-off the debt is given up under
     */
    public function __construct(
        public CustomerBalanceId $customerBalanceId,
        public PaymentId $payment,
        public string $dispute,
        public Money $amount,
        public string $reference,
    ) {}
}
