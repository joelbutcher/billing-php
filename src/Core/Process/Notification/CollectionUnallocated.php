<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process\Notification;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;

/**
 * A direct debit collection confirmed, but the read side could not say which allocation
 * its order's money goes to, so nothing was allocated.
 *
 * The money has reached the merchant all the same, so it is raised here rather than
 * dropped. The collection process stays open: a redelivery of the confirmation that your
 * `ObligationTargetResolver` can answer is still allocated. This usually means the
 * resolver stopped answering for the order, often because the order ended. It must keep
 * answering for a cancelled or expired order, whose allocation closes and records late
 * money as an overpayment.
 *
 * Raised each time a confirmation cannot be placed, at `$raisedAt`, the instant the
 * confirmation was recorded.
 */
final readonly class CollectionUnallocated
{
    public function __construct(
        public PaymentId $payment,
        public OrderId $order,
        public Money $amount,
        public Instant $raisedAt,
    ) {}
}
