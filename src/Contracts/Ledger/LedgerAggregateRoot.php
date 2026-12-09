<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use EventSauce\EventSourcing\AggregateRoot;
use Superscript\Monads\Result\Result;

/**
 * The domain-facing aggregate-root contract for the Ledger, narrowed to
 * {@see LedgerId}. The concrete EventSauce implementation lives in
 * `Infra\Ledger`.
 *
 * The ledger **guards**, it does not choose policy: the per-tenant chart and
 * posting-policy selection happen in a message-aware handler before the domain
 * is invoked (tenancy is header-only), so {@see recordTransaction()} receives an
 * already-computed {@see JournalEntry} and asserts it belongs to the transaction.
 *
 * @extends AggregateRoot<LedgerId>
 */
interface LedgerAggregateRoot extends AggregateRoot
{
    /**
     * Record a confirmed transaction fact and its balanced journal entry,
     * opening any not-yet-seen accounts first.
     *
     * Throws `LogicException` when the entry does not post exactly this transaction
     * (its source, timestamp, currency and amount) or the transaction is already
     * recorded, and {@see UnsupportedTransactionType} when its type is not
     * registered. All of these are broken wiring, not outcomes to handle.
     *
     * @return Result<JournalSource, ClosedAccountingPeriod> `Ok` with the source the
     *         posting is recorded under — the ledger's dedup key for it, returned
     *         rather than re-derived. `Err` when the entry is dated behind a closed
     *         period, which is expected and which the caller must handle by re-dating
     *         into an open one; see {@see ClosedAccountingPeriod}.
     */
    public function recordTransaction(Transaction $transaction, JournalEntry $entry): Result;

    /**
     * Record a balanced entry backed by a domain event rather than a transaction
     * fact, such as an order placement. The entry must carry `$source`, and a
     * transaction source is refused: those go through {@see recordTransaction()}.
     *
     * @return Result<JournalSource, ClosedAccountingPeriod>
     */
    public function recordEntry(JournalSource $source, JournalEntry $entry): Result;

    /**
     * Sign the books off for a period. From then on the ledger refuses anything
     * dated before {@see AccountingPeriod::$closesAt}, whatever route it arrives
     * by, so the numbers the period was closed with stay reproducible.
     *
     * @throws \LogicException when the close does not move the boundary forward. Deliberately
     * a throw and not a `Result`: nothing arrives late here, so a repeated close is a
     * mistake in the caller rather than an expected outcome.
     */
    public function closePeriod(AccountingPeriod $period): void;
}
