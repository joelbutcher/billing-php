<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

enum AgencyReversalRejectionReason: string
{
    /** The reversal's amount net of tax is more than the placement has left to give back. */
    case NetExceedsRemaining = 'net_exceeds_remaining';

    /** The reversal relieves more of a tax code than the placement has left of it. */
    case TaxExceedsRemaining = 'tax_exceeds_remaining';
}
