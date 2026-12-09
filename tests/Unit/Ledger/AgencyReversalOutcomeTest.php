<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\AgencyReversalOutcome;
use JoelButcher\Billing\Contracts\Ledger\AgencyReversalSplit;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Shared\Provider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AgencyReversalOutcome::class)]
final class AgencyReversalOutcomeTest extends TestCase
{
    #[Test]
    public function aNewlyRecordedReversalIsNoRedelivery(): void
    {
        $split = self::split();
        $outcome = AgencyReversalOutcome::recorded($split);

        self::assertFalse($outcome->isRedelivery());
        self::assertSame($split, $outcome->split);
    }

    #[Test]
    public function aRedeliveryCarriesTheSplitRecordedTheFirstTime(): void
    {
        $split = self::split();
        $outcome = AgencyReversalOutcome::redelivered($split);

        self::assertTrue($outcome->isRedelivery());
        self::assertSame($split, $outcome->split);
    }

    private static function split(): AgencyReversalSplit
    {
        return new AgencyReversalSplit(
            TransactionId::fromString('txn-1'),
            Provider::fromString('acme'),
            Money::of('1.00', 'GBP'),
            Money::zero('GBP'),
            Money::zero('GBP'),
        );
    }
}
