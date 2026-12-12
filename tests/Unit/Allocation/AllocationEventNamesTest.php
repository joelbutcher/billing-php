<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Allocation;

use JoelButcher\Billing\Core\Allocation\AllocationEventNames;
use JoelButcher\Billing\Core\Allocation\Event\AllocationClosed;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOpened;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOverpaymentDetected;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use JoelButcher\Billing\Core\Allocation\Event\AllocationReversed;
use JoelButcher\Billing\Core\Shared\EventNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AllocationEventNames::class)]
final class AllocationEventNamesTest extends TestCase
{
    #[Test]
    public function itMapsEveryAllocationEventToItsStableName(): void
    {
        self::assertSame(
            [
                AllocationOpened::class => 'billing.allocation.opened',
                AllocationRecorded::class => 'billing.allocation.recorded',
                AllocationReversed::class => 'billing.allocation.reversed',
                AllocationOverpaymentDetected::class => 'billing.allocation.overpayment_detected',
                AllocationClosed::class => 'billing.allocation.closed',
            ],
            AllocationEventNames::MAP,
        );
    }

    #[Test]
    public function theMapMergesCleanlyIntoTheSharedInflector(): void
    {
        $merged = EventNames::merge(AllocationEventNames::MAP);

        self::assertSame('billing.allocation.opened', $merged[AllocationOpened::class]);
        self::assertSame('billing.allocation.recorded', $merged[AllocationRecorded::class]);
        self::assertSame('billing.allocation.reversed', $merged[AllocationReversed::class]);
        self::assertSame('billing.allocation.overpayment_detected', $merged[AllocationOverpaymentDetected::class]);
        self::assertSame('billing.allocation.closed', $merged[AllocationClosed::class]);
    }
}
