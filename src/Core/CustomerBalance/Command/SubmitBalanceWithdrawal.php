<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Command;

use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;

/**
 * Record that the gateway accepted a withdrawal's refund instruction. Handle it with
 * `CustomerBalance::submitWithdrawal()`.
 */
final readonly class SubmitBalanceWithdrawal
{
    public function __construct(
        public CustomerBalanceId $customerBalanceId,
        public WithdrawalId $withdrawalId,
        public GatewayAck $ack,
    ) {}
}
