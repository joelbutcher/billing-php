<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\AccountingPeriod;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AccountingPeriod::class)]
final class AccountingPeriodTest extends TestCase
{
    private const int AUGUST_ENDS = 1_756_684_800; // 2025-09-01T00:00:00Z

    #[Test]
    public function itCarriesALabelAndTheInstantItCloses(): void
    {
        $period = new AccountingPeriod('2025-08', Instant::of(self::AUGUST_ENDS));

        self::assertSame('2025-08', $period->label);
        self::assertTrue($period->closesAt->isEqualTo(Instant::of(self::AUGUST_ENDS)));
    }

    #[Test]
    public function theClosingInstantIsExclusiveSoAdjacentPeriodsCannotBothClaimIt(): void
    {
        // Half-open by design: an entry stamped exactly at the boundary belongs to
        // the period that starts there, not the one that ends there. Anything else
        // makes an entry's period depend on which end you ask from.
        $period = new AccountingPeriod('2025-08', Instant::of(self::AUGUST_ENDS));

        self::assertTrue($period->isOpenTo(Instant::of(self::AUGUST_ENDS - 1)));
        self::assertFalse($period->isOpenTo(Instant::of(self::AUGUST_ENDS)));
        self::assertFalse($period->isOpenTo(Instant::of(self::AUGUST_ENDS + 1)));
    }

    #[Test]
    public function isOpenToSaysNothingAboutHowLongAgoAnInstantWasBecauseOnlyTheEndIsCarried(): void
    {
        // The class carries no start, by design (see the class docblock), so an
        // instant from years before this period even began is just as "open to"
        // as one from the day before the close — isOpenTo() is a close-boundary
        // check, not a membership test.
        $period = new AccountingPeriod('2025-08', Instant::of(self::AUGUST_ENDS));

        self::assertTrue($period->isOpenTo(Instant::of(0)));
    }

    #[Test]
    public function itRejectsAnEmptyLabelBecauseAClosedPeriodMustBeNameableInAReport(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An accounting period label cannot be empty.');

        new AccountingPeriod('', Instant::of(self::AUGUST_ENDS));
    }
}
