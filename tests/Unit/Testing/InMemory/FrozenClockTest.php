<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Testing\InMemory;

use Brick\DateTime\Duration;
use Brick\DateTime\Instant;
use JoelButcher\Billing\Testing\InMemory\FrozenClock;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

#[CoversNothing]
final class FrozenClockTest extends TestCase
{
    #[Test]
    public function itIsAPsrClock(): void
    {
        self::assertInstanceOf(ClockInterface::class, new FrozenClock());
    }

    #[Test]
    public function nowReportsTheFrozenTimeAtMicrosecondPrecision(): void
    {
        $clock = new FrozenClock(Instant::of(1_000, 123_456_789));

        self::assertSame('1000.123456', $clock->now()->format('U.u'));
    }

    #[Test]
    public function instantReturnsTheExactTimeItWasSetTo(): void
    {
        $clock = new FrozenClock(Instant::of(1_000));

        $clock->set(Instant::of(2_000, 123_456_789));

        self::assertSame(2_000, $clock->instant()->getEpochSecond());
        self::assertSame(123_456_789, $clock->instant()->getNano());
    }

    #[Test]
    public function itReturnsTheInstantItWasFrozenAt(): void
    {
        $clock = new FrozenClock(Instant::of(1_000));

        self::assertTrue(Instant::of(1_000)->isEqualTo($clock->instant()));
    }

    #[Test]
    public function nowIsStableAcrossRepeatedCalls(): void
    {
        $clock = new FrozenClock(Instant::of(1_000));

        self::assertEquals($clock->now(), $clock->now());
        self::assertTrue($clock->instant()->isEqualTo($clock->instant()));
    }

    #[Test]
    public function itDefaultsToTheEpoch(): void
    {
        $clock = new FrozenClock();

        self::assertTrue(Instant::of(0)->isEqualTo($clock->instant()));
        self::assertSame('0.000000', $clock->now()->format('U.u'));
    }

    #[Test]
    public function timeCanBeSetToAnAbsoluteInstant(): void
    {
        $clock = new FrozenClock(Instant::of(1_000));

        $clock->set(Instant::of(5_000));

        self::assertTrue(Instant::of(5_000)->isEqualTo($clock->instant()));
        self::assertSame(5_000, $clock->now()->getTimestamp());
    }

    #[Test]
    public function timeCanBeAdvancedByADuration(): void
    {
        $clock = new FrozenClock(Instant::of(1_000));

        $clock->advance(Duration::ofSeconds(30));

        self::assertTrue(Instant::of(1_030)->isEqualTo($clock->instant()));
    }

    #[Test]
    public function advancingIsCumulative(): void
    {
        $clock = new FrozenClock(Instant::of(1_000));

        $clock->advance(Duration::ofSeconds(30));
        $clock->advance(Duration::ofSeconds(5));

        self::assertTrue(Instant::of(1_035)->isEqualTo($clock->instant()));
    }
}
