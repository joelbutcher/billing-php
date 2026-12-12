<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Infra\Ledger;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\AggregateRootBehaviour;
use JoelButcher\Billing\Contracts\Ledger\AccountingPeriod;
use JoelButcher\Billing\Contracts\Ledger\AccountType;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ledger\LedgerAggregateRoot;
use JoelButcher\Billing\Contracts\Ledger\LedgerId;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Core\Ledger\Events\AccountingPeriodClosed;
use JoelButcher\Billing\Core\Ledger\Events\AccountOpened;
use JoelButcher\Billing\Core\Ledger\Events\JournalEntryPosted;
use JoelButcher\Billing\Core\Ledger\Events\TransactionRecorded;
use JoelButcher\Billing\Core\Ledger\LedgerPolicy;
use JoelButcher\Billing\Core\Ledger\LedgerPostingRules;
use LogicException;
use Psl\Iter;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Result\Err;
use function Superscript\Monads\Result\Ok;

/**
 * The EventSauce aggregate root behind {@see LedgerAggregateRoot}.
 *
 * Every posting is checked by {@see LedgerPolicy} before anything is recorded,
 * and a source already posted is refused, so a journal entry is written once.
 * Posting into a closed accounting period is an expected outcome rather than a
 * programmer error, so it comes back as an `Err` with nothing recorded.
 */
final class Ledger implements LedgerAggregateRoot
{
    /** @use AggregateRootBehaviour<LedgerId> */
    use AggregateRootBehaviour;

    /** @var array<string, true> source key => recorded */
    private array $recordedSources = [];

    /** @var array<string, AccountType> account code => classification */
    private array $openedAccounts = [];

    /** Exclusive: nothing dated before this may be posted. Null while no period has been closed. */
    private ?Instant $closedThrough = null;

    public static function open(LedgerId $id): self
    {
        return new self($id);
    }

    public function recordTransaction(Transaction $transaction, JournalEntry $entry): Result
    {
        LedgerPolicy::assertCanRecordTransaction(
            $transaction,
            $entry,
            $this->alreadyRecorded($entry->source),
            $this->sourceKey($entry->source),
        );

        $refusal = LedgerPostingRules::periodRefusal($entry->occurredAt, $this->closedThrough);

        if ($refusal !== null) {
            return Err($refusal);
        }

        $this->openAccountsFor($entry);

        $this->recordThat(new TransactionRecorded($transaction));
        $this->recordThat(new JournalEntryPosted($entry));

        return Ok($entry->source);
    }

    public function recordEntry(JournalSource $source, JournalEntry $entry): Result
    {
        LedgerPolicy::assertCanRecordEntry($source, $entry, $this->alreadyRecorded($source), $this->sourceKey($source));

        $refusal = LedgerPostingRules::periodRefusal($entry->occurredAt, $this->closedThrough);

        if ($refusal !== null) {
            return Err($refusal);
        }

        $this->openAccountsFor($entry);

        $this->recordThat(new JournalEntryPosted($entry));

        return Ok($source);
    }

    public function closePeriod(AccountingPeriod $period): void
    {
        LedgerPolicy::assertCanClosePeriod($period, $this->closedThrough);

        $this->recordThat(new AccountingPeriodClosed($period));
    }

    private function alreadyRecorded(JournalSource $source): bool
    {
        return Iter\contains_key($this->recordedSources, $this->sourceKey($source));
    }

    /**
     * The policy validates every line before this records anything, so an entry that
     * would reclassify an account refuses with an empty buffer. Deciding line by line
     * while recording would leave a fresh account from an earlier line already
     * recorded, and the version advanced, by the time a later line refused.
     */
    private function openAccountsFor(JournalEntry $entry): void
    {
        foreach (LedgerPolicy::accountsToOpen($entry, $this->openedAccounts) as $account) {
            $this->recordThat(new AccountOpened($account));
        }
    }

    private function sourceKey(JournalSource $source): string
    {
        return "{$source->type->value}:{$source->reference}";
    }

    protected function applyAccountOpened(AccountOpened $event): void
    {
        $code = $event->account->code;
        $existing = $this->openedAccounts[$code] ?? null;

        if ($existing !== null && $existing !== $event->account->type) {
            throw new LogicException("Ledger stream is corrupt: account {$code} was opened with conflicting types.");
        }

        $this->openedAccounts[$code] = $event->account->type;
    }

    protected function applyAccountingPeriodClosed(AccountingPeriodClosed $event): void
    {
        $this->closedThrough = $event->period->closesAt;
    }

    protected function applyTransactionRecorded(TransactionRecorded $event): void
    {
        // The fact is retained in the stream; dedup state is derived from the
        // posted entry (see applyJournalEntryPosted).
    }

    protected function applyJournalEntryPosted(JournalEntryPosted $event): void
    {
        $this->recordedSources[$this->sourceKey($event->entry->source)] = true;
    }
}
