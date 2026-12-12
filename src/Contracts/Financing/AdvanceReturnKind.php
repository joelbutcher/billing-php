<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Financing;

/**
 * Why money went back to the lender out of an advance. The backing values are
 * stored in saga state, so a case may be added but never renamed.
 *
 * They look the same to the allocation: each takes back what the advance paid
 * towards its orders. The first two mean opposite things for the order. A clawback leaves
 * the sale standing, so the customer still owes what the lender took back. A
 * refund to the lender undoes the sale, so what went back counts towards the
 * order's refunded total. An early ending is both at once, split by the lender's figures.
 */
enum AdvanceReturnKind: string
{
    /** The lender took its money back; the sale stands and the customer still owes it. */
    case Clawback = 'clawback';

    /** The sale was undone and the advance given back to the lender. */
    case RefundToLender = 'refund_to_lender';

    /**
     * The lender ended the agreement early and took back one figure: part of it undoes the
     * sale, as a refund to the lender does, and the rest is owed again by the customer, as
     * after a clawback.
     */
    case EarlyEnding = 'early_ending';
}
