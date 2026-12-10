<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Refunds\Command;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Refunds\RefundId;

/**
 * Records that the provider failed a gateway refund it had already reported as
 * succeeded, at `$reversedAt`, carrying its provider-neutral `$error`. The money is back
 * with the merchant; `$transactionId` names the `refund_reversal` transaction that takes
 * the refund back out of the books. Handle it with `Refund::reverse()`.
 */
final readonly class ReverseRefund
{
    public function __construct(
        public RefundId $refundId,
        public GatewayError $error,
        public TransactionId $transactionId,
        public Instant $reversedAt,
    ) {}
}
