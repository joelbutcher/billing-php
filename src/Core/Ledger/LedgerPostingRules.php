<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\AccountingPeriod;
use JoelButcher\Billing\Contracts\Ledger\ClosedAccountingPeriod;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use LogicException;

/**
 * Consistency checks between a journal entry and what it claims to post.
 *
 * A transaction-backed entry must post exactly its transaction's source,
 * timestamp, currency and per-side total (its amount, plus any tax it still owes).
 * A balanced entry that contradicts its transaction is refused. An event-backed
 * entry must carry a non-transaction source matching the one supplied. Your
 * posting policy builds the entry, so a mismatch is programmer error and throws
 * `LogicException`.
 */
final class LedgerPostingRules
{
    public static function assertPostsTransaction(Transaction $transaction, JournalEntry $entry): void
    {
        if (!$entry->source->equals(JournalSource::fromTransaction($transaction->id))) {
            throw new LogicException('The journal entry does not belong to the transaction being recorded.');
        }

        if (!$entry->occurredAt->isEqualTo($transaction->occurredAt)) {
            throw new LogicException('The journal entry timestamp does not match the transaction.');
        }

        $currency = $transaction->money->getCurrency();
        $moved = Money::zero($currency);

        foreach ($entry->lines as $line) {
            if (!$line->amount->getCurrency()->is($currency)) {
                throw new LogicException('The journal entry posts a currency other than the transaction currency.');
            }

            $moved = $moved->plus($line->amount);
        }

        // JournalEntry::of() refuses an entry that does not balance per currency, and the loop
        // above admits only the transaction's currency, so the debit side and the credit side
        // each carry exactly half of what the entry moves. That half is what the fact posts.
        // Summing one side instead would read as a choice — debits, say — when no entry that
        // reaches here could tell the two apart.
        if (!$moved->isEqualTo(self::postedPerSide($transaction)->multipliedBy(2))) {
            throw new LogicException('The journal entry total does not match the transaction amount.');
        }
    }

    /**
     * What each side of a faithful posting of the fact moves: its amount, plus
     * every code of tax it still owes.
     *
     * Without a breakdown that is the amount — the gross pair every untaxed fact
     * posts. A positive code changes nothing: its tax is debited out of the
     * liability *instead of* the income side, inside the same gross. A negative
     * code — a charge line's output tax the credit outweighed, which
     * {@see \JoelButcher\Billing\Core\Ordering\OrderNettingPolicy} puts on the
     * credit — is tax the fact *raises*. Journal lines are strictly positive and
     * direction is the side, so raising it is a credit to `tax_liability:{code}`
     * beside the gross credited to the destination, and the income side's debit
     * grows by the same amount to balance it. Either side then moves the gross
     * plus that owed tax, and requiring only the gross would refuse the one
     * honest posting of such a fact.
     *
     * This checks the total the fact implies, not the posting policy's choice of
     * accounts: it cannot tell a flat posting of an all-positive breakdown from
     * the split one, because both move the gross on each side.
     */
    private static function postedPerSide(Transaction $transaction): Money
    {
        $perSide = $transaction->money;

        foreach ($transaction->taxes as $tax) {
            if (!$tax->amount->isNegative()) {
                continue;
            }

            $perSide = $perSide->minus($tax->amount);
        }

        return $perSide;
    }

    /**
     * The refusal a posting earns for being dated behind the close boundary, or
     * null when the period is open to it.
     *
     * A closed period is closed to everything, however the entry arrived — a late
     * webhook, a manual correction, a reversing journal. A ledger that let one
     * posting slip in after the books were signed off is a ledger whose
     * signed-off numbers are not reproducible, which is the whole reason for
     * closing.
     *
     * Correcting something that belongs to a closed period is done by posting the
     * correction in an OPEN one — see {@see JournalEntry::reversedAs()}.
     *
     * Returns the refusal rather than throwing it: a late fact is expected, and
     * {@see ClosedAccountingPeriod} explains why that makes it a value. The
     * nullable return is what lets the caller branch with `$closedThrough`
     * narrowed — the aggregate holds it as `?Instant`, and the refusal needs it
     * non-null.
     */
    public static function periodRefusal(Instant $occurredAt, ?Instant $closedThrough): ?ClosedAccountingPeriod
    {
        if ($closedThrough === null || !$occurredAt->isBefore($closedThrough)) {
            return null;
        }

        return new ClosedAccountingPeriod($occurredAt, $closedThrough);
    }

    /**
     * Closes run forward and never repeat. Silently accepting a re-close would
     * let a second close "confirm" a period whose books someone has since changed
     * their mind about, and leave two conflicting close facts in the stream with
     * nothing to choose between them.
     *
     * This throws rather than returning a value, unlike {@see periodRefusal()}:
     * nothing arrives late here. Closing is an administrative command someone
     * issues on purpose, so issuing it twice is a mistake in the caller —
     * programmer error, like every other guard in this class.
     */
    public static function assertCloseMovesForward(AccountingPeriod $period, ?Instant $closedThrough): void
    {
        if ($closedThrough !== null && !$period->closesAt->isAfter($closedThrough)) {
            throw new LogicException(
                "The ledger is already closed through {$closedThrough}; a close must move forward.",
            );
        }
    }

    public static function assertBacksEventSource(JournalSource $source, JournalEntry $entry): void
    {
        if ($source->isTransaction()) {
            throw new LogicException('Transaction-backed entries must be recorded through recordTransaction().');
        }

        if (!$entry->source->equals($source)) {
            throw new LogicException('The journal entry does not belong to the supplied source.');
        }
    }
}
