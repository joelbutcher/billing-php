<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use Brick\DateTime\Instant;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\AccountReference;
use JoelButcher\Billing\Contracts\Ledger\AgencyChart;
use JoelButcher\Billing\Contracts\Ledger\AgencyReversalSplit;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\JournalLine;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TaxSettlement;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\Provider;
use Psl\Collection\Vector;
use Psl\Vec;

/**
 * Books an agent's placement and its reversal when the agent collects on behalf
 * of a principal. A placement splits the total the customer owes into what is
 * owed onward to the principal, the agent's own fee and commission, and the tax
 * (each line only when positive):
 *
 *     Dr accounts_receivable              the total
 *       Cr principal_creditor:{principal} the amount owed onward
 *       Cr fee_income                     the fee
 *       Cr commission_income:{principal}  the commission
 *       Cr tax_liability:{code}           each code's tax the agent settles
 *       Cr principal_tax_creditor:{principal}
 *                                         each code's tax the principal settles
 *
 * Who settles each code is the components' own routing
 * ({@see AgencyComponents::settledUnder()}); with none, every code's tax
 * goes to `tax_liability:{code}`.
 *
 * Use {@see postPlacement()} *instead of* the
 * {@see \JoelButcher\Billing\Contracts\Ledger\PlacementPolicy} entry for the
 * placement, never alongside it: both would debit `accounts_receivable` for the
 * same order. Use {@see postReversal()} instead of your `PostingPolicy` for a
 * credit note or refund that gives some or all of the placement back, so the
 * principal's share leaves `principal_creditor` rather than income.
 *
 * Book the placement on its own stream too
 * (`AgencyPlacement::book()`), keyed by the order. That stream
 * decides each reversal against what earlier ones already gave back, and
 * {@see postReversal()} posts the split it decided.
 */
final readonly class AgencyPostingPolicy
{
    public function postPlacement(
        JournalSource $source,
        Instant $occurredAt,
        AgencyComponents $components,
        AgencyChart $chart,
    ): JournalEntry {
        $lines = [
            JournalLine::debit($chart->accountsReceivable(), $components->total()),
            JournalLine::credit($chart->principalCreditor($components->principal), $components->owedOnward),
        ];

        if ($components->fee->isPositive()) {
            $lines[] = JournalLine::credit($chart->feeIncome(), $components->fee);
        }

        if ($components->commission->isPositive()) {
            $lines[] = JournalLine::credit($chart->commissionIncome($components->principal), $components->commission);
        }

        // A zero-rated code is a reportable supply but moves nothing.
        foreach (self::positiveTaxes($components->taxes) as $tax) {
            $lines[] = JournalLine::credit(
                self::taxAccount($chart, $components->principal, $tax->code, $components->settlementOf($tax->code)),
                $tax->amount,
            );
        }

        return JournalEntry::of($source, $occurredAt, new Vector($lines));
    }

    /**
     * Posts a transaction that gives back some or all of an agency placement,
     * unwinding each account the placement credited by the split the placement
     * recorded for it:
     *
     *     Dr principal_creditor:{principal}  the onward share given back
     *     Dr fee_income                      the fee given back
     *     Dr commission_income:{principal}   the commission given back
     *     Dr tax_liability:{code}            each code's tax given back, or
     *     Dr principal_tax_creditor:{principal}  for a code the placement routed to the principal
     *       Cr {destination}                 the gross
     *
     * `$reversal` is a fact of a type that reverses a supply: the credit note
     * `CreditNoteTransactionFactory` builds, or a `refund` or `refund_to_balance`.
     * The destination is that type's own: the customer's balance for a credit
     * note or a refund to balance, gateway clearing for a refund to the card.
     * `$split` is what {@see \JoelButcher\Billing\Contracts\Ledger\AgencyPlacementAggregateRoot::reverse()}
     * returned for that same transaction. Record the result with
     * `recordTransaction()` in place of your posting policy's entry.
     *
     * Posting from the recorded split, rather than re-deriving one, keeps the
     * ledger and the placement's stream in step: the reversals of one placement
     * can never unwind more than it booked, and a full reversal returns every
     * account to where it stood.
     *
     * @throws InvalidArgumentException when the split was decided for another transaction (programmer error)
     * @throws \JoelButcher\Billing\Contracts\Ledger\UnbalancedJournalEntry when the split does not add up to the
     *     transaction's amount (programmer error)
     */
    public function postReversal(Transaction $reversal, AgencyReversalSplit $split, AgencyChart $chart): JournalEntry
    {
        if (!$split->transaction->equals($reversal->id)) {
            throw new InvalidArgumentException(
                "A split decided for transaction {$split->transaction->value} cannot post transaction {$reversal->id->value}.",
            );
        }

        $lines = [];

        foreach ([
            [$chart->principalCreditor($split->principal), $split->owedOnward],
            [$chart->feeIncome(), $split->fee],
            [$chart->commissionIncome($split->principal), $split->commission],
        ] as [$account, $amount]) {
            if (!$amount->isPositive()) {
                continue;
            }

            $lines[] = JournalLine::debit($account, $amount);
        }

        foreach (self::positiveTaxes($split->taxes) as $tax) {
            $lines[] = JournalLine::debit(
                self::taxAccount($chart, $split->principal, $tax->code, $split->settlementOf($tax->code)),
                $tax->amount,
            );
        }

        $destination = new PostingContext($reversal, $chart, new SingleBank(), 'internal')->postingPair()->credit;
        $lines[] = JournalLine::credit($destination, $reversal->money);

        return JournalEntry::of(
            JournalSource::fromTransaction($reversal->id),
            $reversal->occurredAt,
            new Vector($lines),
        );
    }

    /**
     * Where a code's tax is owed: to the authority through the agent, or to the
     * principal that settles it itself.
     *
     * @param non-empty-string $code
     */
    private static function taxAccount(
        AgencyChart $chart,
        Provider $principal,
        string $code,
        TaxSettlement $settlement,
    ): AccountReference {
        return match ($settlement) {
            TaxSettlement::Agent => $chart->taxLiability($code),
            TaxSettlement::Principal => $chart->principalTaxCreditor($principal),
        };
    }

    /**
     * @param list<TaxTotal> $taxes
     *
     * @return list<TaxTotal>
     */
    private static function positiveTaxes(array $taxes): array
    {
        return Vec\filter($taxes, static fn(TaxTotal $tax): bool => $tax->amount->isPositive());
    }
}
