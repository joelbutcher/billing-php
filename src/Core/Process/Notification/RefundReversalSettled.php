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
 * The refund is no longer a refund: take `$refunded`, what it was for, out of your
 * running refunded total and out of the already-refunded total you supply to
 * `ChargeRefundability`. Then recompute the order's paid state, since it can move from
 * refunded to paid or partially paid. `$restored` is what the order took back, and
 * `$excess` what it no longer had room for (it was paid another way meanwhile, or ended)
 * and was recorded as an overpayment. The customer is still owed the money, so decide
 * how to pay them.
 *
 * `$restored` and `$excess` together are what the refund's own reversal took out of the
 * allocation, which can be less than `$refunded`, and are both zero when it took out
 * nothing.
 */
final readonly class RefundReversalSettled
{
    public function __construct(
        public RefundId $refund,
        public OrderId $order,
        public Money $refunded,
        public Money $restored,
        public Money $excess,
        public Instant $reversedAt,
    ) {}
}
