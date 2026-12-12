<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Refunds;

use JoelButcher\Billing\Core\Refunds\Event\RefundFailed;
use JoelButcher\Billing\Core\Refunds\Event\RefundRequested;
use JoelButcher\Billing\Core\Refunds\Event\RefundReversed;
use JoelButcher\Billing\Core\Refunds\Event\RefundSubmittedToGateway;
use JoelButcher\Billing\Core\Refunds\Event\RefundSucceeded;
use JoelButcher\Billing\Core\Refunds\RefundsEventNames;
use JoelButcher\Billing\Core\Shared\EventNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Dict;

#[CoversClass(RefundsEventNames::class)]
final class RefundsEventNamesTest extends TestCase
{
    #[Test]
    public function itMapsEveryRefundEventToItsStableSerializedName(): void
    {
        self::assertSame(
            [
                RefundRequested::class => 'billing.refund.requested',
                RefundSubmittedToGateway::class => 'billing.refund.submitted_to_gateway',
                RefundSucceeded::class => 'billing.refund.succeeded',
                RefundFailed::class => 'billing.refund.failed',
                RefundReversed::class => 'billing.refund.reversed',
            ],
            RefundsEventNames::MAP,
        );
    }

    #[Test]
    public function everyRefundEventIsMappedExactlyOnce(): void
    {
        self::assertCount(5, RefundsEventNames::MAP);
        self::assertCount(5, Dict\unique(RefundsEventNames::MAP));
    }

    #[Test]
    public function theMapMergesCleanlyThroughTheSharedEventNamesValidator(): void
    {
        self::assertSame(RefundsEventNames::MAP, EventNames::merge(RefundsEventNames::MAP));
    }
}
