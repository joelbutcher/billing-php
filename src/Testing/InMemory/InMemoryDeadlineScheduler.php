<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Testing\InMemory;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Ports\DeadlineScheduler;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use Psl\Iter;
use Psl\Vec;
use RuntimeException;

/**
 * A {@see DeadlineScheduler} that never delivers on its own: it records every
 * scheduled deadline so tests can inspect what a saga registered and drive time
 * manually via {@see self::fire()} — the deterministic stand-in for the
 * integration layer's real timer.
 *
 * Keyed by {@see DeadlineId::$value}, so rescheduling an id replaces its deadline.
 */
final class InMemoryDeadlineScheduler implements DeadlineScheduler
{
    /** @var array<non-empty-string, ScheduledDeadline> */
    private array $deadlines = [];

    public function schedule(DeadlineId $id, Instant $at, object $command): void
    {
        $this->deadlines[$id->value] = new ScheduledDeadline($id, $at, $command);
    }

    public function cancel(DeadlineId $id): void
    {
        unset($this->deadlines[$id->value]);
    }

    public function isScheduled(DeadlineId $id): bool
    {
        return Iter\contains_key($this->deadlines, $id->value);
    }

    /**
     * @return list<ScheduledDeadline>
     */
    public function pending(): array
    {
        return Vec\values($this->deadlines);
    }

    /**
     * Deliver a due deadline: returns the command registered for it and removes
     * it from the pending set. Firing an unregistered id is programmer error.
     */
    public function fire(DeadlineId $id): object
    {
        if (!Iter\contains_key($this->deadlines, $id->value)) {
            throw new RuntimeException("No deadline is scheduled for id [{$id->value}].");
        }

        $command = $this->deadlines[$id->value]->command;
        unset($this->deadlines[$id->value]);

        return $command;
    }
}
