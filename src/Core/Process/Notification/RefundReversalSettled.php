<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process\Notification;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Refunds\RefundId;

/**
 * A refund the provider reversed after it had succeeded has been accounted for: the money
 * is back with the merchant, and the allocation the refund took out has been offered back
 * to the order.
 *
 * `$restored` is what the order took back; recompute its paid state, since it can move
 * from refunded to paid or partially paid. `$excess` is what the order no longer had room
 * for (it was paid another way meanwhile, or ended) and was recorded as an overpayment.
 * The refund is no longer a refund: take it out of the already-refunded total you supply
 * to `ChargeRefundability`. The customer is still owed the money, so decide how to pay
 * them.
 *
 * Both amounts are zero when the refund's reversal had nothing to take out in the first
 * place.
 */
final readonly class RefundReversalSettled
{
    public function __construct(
        public RefundId $refund,
        public OrderId $order,
        public Money $restored,
        public Money $excess,
        public Instant $reversedAt,
    ) {}
}
