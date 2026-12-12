<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Refunds\Command;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Refunds\RefundId;

/**
 * Records that the refund settled at `$occurredAt`. The refund then yields the
 * transaction `$transactionId`. Handle it with `Refund::succeed()`.
 *
 * Send it when your own code settles the refund: on the balance route, after
 * crediting the balance. A provider's webhook reporting a gateway refund settled
 * sends {@see SucceedRefundFromGateway} instead, which also covers a success that
 * arrives before the acknowledgement.
 */
final readonly class SucceedRefund
{
    public function __construct(
        public RefundId $refundId,
        public TransactionId $transactionId,
        public Instant $occurredAt,
    ) {}
}
