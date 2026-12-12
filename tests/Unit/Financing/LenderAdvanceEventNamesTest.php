<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Financing;

use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceClawbackRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceCommissionClawbackRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceCommissionRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceEndedEarly;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceFunded;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceRefundedToLender;
use JoelButcher\Billing\Core\Financing\LenderAdvanceEventNames;
use JoelButcher\Billing\Core\Shared\EventNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(LenderAdvanceEventNames::class)]
final class LenderAdvanceEventNamesTest extends TestCase
{
    #[Test]
    public function itMapsEveryLenderAdvanceEventToItsStableSerializedName(): void
    {
        self::assertSame(
            [
                LenderAdvanceFunded::class => 'billing.lender_advance.funded',
                LenderAdvanceCommissionRecorded::class => 'billing.lender_advance.commission_recorded',
                LenderAdvanceCommissionClawbackRecorded::class => 'billing.lender_advance.commission_clawback_recorded',
                LenderAdvanceClawbackRecorded::class => 'billing.lender_advance.clawback_recorded',
                LenderAdvanceRefundedToLender::class => 'billing.lender_advance.refunded_to_lender',
                LenderAdvanceEndedEarly::class => 'billing.lender_advance.ended_early',
            ],
            LenderAdvanceEventNames::MAP,
        );
    }

    #[Test]
    public function theMapMergesCleanlyThroughTheSharedEventNamesValidator(): void
    {
        self::assertSame(LenderAdvanceEventNames::MAP, EventNames::merge(LenderAdvanceEventNames::MAP));
    }
}
