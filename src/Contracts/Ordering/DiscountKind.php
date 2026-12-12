<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ordering;

/**
 * The shape of a discount snapshot: a percentage of the line/order or a fixed
 * money amount. The maths is frozen at draft time into an applied money amount;
 * this only records how that amount was originally derived.
 */
enum DiscountKind: string
{
    case Percentage = 'percentage';
    case Fixed = 'fixed';
}
