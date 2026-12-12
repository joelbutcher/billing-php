<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process\Notification;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Refunds\RefundId;

/**
 * A refund's window ran out with no outcome. On the gateway route the provider has not answered;
 * on the balance route your code has not yet called `succeed()` or `fail()` on the refund.
 */
final readonly class RefundOutcomeOverdue
{
    public function __construct(
        public RefundId $refund,
        public Instant $expectedBy,
    ) {}
}
