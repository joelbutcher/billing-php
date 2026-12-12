<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Refunds\Command;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Refunds\RefundId;

/**
 * Records that the provider declined or later rejected the refund at `$failedAt`,
 * carrying its provider-neutral `$error`. A failed refund produces no transaction.
 * Handle it with `Refund::fail()`.
 */
final readonly class FailRefund
{
    public function __construct(
        public RefundId $refundId,
        public GatewayError $error,
        public Instant $failedAt,
    ) {}
}
