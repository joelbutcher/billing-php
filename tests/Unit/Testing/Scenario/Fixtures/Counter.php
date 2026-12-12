<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Testing\Scenario\Fixtures;

use DomainException;
use EventSauce\EventSourcing\AggregateRoot;
use EventSauce\EventSourcing\AggregateRootBehaviour;
use LogicException;

/**
 * A minimal event-sourced aggregate root used purely to exercise the
 * {@see \JoelButcher\Billing\Testing\Scenario\AggregateScenario} DSL: it records a
 * single event, guards a trivial invariant, and reconstitutes its running total.
 *
 * @implements AggregateRoot<CounterId>
 */
final class Counter implements AggregateRoot
{
    /** @use AggregateRootBehaviour<CounterId> */
    use AggregateRootBehaviour;

    private int $total = 0;

    public static function start(CounterId $id): self
    {
        return new self($id);
    }

    /**
     * A creating command: it guards, then hands back a root already carrying the fact.
     * This is the shape {@see \JoelButcher\Billing\Testing\Scenario\AggregateScenario::whenCreating()}
     * exists to reach — `when()` cannot, because it needs a root to run against and
     * this is the thing that produces one.
     */
    public static function startWith(CounterId $id, int $initial): self
    {
        if ($initial <= 0) {
            throw new DomainException('A counter must start from a positive amount.');
        }

        $counter = new self($id);
        $counter->recordThat(new Incremented($initial));

        return $counter;
    }

    public function increment(int $by): void
    {
        if ($by <= 0) {
            throw new DomainException('A counter can only be incremented by a positive amount.');
        }

        $this->recordThat(new Incremented($by));
    }

    public function total(): int
    {
        return $this->total;
    }

    /**
     * The fold guards as well as accumulates, as `Ledger`'s does: a stream
     * carrying a non-positive increment cannot be reduced to a coherent total, because
     * the command that records these refuses to produce one. Replay refusals are what
     * {@see \JoelButcher\Billing\Testing\Scenario\AggregateScenario::thenReplayFailsWith()}
     * asserts.
     */
    protected function applyIncremented(Incremented $event): void
    {
        if ($event->by <= 0) {
            throw new LogicException('Counter stream is corrupt: a non-positive increment was recorded.');
        }

        $this->total += $event->by;
    }
}
