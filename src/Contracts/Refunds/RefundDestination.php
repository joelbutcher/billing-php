<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Refunds;

/**
 * Where a refund sends the money. Backing values are stable wire/storage
 * identifiers — they appear in the `billing.refund.requested` payload — so renaming a case
 * must never change them.
 *
 * Choose one through {@see RefundRoute}, because a balance destination is
 * meaningless without the balance it names.
 */
enum RefundDestination: string
{
    case Gateway = 'gateway';
    case CustomerBalance = 'customer_balance';
}
