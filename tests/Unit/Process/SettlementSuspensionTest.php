<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Process;

use Brick\DateTime\Duration;
use Brick\DateTime\Instant;
use DomainException;
use JoelButcher\Billing\Contracts\Process\SettlementPhase;
use JoelButcher\Billing\Core\Process\SettlementSuspension;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(SettlementSuspension::class)]
final class SettlementSuspensionTest extends TestCase
{
    #[Test]
    public function aResumeReArmsOnlyWhileThereIsStillSomethingToCollect(): void
    {
        foreach (SettlementPhase::cases() as $phase) {
            self::assertSame(
                $phase === SettlementPhase::Collecting || $phase === SettlementPhase::AwaitingAllocation,
                SettlementSuspension::rearms($phase),
                "{$phase->value} decided wrongly whether a resume re-arms the deadline.",
            );
        }
    }

    #[Test]
    public function anAdvanceHandsOnlyACollectingOrderToAllocation(): void
    {
        foreach (SettlementPhase::cases() as $phase) {
            self::assertSame(
                $phase === SettlementPhase::Collecting,
                SettlementSuspension::awaitsAllocation($phase),
                "{$phase->value} decided wrongly whether an advance hands the order to Allocation.",
            );
        }
    }

    #[Test]
    public function theReinstatedDeadlineIsMeasuredFromTheResumeInstant(): void
    {
        self::assertTrue(SettlementSuspension::resumeDeadlineAt(
            Instant::of(1_700_000_000),
            Duration::ofDays(7),
        )->isEqualTo(Instant::of(1_700_000_000 + (7 * 86_400))));
    }

    #[Test]
    public function aReinstatedWindowMustGiveTheCustomerTime(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A reinstated payment window must be strictly positive.');

        SettlementSuspension::resumeDeadlineAt(Instant::of(1_700_000_000), Duration::zero());
    }

    #[Test]
    public function aNegativeReinstatedWindowIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A reinstated payment window must be strictly positive.');

        SettlementSuspension::resumeDeadlineAt(Instant::of(1_700_000_000), Duration::ofHours(-1));
    }

    #[Test]
    public function theSmallestPositiveWindowIsAccepted(): void
    {
        self::assertTrue(SettlementSuspension::resumeDeadlineAt(
            Instant::of(1_700_000_000),
            Duration::ofNanos(1),
        )->isEqualTo(Instant::of(1_700_000_000, 1)));
    }
}
