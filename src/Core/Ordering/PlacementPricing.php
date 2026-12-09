<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering;

use JoelButcher\Billing\Contracts\Ordering\OrderTotals;

/**
 * What placement froze: the obligation the customer owes — decomposed the way the
 * Ledger has to post it ({@see OrderTotals}) — and, separately, any value the
 * document owes back to *them*.
 *
 * The two are not one signed number. An obligation is never negative, so a
 * corrective document that nets below zero produces totals of zero plus an excess
 * owed back, and those are different facts with different destinations: one
 * becomes `billing.order.placed`, the other `billing.order.netted_to_credit` and, downstream, a
 * credit on the customer balance ({@see OrderNettingPolicy}).
 *
 * **The excess carries its tax.** {@see $creditExcess} is an {@see OrderTotals}
 * read from the customer's side: `amountDue` is the gross owed back, `taxes` is
 * the tax inside that credit per code — positive where it is output tax to
 * relieve, negative where a charge line's tax the credit outweighed is still
 * owed — and `netOfTax()` is the revenue the credit reverses. Together with
 * {@see $totals} it is exactly the document's per-code tax, so nothing priced is
 * dropped at the zero boundary. Each code sits on exactly one side: ordinarily
 * the credit, but the placement when the credit would relieve more tax than it
 * is worth ({@see OrderNettingPolicy} has the reasoning), in which case the
 * placement entry posts the relief and the excess is untaxed.
 *
 * The excess's own tax is relieved when the credit is disposed of: the
 * credit-note fact built from `billing.order.netted_to_credit` carries `taxes`, and the
 * default posting policy debits `tax_liability:{code}` for them — see
 * {@see \JoelButcher\Billing\Contracts\Ledger\PlacementPolicy}.
 */
final readonly class PlacementPricing
{
    public function __construct(
        public OrderTotals $totals,
        public OrderTotals $creditExcess,
    ) {}

    /**
     * Whether this placement owes the customer anything back. Zero excess is the
     * ordinary case and the exact-zero boundary alike: an invoice whose credits
     * cancel its charges owes nothing and is owed nothing.
     */
    public function netsToCredit(): bool
    {
        return $this->creditExcess->amountDue->isPositive();
    }
}
