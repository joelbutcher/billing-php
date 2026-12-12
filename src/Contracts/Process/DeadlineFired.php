<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;

/**
 * A timeout came due: the {@see \JoelButcher\Billing\Contracts\Ports\DeadlineScheduler}
 * delivered {@see $deadline} back, and the runner hands it to the saga as an
 * ordinary correlated message.
 *
 * It carries the deadline's **identity** so the saga can reject a firing it no
 * longer cares about. That check is essential, not defensive: cancellation races
 * with firing (a lender funds an order microseconds before its payment deadline
 * fires), cancellation at the port may be best-effort, and delivery is
 * at-least-once. A saga that acted on any firing would expire orders that had
 * already been paid, and would do it twice. A saga that only acts on the deadline
 * it currently holds cannot.
 */
final readonly class DeadlineFired
{
    public function __construct(
        public DeadlineId $deadline,
        public Instant $firedAt,
    ) {}
}
