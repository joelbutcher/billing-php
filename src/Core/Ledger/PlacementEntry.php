<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Ledger\AccountReference;
use JoelButcher\Billing\Contracts\Ledger\ChartOfAccounts;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\JournalLine;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use Psl\Collection\Vector;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * The entry every placement posts, whichever account recognises the income:
 *
 *     Dr accounts_receivable        the gross the customer owes
 *       Cr {recognition}            the net — revenue, or deferred revenue
 *       Cr tax_liability:{code}     one line per tax code
 *
 * The two supplied {@see \JoelButcher\Billing\Contracts\Ledger\PlacementPolicy}
 * implementations differ only in which account takes the net, so they both build
 * their entry here. The tax side is not a policy choice: deferring output tax along
 * with the revenue would understate a liability that is already payable, so no
 * seam is offered for it.
 *
 * `tax_liability:{code}` is credited at placement and relieved wherever the supply
 * that bore it is reversed:
 *
 * - On the same document. A corrective placement whose credit lines net against
 *   charges keeps a non-negative net, and its negative per-code tax debits
 *   `tax_liability:{code}` back down: in proportion on a partial credit, exactly on
 *   the credit that exhausts a line.
 * - By a whole-entry reversal. {@see JournalEntry::reversedAs()} flips these same
 *   tax lines.
 * - By the transaction that disposes of a netted credit. A corrective document that
 *   would net below zero is placed at zero, and the tax of the excess rides on
 *   `billing.order.netted_to_credit`, which this entry does not post. When that credit is
 *   disposed of, a transaction of a type that
 *   {@see \JoelButcher\Billing\Contracts\Ledger\ReversesSupply} carries the
 *   per-code tax (the credit-note fact
 *   {@see \JoelButcher\Billing\Core\CustomerBalance\CreditNoteTransactionFactory}
 *   builds does), and {@see DefaultPostingPolicy} debits the liability for it. Such a
 *   transaction with no breakdown relieves nothing; see that policy for when that
 *   is right.
 */
final class PlacementEntry
{
    /**
     * Builds the placement entry, crediting the net to `$recognition`.
     *
     * A corrective document that netted below zero arrives here with a zero amount
     * due. Usually it has no tax codes either and gets `None`: its value and tax
     * are on `billing.order.netted_to_credit`, and the transaction that disposes of the
     * credit relieves that tax. When the credit would have relieved more tax than
     * it is worth, the placement keeps the codes instead, and this entry posts the
     * relief (`Dr tax_liability:{code} / Cr` recognition) like any other zero-gross
     * corrective placement; the credit on the event is then untaxed.
     *
     * @return Option<JournalEntry> `None` when the placement moved nothing at all:
     *                              no receivable, no income and every tax code
     *                              netting to zero.
     */
    public static function of(
        JournalSource $source,
        Instant $occurredAt,
        OrderTotals $totals,
        ChartOfAccounts $accounts,
        AccountReference $recognition,
    ): Option {
        $lines = [];

        // Nothing is receivable on a fully offset corrective document (a charge
        // and a credit line that cancel exactly), and `JournalLine` amounts are
        // strictly positive, so a zero debit cannot be written. Without this
        // guard such an order would be placeable but unpostable.
        if ($totals->amountDue->isPositive()) {
            $lines[] = JournalLine::debit($accounts->accountsReceivable(), $totals->amountDue);
        }

        $net = $totals->netOfTax();

        // A wholly inclusive-taxed order earns nothing. A zero line cannot be
        // posted, and posting one would claim income that was never earned.
        if ($net->isPositive()) {
            $lines[] = JournalLine::credit($recognition, $net);
        }

        foreach ($totals->taxes as $tax) {
            // A zero-rated code is a reportable supply, and it stays on the
            // billing.order.placed event for that reason — but nothing moved, so the
            // ledger records nothing.
            if ($tax->amount->isZero()) {
                continue;
            }

            // A recurring invoice may net a signed credit line against a charge,
            // and that credit carries its own tax. Summed by code, the
            // order-wide total for a code can go negative even though the order
            // as a whole nets positive — the business owes the authority less
            // than it already collected, so the liability is debited rather than
            // credited. The sign is a fact of the totals, never a policy choice.
            $lines[] = $tax->amount->isNegative()
                ? JournalLine::debit($accounts->taxLiability($tax->code), $tax->amount->abs())
                : JournalLine::credit($accounts->taxLiability($tax->code), $tax->amount);
        }

        // Every half cancelled: no receivable, no income, every tax code netting
        // to nothing. There is no entry to post, and an empty one is refused by
        // `JournalEntry::of()`. Absence is the right answer, not a failure: the
        // order is still placed, and `billing.order.placed` still carries the totals.
        if ($lines === []) {
            return None();
        }

        return Some(JournalEntry::of($source, $occurredAt, new Vector($lines)));
    }
}
