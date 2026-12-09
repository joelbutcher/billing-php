<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Command;

use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;

/**
 * Undo a top-up's chargeback recovery because the dispute was won. Issued by
 * {@see \JoelButcher\Billing\Core\Process\PrepaymentChargebackProcess}; handle it by calling
 * `restoreChargebackRecovery()` on the balance.
 */
final readonly class RestoreChargebackRecovery
{
    /**
     * @param non-empty-string $dispute the gateway event id of the `billing.payment.disputed` that made the claim
     */
    public function __construct(
        public CustomerBalanceId $customerBalanceId,
        public PaymentId $payment,
        public string $dispute,
    ) {}
}
