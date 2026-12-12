<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Refunds\Command;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * Records the provider's report that a gateway refund settled at `$occurredAt`,
 * naming the provider's refund reference. Send it from your webhook translator and
 * handle it with `Refund::succeedFromGateway()`.
 *
 * It settles the refund whether or not its acknowledgement was recorded: the
 * provider's success can arrive first, and the refund then records the submission
 * under `$providerRef` as well. A report that repeats a success already recorded
 * changes nothing.
 */
final readonly class SucceedRefundFromGateway
{
    public function __construct(
        public RefundId $refundId,
        public ExternalRef $providerRef,
        public TransactionId $transactionId,
        public Instant $occurredAt,
    ) {}
}
