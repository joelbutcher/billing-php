<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Command;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;

/**
 * Recover a top-up's chargeback from the balance the top-up funded. Issued by
 * {@see \JoelButcher\Billing\Core\Process\PrepaymentChargebackProcess}; handle it by calling
 * `recoverChargeback()` on the balance.
 */
final readonly class RecoverChargeback
{
    /**
     * @param non-empty-string $dispute the gateway event id of the `billing.payment.disputed` that made the claim
     */
    public function __construct(
        public CustomerBalanceId $customerBalanceId,
        public PaymentId $payment,
        public string $dispute,
        public Money $claim,
    ) {}
}
