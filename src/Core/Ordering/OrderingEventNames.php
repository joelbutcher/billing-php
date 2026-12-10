<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering;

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

/**
 * The explicit event-name map for the Ordering context. Serialized names follow
 * the stable `billing.order.*` convention and are wire/storage identifiers: renaming a
 * PHP class must never change them, and changing a name here would orphan every
 * stored event that carries it. Add a new event rather than renaming one. Merged
 * into the EventSauce inflector via {@see \JoelButcher\Billing\Core\Shared\EventNames}.
 */
final class OrderingEventNames
{
    /**
     * @var array<class-string, non-empty-string>
     */
    public const array MAP = [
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
    ];
}
