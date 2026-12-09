<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process;

use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;

/**
 * How a lender advance is named as a funding source.
 *
 * Keyed on the advance's own stream, and that is load-bearing. `billing.lender_advance.funded`
 * carries the lender's reference for the advance and each return carries a different one,
 * so a source keyed on either event's own reference could not be matched by the other —
 * and Allocation bounds a reversal by *that source's* own net, so the saga reversing a
 * return would be unable to name the money it must undo. The advance is the one identity
 * every one of its events shares.
 *
 * Shared by every saga that moves an advance so they cannot drift apart on it; drift here
 * would silently produce a return that reverses nothing.
 */
final class LenderAdvanceSource
{
    public static function of(LenderAdvanceId $advance): FundingSourceRef
    {
        return FundingSourceRef::lenderAdvance($advance->value);
    }
}
