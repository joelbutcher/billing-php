<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Refunds\Command;

use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Refunds\RefundId;

/**
 * Records that the provider accepted the refund instruction and issued the
 * reference in `$ack`. An acknowledgement is not settlement: the outcome arrives
 * later as a {@see SucceedRefundFromGateway} or a {@see FailRefund}. Handle it with
 * `Refund::submitToGateway()`.
 */
final readonly class SubmitRefund
{
    public function __construct(
        public RefundId $refundId,
        public GatewayAck $ack,
    ) {}
}
