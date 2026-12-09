<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering\Command;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;

/**
 * Set the payment deadline for a placed Order.
 */
final readonly class SetPaymentDeadline
{
    public function __construct(
        public DeadlineId $deadlineId,
        public Instant $deadlineAt,
    ) {}
}
