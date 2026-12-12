<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use JoelButcher\Billing\Core\Ordering\Event\OrderCancelled;
use JoelButcher\Billing\Core\Ordering\Event\OrderCompleted;
use JoelButcher\Billing\Core\Ordering\Event\OrderCreditLineAdded;
use JoelButcher\Billing\Core\Ordering\Event\OrderDiscountApplied;
use JoelButcher\Billing\Core\Ordering\Event\OrderDrafted;
use JoelButcher\Billing\Core\Ordering\Event\OrderExpired;
use JoelButcher\Billing\Core\Ordering\Event\OrderLineAdded;
use JoelButcher\Billing\Core\Ordering\Event\OrderLineAdjusted;
use JoelButcher\Billing\Core\Ordering\Event\OrderLineCredited;
use JoelButcher\Billing\Core\Ordering\Event\OrderLineRemoved;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedPaid;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedPartiallyPaid;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedPartiallyRefunded;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedRefunded;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedUnpaid;
use JoelButcher\Billing\Core\Ordering\Event\OrderNettedToCredit;
use JoelButcher\Billing\Core\Ordering\Event\OrderPaymentDeadlineSet;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Core\Ordering\Event\OrderSettlementResumed;
use JoelButcher\Billing\Core\Ordering\Event\OrderSettlementSuspended;
use JoelButcher\Billing\Core\Ordering\OrderingEventNames;
use JoelButcher\Billing\Core\Shared\EventNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Dict;

#[CoversClass(OrderingEventNames::class)]
final class OrderingEventNamesTest extends TestCase
{
    #[Test]
    public function itMapsEveryOrderingEventToItsStableSerializedName(): void
    {
        self::assertSame(
            [
                OrderDrafted::class => 'billing.order.drafted',
                OrderLineAdded::class => 'billing.order.line_added',
                OrderCreditLineAdded::class => 'billing.order.credit_line_added',
                OrderLineRemoved::class => 'billing.order.line_removed',
                OrderLineAdjusted::class => 'billing.order.line_adjusted',
                OrderDiscountApplied::class => 'billing.order.discount_applied',
                OrderPlaced::class => 'billing.order.placed',
                OrderNettedToCredit::class => 'billing.order.netted_to_credit',
                OrderPaymentDeadlineSet::class => 'billing.order.payment_deadline_set',
                OrderExpired::class => 'billing.order.expired',
                OrderSettlementSuspended::class => 'billing.order.settlement_suspended',
                OrderSettlementResumed::class => 'billing.order.settlement_resumed',
                OrderCancelled::class => 'billing.order.cancelled',
                OrderMarkedPartiallyPaid::class => 'billing.order.marked_partially_paid',
                OrderMarkedPaid::class => 'billing.order.marked_paid',
                OrderMarkedPartiallyRefunded::class => 'billing.order.marked_partially_refunded',
                OrderMarkedRefunded::class => 'billing.order.marked_refunded',
                OrderMarkedUnpaid::class => 'billing.order.marked_unpaid',
                OrderCompleted::class => 'billing.order.completed',
                OrderLineCredited::class => 'billing.order.line_credited',
            ],
            OrderingEventNames::MAP,
        );
    }

    #[Test]
    public function everyOrderingEventIsMappedExactlyOnce(): void
    {
        self::assertCount(20, OrderingEventNames::MAP);
        self::assertCount(20, Dict\unique(OrderingEventNames::MAP));
    }

    #[Test]
    public function theMapMergesCleanlyThroughTheSharedEventNamesValidator(): void
    {
        // EventNames::merge validates the billing.{aggregate}.{event} convention and rejects collisions.
        self::assertSame(OrderingEventNames::MAP, EventNames::merge(OrderingEventNames::MAP));
    }
}
