<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use JoelButcher\Billing\Contracts\Ledger\AccountReference;
use JoelButcher\Billing\Contracts\Ledger\ChartOfAccounts;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\JournalLine;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ledger\PayoutBankRouting;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\PostingPolicy;
use JoelButcher\Billing\Contracts\Ledger\RecordsSupply;
use JoelButcher\Billing\Contracts\Ledger\ReversesSupply;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\UnsupportedTransactionType;
use Psl\Collection\Vector;

/**
 * The default posting policy. It posts every {@see TransactionType} as one
 * balanced pair for the whole transaction amount against a {@see ChartOfAccounts},
 * splitting the income side by tax code when a charge or a reversal carries its tax.
 *
 * It does not know what any type means. It asks the transaction's type, through
 * {@see PostingContext::postingPair()}, for the two accounts it moves money
 * between, oriented by the type's own
 * {@see \JoelButcher\Billing\Contracts\Ledger\Direction}. Adding a type to the
 * core is therefore a new class plus an entry in
 * {@see TransactionTypeNames::default()}, never a new branch here: which side
 * carries the tax is the type's own say, through {@see RecordsSupply} or
 * {@see ReversesSupply}. A type that
 * cannot be posted against the chart it is given, as
 * {@see \JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PrincipalRemittance}
 * cannot on a chart with no principal account, refuses with
 * {@see UnsupportedTransactionType}.
 *
 * Two dimensions are supplied by the policy rather than the fact. The
 * balance-residency dimension is always `internal` (the core-authoritative
 * residency), because a {@see Transaction} does not carry one. The payout bank is
 * resolved per payout by a {@see PayoutBankRouting}, defaulting to
 * {@see SingleBank}; it is a routing rather than a constant because one policy
 * instance serves every payout, and a multi-currency business needs a different
 * account for each currency.
 *
 * ## Tax on a charge
 *
 * A type that {@see RecordsSupply} (`AdditionalCharge`) may carry the output tax
 * inside its amount. Its posted credit is the income it records, so that side is
 * split:
 *
 *     Dr {destination}             the gross
 *       Cr {income side}           the net of tax
 *       Cr tax_liability:{code}    each code's tax
 *
 * This is the {@see PlacementEntry} split for a charge raised outside an order.
 *
 * ## Tax on a reversal
 *
 * A reversal of a taxed supply relieves its tax. A type that {@see ReversesSupply}
 * (`Refund`, `RefundToBalance`, `CreditNote`, `PriceReduction`, `RefundToLender`)
 * may carry the per-code tax inside its amount ({@see Transaction::$taxes}). Its
 * posted debit is the income it reverses, so that side is split:
 *
 *     Dr {income side}           the net of tax (omitted when the fact is pure tax relief)
 *     Dr tax_liability:{code}    each code's positive tax (a negative code — tax the
 *                                credit still owes — is credited instead)
 *       Cr {destination}         the gross
 *
 * This mirrors the {@see PlacementEntry} that credited the liability, so a credit
 * carrying exactly a supply's tax returns `tax_liability:{code}` to where it stood
 * before. A zero-rated code posts no line.
 *
 * **A fact with no breakdown posts the gross whole.** That is right for an untaxed
 * amount, or one whose tax was relieved elsewhere (by a corrective placement's
 * negative per-code tax in {@see PlacementEntry}, or by a whole-entry
 * {@see JournalEntry::reversedAs()}). It is wrong for a taxed amount whose producer
 * left the tax out: that overstates `tax_liability:{code}` and understates net
 * income. The ledger cannot refuse it, because an absent breakdown is also what an
 * untaxed fact looks like, so if you build a charge or a reversal of a taxed supply
 * yourself, give it its breakdown.
 *
 * `WriteOff` and `GoodwillCredit` always post flat: a bad debt or a goodwill
 * gesture does not reduce the supply, so its tax stays owed. Neither records nor
 * reverses a supply, so neither can be handed a breakdown.
 */
final readonly class DefaultPostingPolicy implements PostingPolicy
{
    private const string DEFAULT_RESIDENCY = 'internal';

    public function __construct(
        private PayoutBankRouting $banks = new SingleBank(),
    ) {}

    public function post(Transaction $transaction, ChartOfAccounts $accounts): JournalEntry
    {
        $pair = new PostingContext($transaction, $accounts, $this->banks, self::DEFAULT_RESIDENCY)->postingPair();

        $lines = $transaction->type instanceof RecordsSupply
            ? [
                JournalLine::debit($pair->debit, $transaction->money),
                ...self::incomeSide($transaction, $pair->credit, $accounts, recordsSupply: true),
            ]
            : [
                ...self::incomeSide($transaction, $pair->debit, $accounts, recordsSupply: false),
                JournalLine::credit($pair->credit, $transaction->money),
            ];

        return JournalEntry::of(
            JournalSource::fromTransaction($transaction->id),
            $transaction->occurredAt,
            new Vector($lines),
        );
    }

    /**
     * The income side, split into its net and its per-code tax: the credit of a
     * charge, the debit of everything else. With no breakdown the net is the whole
     * amount and there are no codes, so this is a single gross line.
     *
     * On a charge every code is tax raised, credited beside the net. On a reversal a
     * positive code is tax relieved, debited beside the net, and a negative one is tax
     * still owed, credited.
     *
     * @return list<JournalLine>
     */
    private static function incomeSide(
        Transaction $transaction,
        AccountReference $income,
        ChartOfAccounts $accounts,
        bool $recordsSupply,
    ): array {
        $net = $transaction->netOfTax();

        // A fact that is nothing but tax earns or gives back no income, and a zero
        // line cannot be posted.
        $lines = $net->isPositive()
            ? [$recordsSupply ? JournalLine::credit($income, $net) : JournalLine::debit($income, $net)]
            : [];

        foreach ($transaction->taxes as $tax) {
            if ($tax->amount->isZero()) {
                continue;
            }

            $liability = $accounts->taxLiability($tax->code);

            $lines[] = $recordsSupply === $tax->amount->isPositive()
                ? JournalLine::credit($liability, $tax->amount->abs())
                : JournalLine::debit($liability, $tax->amount->abs());
        }

        return $lines;
    }
}
