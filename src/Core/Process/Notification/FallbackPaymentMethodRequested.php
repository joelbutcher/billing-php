<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process\Notification;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\OrderId;

/**
 * A way of paying fell through before the money it was meant to bring moved, and
 * the customer needs another one — the business hook every collection dead end
 * fires, because from the customer's side these are all the same event:
 *
 * - a one-shot or authorize-then-capture payment was declined, or the gateway
 *   reported its authorization expired with nothing captured while collection
 *   was still open (a lapse of the saga's own window raises nothing);
 * - a direct-debit collection was rejected by the scheme before it confirmed;
 * - a balance draw covered less than it was offered.
 *
 * The core deliberately stops here. Which fallback method to offer, whether to
 * email the customer, whether to refund a deposit instead: all consumer policy.
 * What the core guarantees is that the hook fires once per dead end, dated by the
 * fact that caused it.
 *
 * {@see $amountDue} is the amount the failed route was meant to cover: the order's
 * frozen total when a one-shot payment is declined, the
 * payment's expected amount for an authorization or direct debit, and the
 * uncovered part for a short balance draw. It is never an outstanding balance — money already allocated stays
 * allocated — so derive what is actually left from Allocation, the one authority
 * on that.
 */
final readonly class FallbackPaymentMethodRequested
{
    public function __construct(
        public OrderId $order,
        public Money $amountDue,
        public Instant $requestedAt,
    ) {}
}
