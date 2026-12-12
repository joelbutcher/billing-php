<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Settlement;

use JoelButcher\Billing\Core\Settlement\Event\SettlementDiscrepancyDetected;
use JoelButcher\Billing\Core\Settlement\Event\SettlementFeeRecorded;
use JoelButcher\Billing\Core\Settlement\Event\SettlementLineMatched;
use JoelButcher\Billing\Core\Settlement\Event\SettlementPayoutRecorded;
use JoelButcher\Billing\Core\Settlement\Event\SettlementReportIngested;
use JoelButcher\Billing\Core\Settlement\SettlementEventNames;
use JoelButcher\Billing\Core\Shared\EventNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(SettlementEventNames::class)]
final class SettlementEventNamesTest extends TestCase
{
    #[Test]
    public function itMapsEverySettlementEventToItsStableName(): void
    {
        self::assertSame(
            [
                SettlementReportIngested::class => 'billing.settlement.report_ingested',
                SettlementLineMatched::class => 'billing.settlement.line_matched',
                SettlementFeeRecorded::class => 'billing.settlement.fee_recorded',
                SettlementPayoutRecorded::class => 'billing.settlement.payout_recorded',
                SettlementDiscrepancyDetected::class => 'billing.settlement.discrepancy_detected',
            ],
            SettlementEventNames::MAP,
        );
    }

    #[Test]
    public function theMapMergesCleanlyIntoTheSharedInflector(): void
    {
        $merged = EventNames::merge(SettlementEventNames::MAP);

        self::assertSame('billing.settlement.report_ingested', $merged[SettlementReportIngested::class]);
        self::assertSame('billing.settlement.line_matched', $merged[SettlementLineMatched::class]);
        self::assertSame('billing.settlement.fee_recorded', $merged[SettlementFeeRecorded::class]);
        self::assertSame('billing.settlement.payout_recorded', $merged[SettlementPayoutRecorded::class]);
        self::assertSame('billing.settlement.discrepancy_detected', $merged[SettlementDiscrepancyDetected::class]);
    }
}
