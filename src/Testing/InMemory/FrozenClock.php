<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Testing\InMemory;

use Brick\DateTime\Duration;
use Brick\DateTime\Instant;
use DateTimeImmutable;
use JoelButcher\Billing\Core\Shared\Instants;
use Psr\Clock\ClockInterface;

/**
 * A PSR-20 clock that never moves on its own: it reports exactly the time it was
 * frozen at until a test {@see self::set()}s or {@see self::advance()}s it. The
 * determinism every deadline, expiry and ack-timestamp assertion relies on.
 *
 * Give the same instance to EventSauce's `DefaultHeadersDecorator` and to whatever
 * stamps your commands, so the time of recording and the domain's timestamps agree.
 *
 * {@see self::now()} is microsecond-precise, as every PSR-20 clock is. Use
 * {@see self::instant()} to read back the exact {@see Instant} the clock holds.
 */
final class FrozenClock implements ClockInterface
{
    private Instant $now;

    public function __construct(?Instant $now = null)
    {
        $this->now = $now ?? Instant::of(0);
    }

    /**
     * The frozen time in UTC, with any nanoseconds below one microsecond truncated.
     */
    public function now(): DateTimeImmutable
    {
        return Instants::toNative($this->now);
    }

    /**
     * The exact instant the clock holds, nanoseconds included.
     */
    public function instant(): Instant
    {
        return $this->now;
    }

    public function set(Instant $now): void
    {
        $this->now = $now;
    }

    public function advance(Duration $duration): void
    {
        $this->now = $this->now->plus($duration);
    }
}
