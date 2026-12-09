<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Ledger\AccountingPeriod;
use JoelButcher\Billing\Contracts\Ledger\AccountReference;
use JoelButcher\Billing\Contracts\Ledger\AccountType;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use LogicException;

/**
 * The preconditions for each command on the ledger. The aggregate calls one of
 * these, then records; a refusal throws `LogicException` and leaves nothing
 * recorded.
 *
 * Every check here is a programmer-error invariant: your posting policy builds
 * the entry and your outbox deduplicates the source, so a mismatched entry or a
 * second recording of the same source means broken wiring. The aggregate derives
 * the source key and the already-recorded flag from its own stream and passes
 * them in.
 *
 * Recording a transaction first asks {@see TransactionTypeNames::wireNameOf()}
 * whether its type would replay as itself. {@see LedgerPayload::transaction()}
 * asks the same question when the fact is serialized, but that is after
 * `recordThat()`: by then the aggregate has opened accounts, recorded the fact and
 * advanced its version, and a repository that writes message by message would
 * already have stored the `AccountOpened` rows. Asking here is what lets the
 * refusal leave the buffer empty.
 *
 * The closed-period check is deliberately not among these, and the aggregate runs
 * it after them. It answers with a value
 * ({@see LedgerPostingRules::periodRefusal()}), and a value must never mask a
 * programmer error. Otherwise a redelivered message for an entry already recorded,
 * in a period since closed, would come back as `Err(ClosedAccountingPeriod)`, and a
 * caller doing the documented thing with it (re-dating into an open period and
 * posting) would double-post a fact the ledger already holds.
 */
final class LedgerPolicy
{
    public static function assertCanRecordTransaction(
        Transaction $transaction,
        JournalEntry $entry,
        bool $alreadyRecorded,
        string $sourceKey,
    ): void {
        TransactionTypeNames::default()->wireNameOf($transaction->type);
        LedgerPostingRules::assertPostsTransaction($transaction, $entry);
        self::assertNotAlreadyRecorded($alreadyRecorded, $sourceKey);
    }

    public static function assertCanRecordEntry(
        JournalSource $source,
        JournalEntry $entry,
        bool $alreadyRecorded,
        string $sourceKey,
    ): void {
        LedgerPostingRules::assertBacksEventSource($source, $entry);
        self::assertNotAlreadyRecorded($alreadyRecorded, $sourceKey);
    }

    public static function assertCanClosePeriod(AccountingPeriod $period, ?Instant $closedThrough): void
    {
        LedgerPostingRules::assertCloseMovesForward($period, $closedThrough);
    }

    /**
     * Decides which accounts an entry opens, having first validated *every* line's
     * classification against both the already-open accounts and the accounts opened
     * earlier in the same entry.
     *
     * Validate the whole entry before opening anything. Deciding line by line would
     * let an entry whose first line opens a fresh account and whose second line
     * reclassifies an open one throw after `billing.ledger.account_opened` had already been
     * recorded, writing a refused command into permanent history. Returning the
     * accounts to open, rather than opening them, leaves the aggregate nothing to do
     * but record once the decision is complete.
     *
     * A code referenced twice in one entry is checked against its first occurrence
     * and opened only once.
     *
     * @throws LogicException when a line reclassifies an account that is already open
     *
     * @param array<string, AccountType> $openedAccounts account code => classification, as the stream left it
     *
     * @return list<AccountReference> the accounts to open, deduplicated, in the order the entry first references them
     */
    public static function accountsToOpen(JournalEntry $entry, array $openedAccounts): array
    {
        $toOpen = [];

        foreach ($entry->lines as $line) {
            $account = $line->account;
            $existing = $openedAccounts[$account->code] ?? null;

            if ($existing !== null) {
                self::assertAccountConsistent($existing, $account->type, $account->code);

                continue;
            }

            $openedAccounts[$account->code] = $account->type;
            $toOpen[] = $account;
        }

        return $toOpen;
    }

    private static function assertAccountConsistent(AccountType $existing, AccountType $incoming, string $code): void
    {
        if ($existing !== $incoming) {
            throw new LogicException(
                "Account {$code} is already open as {$existing->value} and cannot be reclassified as {$incoming->value}.",
            );
        }
    }

    private static function assertNotAlreadyRecorded(bool $alreadyRecorded, string $sourceKey): void
    {
        if ($alreadyRecorded) {
            throw new LogicException("A journal entry for source {$sourceKey} has already been recorded.");
        }
    }
}
