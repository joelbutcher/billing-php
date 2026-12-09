<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Testing\InMemory;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;

/**
 * An immutable snapshot of a deadline registered with the
 * {@see InMemoryDeadlineScheduler}: the id a saga cancels by, the instant it is
 * due, and the command to redeliver when it fires.
 */
final readonly class ScheduledDeadline
{
    public function __construct(
        public DeadlineId $id,
        public Instant $at,
        public object $command,
    ) {}
}
