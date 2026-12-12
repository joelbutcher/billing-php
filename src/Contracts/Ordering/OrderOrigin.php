<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ordering;

/**
 * What kind of document this Order is. The backing values are wire identifiers
 * stored on `billing.order.drafted`, so a case may be added but never renamed.
 *
 * The cases divide into two kinds, and that division — not any single case — is
 * what the domain rules key on ({@see self::isCorrective()}).
 */
enum OrderOrigin: string
{
    /** A basket the customer priced and committed to themselves. */
    case Checkout = 'checkout';

    /** A quote the customer accepted, priced before the commitment. */
    case QuoteAccepted = 'quote_accepted';

    /** A billing-cycle invoice ingested from a subscription, proration and all. */
    case RecurringInvoice = 'recurring_invoice';

    /** A fresh sale keyed in by a human — a phone order, a back-office booking. */
    case Manual = 'manual';

    /**
     * An amendment part-way through a commitment that already exists: a contract amendment,
     * a plan change, a re-rate. Carries the delta, so its lines are routinely of
     * both signs — an additional charge alongside a return of the unused portion.
     */
    case Adjustment = 'adjustment';

    /** A document that only reduces a prior commitment: a retail return, a price reduction. */
    case CreditNote = 'credit_note';

    /**
     * Whether this document restates or reduces a commitment that already exists,
     * rather than originating a fresh one.
     *
     * Only a corrective document may carry negative lines. An amendment that returns money and
     * a retail return credit note are genuinely negative-line documents, and neither
     * is a recurring invoice; a checkout basket has no prior commitment to correct,
     * so a negative line there is a pricing bug rather than a credit, and is refused.
     *
     * The same property decides whether a document may carry a credit line bounded
     * by a {@see CreditableLine} ({@see \JoelButcher\Billing\Core\Ordering\CreditNotePolicy}):
     * a credit reverses something already declared, so only a corrective document
     * may carry one. It also decides what a negative net means at placement: a
     * corrective document places at zero and raises the excess as customer credit,
     * never more than its credit lines return, while a fresh one is refused
     * ({@see \JoelButcher\Billing\Core\Ordering\OrderNettingPolicy}).
     */
    public function isCorrective(): bool
    {
        return match ($this) {
            self::RecurringInvoice, self::Adjustment, self::CreditNote => true,
            self::Checkout, self::QuoteAccepted, self::Manual => false,
        };
    }
}
