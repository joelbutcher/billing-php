<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process\Notification;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Refunds\RefundId;

/**
 * A refund has been paid out by the gateway and the allocation it undoes has been
 * reversed — the point at which the order's money position genuinely reflects the refund.
 *
 * Raised only once the Allocation stream has acknowledged the reversal, for the same reason
 * {@see PaymentChargedBack} is: the order rolls back toward `PartiallyPaid` through
 * Allocation, and telling a consumer the refund is done before that has landed
 * would have it act on a position the ledger does not yet agree with.
 *
 * When the charge had less still allocated than the refund paid out — because a chargeback
 * or an earlier refund already reversed part of it — {@see $reversed} is less than
 * {@see $refunded} and {@see self::shortfall()} is the difference. That gap is worth
 * surfacing rather than hiding: it means money left the business that no allocation was
 * answering for.
 */
final readonly class RefundSettled
{
    /**
     * @param Money $refunded what the gateway paid out
     * @param Money $reversed what was actually reversible and reversed
     */
    public function __construct(
        public RefundId $refund,
        public OrderId $order,
        public Money $refunded,
        public Money $reversed,
        public Instant $paidOutAt,
    ) {}

    /** The part of the refund that no allocation could absorb. */
    public function shortfall(): Money
    {
        return $this->refunded->minus($this->reversed);
    }
}
