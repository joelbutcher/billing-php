<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering;

use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use Psl\Vec;

/**
 * Decides what a priced-but-not-yet-frozen set of totals means at placement.
 *
 * Nobody can owe a negative amount. That does not mean every document with a
 * negative net is refused: a downgrade credit that exceeds its cycle charge is an
 * ordinary SaaS event, usually answered by issuing the excess as customer credit
 * rather than by rejecting the invoice, and a retail return credit note is
 * negative from end to end.
 *
 * So a *corrective* document ({@see OrderOrigin::isCorrective()}) that nets below
 * zero places at zero and raises the excess as credit. That credit never exceeds
 * what the credit lines return, because placement first refuses a discount larger
 * than the charges it discounts ({@see OrderPricing::assertDiscountsWithinCharges()}).
 * A document that originates
 * a fresh commitment has nothing to correct, so a negative net there is a pricing
 * defect and is refused rather than quietly converted into money owed to the
 * customer.
 *
 * ## Where the tax goes
 *
 * The document's totals are split, never discarded: what placement freezes plus
 * the credit it raises is always exactly the document, per tax code. Which side
 * carries the codes depends on one question: would the credit's net of tax point
 * the opposite way to its gross?
 *
 * Ordinarily the credit carries every code. The placement freezes zero totals
 * with no codes and the credit is the document's totals negated — gross owed
 * back, and per code the tax inside that credit, positive where it is tax to
 * relieve. The obligation is zero, so none of the tax belongs to it; all of it —
 * the relief on the credit lines and any output tax on a charge line the credit
 * outweighed — travels on the credit and is relieved when the credit is disposed
 * of. A code can be negative on the credit: a charge line's output tax the credit
 * outweighed is still owed, so it reads as tax to *raise*. The sign is a fact of
 * the document, exactly as it is on `billing.order.placed`.
 *
 * The exception is a credit whose own net of tax would be negative: it relieves
 * more tax than it is worth, because a taxed credit line outweighs an untaxed
 * (exempt) charge in tax but not in value. An exempt £110 charge against a
 * standard-rated £120 credit carrying £20 tax nets to -£10, of which -£20 is tax:
 * the honest accounting relieves £20 of tax, earns £10 of revenue and owes the
 * customer £10. That is an ordinary mixed proration, not a defect, so it is not
 * refused. Instead the zero placement keeps the document's codes (gross zero,
 * every code as priced, a net of tax that is necessarily positive) and the credit
 * is the gross excess, untaxed. {@see \JoelButcher\Billing\Core\Ledger\PlacementEntry}
 * posts such a placement as `Dr tax_liability:{code} / Cr revenue`, as it does
 * the exact-zero document beside it; you then dispose of an untaxed credit
 * (`Dr credit_notes / Cr` the customer), and revenue net of the credit note comes
 * to the £10.
 *
 * Both halves agree at their edges, so no accepted document has its tax dropped
 * or jumped:
 *
 * - at gross exactly zero the document places as priced, codes and all — the
 *   same placement the keep-the-codes branch freezes a penny below it;
 * - at a credit net of exactly zero (gross equal to the relief), the credit
 *   carries the codes and the posting you owe is pure tax relief; a penny further
 *   and the placement relieves the same tax through its own entry while your
 *   credit posting moves the remaining gross against revenue. The ledger after
 *   both postings is the same either side of the line; only which event names the
 *   tax changes, and both name all of it.
 *
 * The keep-the-codes placement always clears
 * {@see OrderPricing::assertTaxDoesNotExceedTheAmountDue()}: its gross is zero and
 * its codes sum below zero, so its net is positive. The mirror case on the other
 * side of zero is still refused there: a non-negative gross whose net of tax is
 * negative (a taxed charge outweighing an exempt credit to exactly nothing),
 * because a placement entry cannot post a negative net to revenue.
 */
final class OrderNettingPolicy
{
    /**
     * Split the priced totals into what placement freezes and what is owed back.
     *
     * @throws DomainException when a fresh sale nets below zero
     */
    public static function split(OrderOrigin $origin, OrderTotals $totals): PlacementPricing
    {
        $amountDue = $totals->amountDue;

        if (!$amountDue->isNegative()) {
            return new PlacementPricing($totals, self::nothing($amountDue));
        }

        if (!$origin->isCorrective()) {
            throw new DomainException('An order cannot be placed with a negative amount due.');
        }

        $credit = new OrderTotals($amountDue->negated(), Vec\map(
            $totals->taxes,
            static fn(TaxTotal $tax): TaxTotal => new TaxTotal($tax->code, $tax->amount->negated()),
        ));

        if (!$credit->netOfTax()->isNegative()) {
            return new PlacementPricing(self::nothing($amountDue), $credit);
        }

        // The credit would relieve more tax than it is worth, so the relief stays on
        // the placement, whose entry posts it, and the credit is the untaxed gross.
        return new PlacementPricing(
            new OrderTotals(self::zero($amountDue), $totals->taxes),
            new OrderTotals($credit->amountDue, []),
        );
    }

    private static function nothing(Money $like): OrderTotals
    {
        return new OrderTotals(self::zero($like), []);
    }

    private static function zero(Money $like): Money
    {
        return Money::zero($like->getCurrency(), $like->getContext());
    }
}
