<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Financing;

/**
 * The way a lender statement and the ledger disagree. Backing values are stable wire
 * identifiers, so a case may be added but never renamed.
 */
enum LenderStatementDiscrepancyKind: string
{
    /** A statement line settles a lender resource no known Transaction accounts for. */
    case UnmatchedLine = 'unmatched_line';

    /** A statement line whose reference is known but whose amount differs from the known facts' sum. */
    case AmountMismatch = 'amount_mismatch';

    /** The statement's net does not equal the sum of its own lines. */
    case NetMismatch = 'net_mismatch';
}
