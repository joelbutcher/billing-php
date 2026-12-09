<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Command;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalId;
use JoelButcher\Billing\Contracts\Refunds\ChargeRefundability;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * Pay unused balance back to the card that topped it up. `$topUpCharge` is the
 * gateway charge the refund is taken against, and `$refundability` is that charge's
 * position from its refunds; the balance adds its own withdrawals against the charge. Handle it with
 * `CustomerBalance::requestWithdrawal()`.
 */
final readonly class RequestBalanceWithdrawal
{
    public function __construct(
        public CustomerBalanceId $customerBalanceId,
        public WithdrawalId $withdrawalId,
        public Money $amount,
        public ExternalRef $topUpCharge,
        public ChargeRefundability $refundability,
    ) {}
}
