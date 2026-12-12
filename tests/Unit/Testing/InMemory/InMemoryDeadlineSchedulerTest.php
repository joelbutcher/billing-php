<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Testing\InMemory;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Testing\InMemory\InMemoryDeadlineScheduler;
use JoelButcher\Billing\Testing\InMemory\ScheduledDeadline;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversNothing]
final class InMemoryDeadlineSchedulerTest extends TestCase
{
    #[Test]
    public function aFreshSchedulerHasNoPendingDeadlines(): void
    {
        self::assertSame([], new InMemoryDeadlineScheduler()->pending());
    }

    #[Test]
    public function schedulingRecordsAPendingDeadline(): void
    {
        $scheduler = new InMemoryDeadlineScheduler();
        $command = new class {};

        $scheduler->schedule(DeadlineId::fromString('dl-1'), Instant::of(9_999), $command);

        $pending = $scheduler->pending();
        self::assertCount(1, $pending);

        $deadline = $pending[0];
        self::assertInstanceOf(ScheduledDeadline::class, $deadline);
        self::assertTrue($deadline->id->equals(DeadlineId::fromString('dl-1')));
        self::assertTrue($deadline->at->isEqualTo(Instant::of(9_999)));
        self::assertSame($command, $deadline->command);
    }

    #[Test]
    public function isScheduledReflectsWhetherADeadlineIsPending(): void
    {
        $scheduler = new InMemoryDeadlineScheduler();
        $scheduler->schedule(DeadlineId::fromString('dl-1'), Instant::of(1), new class {});

        self::assertTrue($scheduler->isScheduled(DeadlineId::fromString('dl-1')));
        self::assertFalse($scheduler->isScheduled(DeadlineId::fromString('dl-2')));
    }

    #[Test]
    public function reschedulingTheSameIdReplacesTheDeadline(): void
    {
        $scheduler = new InMemoryDeadlineScheduler();
        $scheduler->schedule(DeadlineId::fromString('dl-1'), Instant::of(1), new class {});
        $latest = new class {};

        $scheduler->schedule(DeadlineId::fromString('dl-1'), Instant::of(2), $latest);

        self::assertCount(1, $scheduler->pending());
        self::assertSame($latest, $scheduler->fire(DeadlineId::fromString('dl-1')));
    }

    #[Test]
    public function cancellingRemovesAPendingDeadline(): void
    {
        $scheduler = new InMemoryDeadlineScheduler();
        $scheduler->schedule(DeadlineId::fromString('dl-1'), Instant::of(1), new class {});

        $scheduler->cancel(DeadlineId::fromString('dl-1'));

        self::assertFalse($scheduler->isScheduled(DeadlineId::fromString('dl-1')));
        self::assertSame([], $scheduler->pending());
    }

    #[Test]
    public function cancellingAnUnknownDeadlineIsANoOp(): void
    {
        $scheduler = new InMemoryDeadlineScheduler();
        $scheduler->schedule(DeadlineId::fromString('dl-1'), Instant::of(1), new class {});

        $scheduler->cancel(DeadlineId::fromString('unknown'));

        self::assertTrue($scheduler->isScheduled(DeadlineId::fromString('dl-1')));
    }

    #[Test]
    public function firingReturnsTheCommandAndConsumesTheDeadline(): void
    {
        $scheduler = new InMemoryDeadlineScheduler();
        $command = new class {};
        $scheduler->schedule(DeadlineId::fromString('dl-1'), Instant::of(1), $command);

        $fired = $scheduler->fire(DeadlineId::fromString('dl-1'));

        self::assertSame($command, $fired);
        self::assertFalse($scheduler->isScheduled(DeadlineId::fromString('dl-1')));
    }

    #[Test]
    public function firingAnUnknownDeadlineIsProgrammerError(): void
    {
        $this->expectException(RuntimeException::class);

        new InMemoryDeadlineScheduler()->fire(DeadlineId::fromString('nope'));
    }
}
