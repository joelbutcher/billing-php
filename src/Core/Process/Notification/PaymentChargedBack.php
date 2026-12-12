<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process\Notification;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;

/**
 * The scheme took a payment's money back, and the allocation it funded has been reversed and
 * acknowledged. If nothing was reversible it is raised immediately with no orders, and
 * {@see shortfall()} carries the whole claim. The dispute itself may still be open;
 * {@see PaymentDisputeClosed} ends it.
 */
final readonly class PaymentChargedBack
{
    /**
     * @param list<OrderId> $orders the orders whose Allocation streams CONFIRMED a reversal —
     *                              never merely the order the payment was for
     * @param Money $disputed what the scheme recorded taking back
     * @param Money $reversed what was actually reversible and reversed
     */
    public function __construct(
        public PaymentId $payment,
        public array $orders,
        public Money $disputed,
        public Money $reversed,
        public Instant $disputedAt,
    ) {}

    /** The part of the scheme's claim that no allocation could absorb. */
    public function shortfall(): Money
    {
        return $this->disputed->minus($this->reversed);
    }
}
