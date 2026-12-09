<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance\Command;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;

/**
 * Record that the gateway declined a withdrawal's refund, straight away or by
 * webhook. Handle it with `CustomerBalance::failWithdrawal()`.
 */
final readonly class FailBalanceWithdrawal
{
    public function __construct(
        public CustomerBalanceId $customerBalanceId,
        public WithdrawalId $withdrawalId,
        public GatewayError $error,
        public Instant $failedAt,
    ) {}
}
