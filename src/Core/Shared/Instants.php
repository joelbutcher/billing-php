<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Shared;

use Brick\DateTime\Instant;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Psl\Math;
use Psl\Str;
use Psl\Type;
use Psr\Clock\ClockInterface;

/**
 * Converts between PHP's native times, which a PSR-20 clock returns, and the
 * {@see Instant}s the domain works in.
 *
 * Read the current time with `Instants::now($clock)` rather than converting a
 * `DateTimeImmutable` by hand. The timezone of a native time never changes the
 * instant it describes, and times before 1970 convert exactly.
 *
 * Native times carry microseconds, so {@see self::toNative()} truncates any
 * nanoseconds below one microsecond. Converting the other way is exact.
 */
final class Instants
{
    public static function now(ClockInterface $clock): Instant
    {
        return self::fromNative($clock->now());
    }

    public static function fromNative(DateTimeInterface $dateTime): Instant
    {
        return Instant::of($dateTime->getTimestamp(), Type\int()->coerce($dateTime->format('u')) * 1_000);
    }

    /**
     * The same moment as a UTC `DateTimeImmutable`, truncated to microseconds.
     */
    public static function toNative(Instant $instant): DateTimeImmutable
    {
        return Type\instance_of(DateTimeImmutable::class)
            ->assert(DateTimeImmutable::createFromFormat(
                'U.u',
                Str\format('%d.%06d', $instant->getEpochSecond(), Math\div($instant->getNano(), 1_000)),
                new DateTimeZone('UTC'),
            ));
    }
}
