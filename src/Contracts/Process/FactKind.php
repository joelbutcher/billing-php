<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

/**
 * Which money bound a saga is asking the read side for. The distinction is not
 * cosmetic: asking the wrong question yields a plausible number that is wrong, and
 * a plan built on it moves the wrong money.
 */
enum FactKind: string
{
    /** How much of the obligation is still unfunded — the bound for distributing money IN. */
    case Outstanding = 'outstanding';

    /**
     * How much ONE funding source allocated to the obligation — the bound for taking
     * money back out. On an order funded by a deposit and an advance together, this is
     * the only figure that bounds a clawback correctly; the obligation's total net
     * would let a lender reclaim the customer's own deposit.
     */
    case AllocatedBySource = 'allocated_by_source';

    case AvailableBalance = 'available_balance';
}
