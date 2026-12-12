<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Refunds;

enum RefundRejectionReason: string
{
    /** The amount is non-positive or would take cumulative refunds beyond the captured amount. */
    case ExceedsRefundable = 'exceeds_refundable';

    /**
     * The tax the refund states cannot be relieved against the line it reverses: no
     * position was given, or the refund's net or tax does not fit that position.
     */
    case TaxExceedsRelievable = 'tax_exceeds_relievable';
}
