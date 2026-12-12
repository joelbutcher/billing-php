<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Testing\Fakes\Gateway;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * A refund instruction as received by {@see FakeRefundGateway}: the original
 * charge, the amount, and the provider-neutral reason. Recorded so full/partial
 * refund flows can be asserted.
 */
final readonly class RecordedRefund
{
    public function __construct(
        public ExternalRef $charge,
        public Money $amount,
        public RefundReason $reason,
    ) {}
}
