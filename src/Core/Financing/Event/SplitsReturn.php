<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing\Event;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Financing\EndingReason;

/**
 * A return to the lender that is part refund and part clawback: of everything it gives back,
 * {@see self::undone()} undoes the sale and the rest is owed again by the customer. The return
 * saga reads both through this interface, so it never needs the concrete event to report them.
 */
interface SplitsReturn
{
    /** The part of what went back that undoes the sale; zero when none of it does. */
    public function undone(): Money;

    /** Why the agreement ended, as you stated it. */
    public function reason(): EndingReason;
}
