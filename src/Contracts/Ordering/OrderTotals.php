<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ordering;

use Brick\Money\Money;
use InvalidArgumentException;
use Psl\Iter;

/**
 * What an order comes to, decomposed the way the Ledger has to post it: the
 * gross {@see $amountDue} the customer owes, the tax inside it totalled per code
 * ({@see $taxes}), and — by subtraction — the {@see netOfTax()} that is the
 * business's actual revenue.
 *
 * The decomposition exists because output tax is a liability to the
 * tax authority from the moment of supply and must never sit in income. Posting
 * the whole gross figure to `revenue` would overstate income by the tax and
 * understate the liability by the same amount.
 *
 * Signs are not policed here. {@see \JoelButcher\Billing\Core\Ordering\OrderPricing}
 * reports raw arithmetic, and a negative amount due is meaningful input to
 * {@see \JoelButcher\Billing\Core\Ordering\OrderNettingPolicy}, which decides at
 * placement whether it becomes customer credit or is refused. What this type does
 * police is internal coherence: one currency, and one entry per tax code.
 */
final readonly class OrderTotals
{
    /** @var list<TaxTotal> */
    public array $taxes;

    /**
     * @param list<TaxTotal> $taxes one entry per distinct tax code, in the order the lines first bore it
     */
    public function __construct(
        public Money $amountDue,
        array $taxes,
    ) {
        $currency = $amountDue->getCurrency();
        $seen = [];

        foreach ($taxes as $tax) {
            if ($tax->amount->getCurrency()->getCurrencyCode() !== $currency->getCurrencyCode()) {
                throw new InvalidArgumentException('An order tax total must share the order currency.');
            }

            // One credit per code is posted, so a code appearing twice would post
            // twice and the caller's aggregation is the thing that is broken.
            if (Iter\contains($seen, $tax->code)) {
                throw new InvalidArgumentException(
                    "Order tax code {$tax->code} is totalled twice; totals must be aggregated by code.",
                );
            }

            $seen[] = $tax->code;
        }

        $this->taxes = $taxes;
    }

    /** Every tax code's total, summed — the figure owed to tax authorities. */
    public function taxTotal(): Money
    {
        $total = Money::zero($this->amountDue->getCurrency());

        foreach ($this->taxes as $tax) {
            $total = $total->plus($tax->amount);
        }

        return $total;
    }

    /** The revenue side of the placement entry: what is due, less what is owed onward as tax. */
    public function netOfTax(): Money
    {
        return $this->amountDue->minus($this->taxTotal());
    }
}
