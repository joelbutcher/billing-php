<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ordering;

enum OrderState: string
{
    case Drafted = 'drafted';
    case Placed = 'placed';
    case PartiallyPaid = 'partially_paid';
    case Paid = 'paid';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
    case PartiallyRefunded = 'partially_refunded';
    case Refunded = 'refunded';
    case Completed = 'completed';

    /**
     * A live order is one settlement can still act on: placed, or part-paid and awaiting the rest.
     * Every other state is an outcome, and settlement has nothing left to do with it.
     */
    public function isLive(): bool
    {
        return $this === self::Placed || $this === self::PartiallyPaid;
    }
}
