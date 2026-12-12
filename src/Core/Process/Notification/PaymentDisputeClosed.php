<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process\Notification;

use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\PaymentId;

/**
 * One dispute episode is over and the money has finished moving.
 *
 * The outcome is the point of the notification, not decoration: a win means the
 * reversal has been undone and the obligation is funded again, a loss means it is
 * still short and whatever the consumer suspended on the chargeback should stay
 * suspended.
 */
final readonly class PaymentDisputeClosed
{
    /**
     * @param list<OrderId> $orders the orders whose Allocation streams confirmed a reversal
     * @param non-empty-string $gatewayEventId the scheme's own identity for the resolution
     */
    public function __construct(
        public PaymentId $payment,
        public array $orders,
        public string $gatewayEventId,
        public DisputeOutcome $outcome,
    ) {}
}
