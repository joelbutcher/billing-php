<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Testing\Scenario\Fixtures;

use DomainException;
use EventSauce\EventSourcing\AggregateRoot;
use EventSauce\EventSourcing\AggregateRootBehaviour;

/**
 * A deliberately *wrong* aggregate root: it records the fact and only then
 * discovers it must refuse. It exists so
 * {@see \JoelButcher\Billing\Testing\Scenario\AggregateScenario::thenFailsWith()}
 * can be proven to catch the ordering this package forbids.
 *
 * Nothing else can catch it. `recordThat()` applies the event before buffering it,
 * so state has already moved and the version has already advanced by the time the
 * exception is raised; and when the caller catches the refusal and persists anyway,
 * `releaseEvents()` hands the leaked event to the repository as though it were
 * legitimate. Never write a root that looks like this — guard first, record last.
 *
 * @implements AggregateRoot<CounterId>
 */
final class LeakyCounter implements AggregateRoot
{
    /** @use AggregateRootBehaviour<CounterId> */
    use AggregateRootBehaviour;

    private int $total = 0;

    /**
     * The same defect in a *creating* command, and the reason
     * {@see \JoelButcher\Billing\Testing\Scenario\AggregateScenario::whenCreating()}
     * cannot assert the recorded-nothing half of a refusal: this instance is
     * unreachable from outside, so the event it leaked is unobservable. No test can
     * see it — which is why guard-before-`new self()` in a static factory is a
     * review-time rule rather than an asserted one.
     */
    public static function createThenRefuse(CounterId $id, int $by): self
    {
        $counter = new self($id);
        $counter->recordThat(new Incremented($by));

        throw new DomainException('Refused from a creating command, but the fact was already recorded.');
    }

    public function incrementThenRefuse(int $by): void
    {
        $this->recordThat(new Incremented($by));

        throw new DomainException('Refused, but the fact was already recorded.');
    }

    public function total(): int
    {
        return $this->total;
    }

    protected function applyIncremented(Incremented $event): void
    {
        $this->total += $event->by;
    }
}
