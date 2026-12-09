<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Settlement;

/**
 * The way a settlement report and the ledger disagree. Backing values are stable
 * wire identifiers (they appear in serialized `billing.settlement.discrepancy_detected`
 * payloads) — renaming a case must never change its value.
 */
enum SettlementDiscrepancyKind: string
{
    /** A report line settles a charge no known Transaction accounts for. */
    case UnmatchedLine = 'unmatched_line';

    /**
     * A report line settles a charge the ledger DOES account for, but for a
     * different amount — partial capture, FX, a scheme adjustment or a surcharge.
     * The line is matched (the reference is genuine); only the money disagrees.
     */
    case AmountMismatch = 'amount_mismatch';

    /** The declared payout does not equal the lines' gross minus fees. */
    case PayoutMismatch = 'payout_mismatch';

    /**
     * The ledger is carrying a Transaction it considers overdue for settlement, and
     * this report does not settle it either. The ledger → report direction: nothing
     * in the report is wrong, something is missing from it.
     */
    case UnsettledTransaction = 'unsettled_transaction';
}
