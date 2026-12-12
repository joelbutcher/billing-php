<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

/**
 * Where an order-settlement saga is in its order's life. Stored in process state, so each
 * backing value is permanent. Read a stored phase back with {@see self::from()}: a case may be
 * added in a minor release, and a hand-written map of the values would reject it.
 */
enum SettlementPhase: string
{
    /**
     * This process owns remainder collection. Whether you have suspended it is kept apart from
     * the phase, in {@see OrderSettlementState::$suspended}, so it survives an advance landing.
     */
    case Collecting = 'collecting';

    /** A lender's advance landed; waiting for `billing.order.marked_paid` to confirm Allocation settled the order. */
    case AwaitingAllocation = 'awaiting_allocation';

    /**
     * The payment deadline fired and the order has been told to expire, but `billing.order.expired` has
     * not arrived. Collection is over (no balance draw, no fallback request, and a suspension
     * stands nothing down), but payments naming the order are still followed: the order refuses the
     * expiry if it was paid a moment earlier, and the late `billing.order.marked_paid` then moves the
     * process to {@see self::Paid}.
     */
    case Expiring = 'expiring';

    /**
     * The order has been marked paid. Collection is over (no deadline, no balance draw, no
     * fallback request), but one-shot payments naming the order are still followed and
     * allocated, because a chargeback or money going back to a lender can take funding back after this
     * point. The process stays here if the order later falls back to partially paid or unpaid.
     */
    case Paid = 'paid';

    /**
     * The order can no longer need money (completed, refunded, partially refunded, expired, or
     * placed at zero), so the process reacts to nothing further.
     */
    case Complete = 'complete';
}
