<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Shared;

use Brick\DateTime\Instant;
use DateTimeImmutable;
use JoelButcher\Billing\Core\Shared\Instants;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

#[CoversClass(Instants::class)]
final class InstantsTest extends TestCase
{
    #[Test]
    public function aNativeTimeBecomesTheSameInstant(): void
    {
        $instant = Instants::fromNative(new DateTimeImmutable('2026-01-01T00:00:00.123456Z'));

        self::assertSame(1_767_225_600, $instant->getEpochSecond());
        self::assertSame(123_456_000, $instant->getNano());
    }

    #[Test]
    public function theTimezoneDoesNotChangeTheInstant(): void
    {
        $instant = Instants::fromNative(new DateTimeImmutable('2026-01-01T01:00:00.000000+01:00'));

        self::assertSame(1_767_225_600, $instant->getEpochSecond());
        self::assertSame(0, $instant->getNano());
    }

    #[Test]
    public function aTimeBefore1970KeepsAPositiveNanoAdjustment(): void
    {
        $instant = Instants::fromNative(new DateTimeImmutable('1969-12-31T23:59:59.500000Z'));

        self::assertSame(-1, $instant->getEpochSecond());
        self::assertSame(500_000_000, $instant->getNano());
    }

    #[Test]
    public function nowReadsTheGivenPsrClock(): void
    {
        $clock = new class implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('@1000.250000');
            }
        };

        $instant = Instants::now($clock);

        self::assertSame(1_000, $instant->getEpochSecond());
        self::assertSame(250_000_000, $instant->getNano());
    }

    #[Test]
    public function anInstantBecomesAUtcNativeTimeAtMicrosecondPrecision(): void
    {
        $native = Instants::toNative(Instant::of(10, 123_456_789));

        self::assertSame('10.123456', $native->format('U.u'));
        self::assertContains($native->getTimezone()->getName(), ['+00:00', 'UTC']);
    }

    #[Test]
    public function anInstantRoundTripsThroughNativeAtMicrosecondPrecision(): void
    {
        $instant = Instants::fromNative(Instants::toNative(Instant::of(10, 123_456_789)));

        self::assertSame(10, $instant->getEpochSecond());
        self::assertSame(123_456_000, $instant->getNano());
    }

    #[Test]
    public function aWholeSecondInstantPadsItsMicroseconds(): void
    {
        $native = Instants::toNative(Instant::of(10, 1_000));

        self::assertSame('10.000001', $native->format('U.u'));
    }

    #[Test]
    public function anInstantBefore1970BecomesTheSameNativeTime(): void
    {
        $native = Instants::toNative(Instant::of(-1, 500_000_000));

        self::assertSame('1969-12-31T23:59:59.500000', $native->format('Y-m-d\\TH:i:s.u'));
        self::assertSame(-1, $native->getTimestamp());
    }
}
