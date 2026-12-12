<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\CustomerBalance;

/**
 * Why an order's claim on a balance was released. Stored as `reason` on
 * `billing.balance.shortfall_released`, so a case may be added but never renamed.
 *
 * A release closes the instruction to settle the order's receivable from credit; it
 * never settles or forgives the receivable itself, which the ledger still holds. A
 * receivable you give up is written off instead (`billing.balance.shortfall_written_off`).
 */
enum ShortfallReleaseReason: string
{
    /** The order was paid by money other than this balance. */
    case PaidElsewhere = 'paid_elsewhere';

    /** Other money reached the order, so the claim no longer measures what it needs. */
    case Superseded = 'superseded';

    /** The balance does not settle shortfalls from credit, so it holds no claim for later credit. */
    case OptedOut = 'opted_out';

    /**
     * The order is final (completed, refunded, expired or cancelled) and will take no more money.
     * The order settlement saga never sends it: a final order's claim with something outstanding
     * stays open until it is written off. Use it when you release a claim yourself for that reason.
     */
    case OrderFinal = 'order_final';
}
