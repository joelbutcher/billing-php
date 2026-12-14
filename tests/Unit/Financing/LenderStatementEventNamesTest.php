<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Financing;

use JoelButcher\Billing\Core\Financing\Event\LenderStatementDiscrepancyDetected;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementIngested;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementLineMatched;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementNetRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementNettedToZero;
use JoelButcher\Billing\Core\Financing\LenderStatementEventNames;
use JoelButcher\Billing\Core\Shared\EventNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(LenderStatementEventNames::class)]
final class LenderStatementEventNamesTest extends TestCase
{
    #[Test]
    public function itMapsEveryLenderStatementEventToItsStableSerializedName(): void
    {
        self::assertSame(
            [
                LenderStatementIngested::class => 'billing.lender_statement.ingested',
                LenderStatementLineMatched::class => 'billing.lender_statement.line_matched',
                LenderStatementDiscrepancyDetected::class => 'billing.lender_statement.discrepancy_detected',
                LenderStatementNetRecorded::class => 'billing.lender_statement.net_recorded',
                LenderStatementNettedToZero::class => 'billing.lender_statement.netted_to_zero',
            ],
            LenderStatementEventNames::MAP,
        );
    }

    #[Test]
    public function theMapMergesCleanlyThroughTheSharedEventNamesValidator(): void
    {
        self::assertSame(LenderStatementEventNames::MAP, EventNames::merge(LenderStatementEventNames::MAP));
    }
}
