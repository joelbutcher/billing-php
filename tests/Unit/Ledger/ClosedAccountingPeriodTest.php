<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Ledger\ClosedAccountingPeriod;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ClosedAccountingPeriod::class)]
final class ClosedAccountingPeriodTest extends TestCase
{
    private const int JANUARY_ENDS = 1_769_904_000; // 2026-02-01T00:00:00Z
    private const int MID_JANUARY = 1_768_435_200; // 2026-01-15T00:00:00Z

    #[Test]
    public function itCarriesBothInstantsTheCallerNeedsToReDateTheFact(): void
    {
        // closedThrough is the whole reason this is a value: it is exactly the
        // information a caller needs to pick an open period to post into.
        $refusal = new ClosedAccountingPeriod(Instant::of(self::MID_JANUARY), Instant::of(self::JANUARY_ENDS));

        self::assertTrue($refusal->occurredAt->isEqualTo(Instant::of(self::MID_JANUARY)));
        self::assertTrue($refusal->closedThrough->isEqualTo(Instant::of(self::JANUARY_ENDS)));
    }

    #[Test]
    public function itNamesBothTheBoundaryAndTheDateThatFellBehindIt(): void
    {
        $refusal = new ClosedAccountingPeriod(Instant::of(self::MID_JANUARY), Instant::of(self::JANUARY_ENDS));

        self::assertSame(
            'The ledger is closed through 2026-02-01T00:00Z and cannot accept an entry dated 2026-01-15T00:00Z.',
            $refusal->message(),
        );
    }
}
