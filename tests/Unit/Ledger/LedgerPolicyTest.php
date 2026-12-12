<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\AccountingPeriod;
use JoelButcher\Billing\Contracts\Ledger\AccountReference;
use JoelButcher\Billing\Contracts\Ledger\AccountType;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\JournalLine;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee;
use JoelButcher\Billing\Contracts\Ledger\UnsupportedTransactionType;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\LedgerPolicy;
use JoelButcher\Billing\Tests\Contract\Ledger\Fixtures\RegistryOnlyType;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;
use Psl\Str;

#[CoversClass(LedgerPolicy::class)]
final class LedgerPolicyTest extends TestCase
{
    // --- closing a period ---
    //
    // The posting-side period check is NOT here: it answers with a value, so it
    // lives on LedgerPostingRules and the aggregate branches on it. Closing is an
    // ordinary precondition and stays where every other one is.

    #[Test]
    public function aPeriodMayBeClosedOnAnUnclosedLedger(): void
    {
        LedgerPolicy::assertCanClosePeriod(new AccountingPeriod('2025-12', Instant::of(1_767_225_600)), null);
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function reClosingAPeriodAlreadyClosedIsRefusedRatherThanIgnored(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            'The ledger is already closed through 2026-01-01T00:00Z; a close must move forward.',
        );

        LedgerPolicy::assertCanClosePeriod(
            new AccountingPeriod('2025-12', Instant::of(1_767_225_600)),
            Instant::of(1_767_225_600),
        );
    }

    #[Test]
    public function aTransactionThatMatchesAndIsUnrecordedCanBeRecorded(): void
    {
        LedgerPolicy::assertCanRecordTransaction(
            $this->transaction(),
            $this->matchingEntry(),
            false,
            'transaction:txn-1',
        );
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function aTransactionWhoseSourceIsAlreadyRecordedIsRejected(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('A journal entry for source transaction:txn-1 has already been recorded.');

        LedgerPolicy::assertCanRecordTransaction(
            $this->transaction(),
            $this->matchingEntry(),
            true,
            'transaction:txn-1',
        );
    }

    /**
     * The registry check runs here, in the guard, and not only when the fact is
     * serialized: by then the aggregate has opened accounts and recorded it. The
     * entry matches and the source is unrecorded, so only the type can refuse.
     */
    #[Test]
    public function aTransactionOfAnUnregisteredTypeIsRefusedBeforeItIsRecorded(): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage('its wire name "transfer" is not registered');

        LedgerPolicy::assertCanRecordTransaction(
            $this->transaction(new RegistryOnlyType('transfer')),
            $this->matchingEntry(),
            false,
            'transaction:txn-1',
        );
    }

    /**
     * A type reusing a built-in's wire name would replay as the built-in, which
     * may post the other way — so it is refused before it is recorded, too.
     */
    #[Test]
    public function aTransactionWhoseTypeReusesABuiltInWireNameIsRefusedBeforeItIsRecorded(): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage('its wire name "fee" is registered to ' . Fee::class);

        LedgerPolicy::assertCanRecordTransaction(
            $this->transaction(new RegistryOnlyType('fee')),
            $this->matchingEntry(),
            false,
            'transaction:txn-1',
        );
    }

    #[Test]
    public function anEventBackedEntryThatIsUnrecordedCanBeRecorded(): void
    {
        $source = JournalSource::fromEvent('billing.order.placed:order-1');

        LedgerPolicy::assertCanRecordEntry($source, $this->entry($source), false, 'event:billing.order.placed:order-1');
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function anEventBackedEntryWhoseSourceIsAlreadyRecordedIsRejected(): void
    {
        $source = JournalSource::fromEvent('billing.order.placed:order-1');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            'A journal entry for source event:billing.order.placed:order-1 has already been recorded.',
        );

        LedgerPolicy::assertCanRecordEntry($source, $this->entry($source), true, 'event:billing.order.placed:order-1');
    }

    #[Test]
    public function aTransactionIsRefusedAnEntryThatDoesNotPostIt(): void
    {
        // Unrecorded, so only the posting-consistency half of the precondition can refuse it.
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The journal entry does not belong to the transaction being recorded.');

        LedgerPolicy::assertCanRecordTransaction(
            $this->transaction(),
            $this->entry(JournalSource::fromTransaction(TransactionId::fromString('txn-2'))),
            false,
            'transaction:txn-1',
        );
    }

    #[Test]
    public function anEventBackedEntryIsRefusedATransactionSource(): void
    {
        $source = JournalSource::fromTransaction(TransactionId::fromString('txn-1'));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Transaction-backed entries must be recorded through recordTransaction().');

        LedgerPolicy::assertCanRecordEntry($source, $this->entry($source), false, 'transaction:txn-1');
    }

    #[Test]
    public function anEntryOpensEveryAccountItReferencesForTheFirstTime(): void
    {
        $toOpen = LedgerPolicy::accountsToOpen($this->matchingEntry(), []);

        self::assertEquals(
            [
                new AccountReference(AccountType::Asset, 'accounts_receivable'),
                new AccountReference(AccountType::Income, 'revenue'),
            ],
            $toOpen,
        );
    }

    /**
     * The already-open line is skipped and the walk continues, rather than the entry
     * stopping at the first account it does not need to open.
     */
    #[Test]
    public function anAccountKeepsItsClassificationAndIsNotOpenedTwice(): void
    {
        $toOpen = LedgerPolicy::accountsToOpen($this->matchingEntry(), [
            'accounts_receivable' => AccountType::Asset,
        ]);

        self::assertEquals([new AccountReference(AccountType::Income, 'revenue')], $toOpen);
    }

    #[Test]
    public function anEntryReferencingNoNewAccountOpensNothing(): void
    {
        $toOpen = LedgerPolicy::accountsToOpen($this->matchingEntry(), [
            'accounts_receivable' => AccountType::Asset,
            'revenue' => AccountType::Income,
        ]);

        self::assertSame([], $toOpen);
    }

    #[Test]
    public function anAccountCannotBeReclassified(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(Str\format(
            'Account accounts_receivable is already open as %s and cannot be reclassified as %s.',
            AccountType::Income->value,
            AccountType::Asset->value,
        ));

        LedgerPolicy::accountsToOpen($this->matchingEntry(), [
            'accounts_receivable' => AccountType::Income,
        ]);
    }

    /**
     * The regression this whole-entry pass exists for. The earlier line opens a fresh
     * account and the later one reclassifies an open code: deciding per line as the
     * aggregate walked it recorded `bank` before refusing, leaving
     * `billing.ledger.account_opened` in permanent history on a refusing path.
     */
    #[Test]
    public function aReclassifyingLineIsRejectedEvenWhenAnEarlierLineWouldOpenAFreshAccount(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Account accounts_receivable is already open as asset');

        LedgerPolicy::accountsToOpen(
            $this->entryOf(
                JournalLine::debit(new AccountReference(AccountType::Asset, 'bank'), Money::of('42.00', 'GBP')),
                JournalLine::credit(
                    new AccountReference(AccountType::Liability, 'accounts_receivable'),
                    Money::of('42.00', 'GBP'),
                ),
            ),
            ['accounts_receivable' => AccountType::Asset],
        );
    }

    /**
     * A code referenced twice inside one entry is checked against its own first
     * occurrence, not only against the stream — and opened once.
     */
    #[Test]
    public function anAccountReferencedTwiceWithinOneEntryIsOpenedOnlyOnce(): void
    {
        $toOpen = LedgerPolicy::accountsToOpen(
            $this->entryOf(
                JournalLine::debit(
                    new AccountReference(AccountType::Asset, 'accounts_receivable'),
                    Money::of('30.00', 'GBP'),
                ),
                JournalLine::debit(
                    new AccountReference(AccountType::Asset, 'accounts_receivable'),
                    Money::of('12.00', 'GBP'),
                ),
                JournalLine::credit(new AccountReference(AccountType::Income, 'revenue'), Money::of('42.00', 'GBP')),
            ),
            [],
        );

        self::assertEquals(
            [
                new AccountReference(AccountType::Asset, 'accounts_receivable'),
                new AccountReference(AccountType::Income, 'revenue'),
            ],
            $toOpen,
        );
    }

    #[Test]
    public function anEntryThatContradictsItselfAboutAnAccountIsRejected(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Account accounts_receivable is already open as asset');

        LedgerPolicy::accountsToOpen(
            $this->entryOf(
                JournalLine::debit(
                    new AccountReference(AccountType::Asset, 'accounts_receivable'),
                    Money::of('42.00', 'GBP'),
                ),
                JournalLine::credit(
                    new AccountReference(AccountType::Liability, 'accounts_receivable'),
                    Money::of('42.00', 'GBP'),
                ),
            ),
            [],
        );
    }

    private function transaction(?TransactionType $type = null): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-1'),
            $type ?? new Charge(),
            Money::of('42.00', 'GBP'),
            new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1'),
            new Provenance(ProvenanceType::Payment, 'pay_1'),
            Instant::of(1_750_000_000),
        );
    }

    private function matchingEntry(): JournalEntry
    {
        return $this->entry(JournalSource::fromTransaction(TransactionId::fromString('txn-1')));
    }

    private function entry(JournalSource $source, ?Instant $occurredAt = null): JournalEntry
    {
        return JournalEntry::of($source, $occurredAt ?? Instant::of(1_750_000_000), new Vector([
            JournalLine::debit(
                new AccountReference(AccountType::Asset, 'accounts_receivable'),
                Money::of('42.00', 'GBP'),
            ),
            JournalLine::credit(new AccountReference(AccountType::Income, 'revenue'), Money::of('42.00', 'GBP')),
        ]));
    }

    /**
     * Account classification is all `accountsToOpen()` reads, so these entries vary the
     * lines and keep one arbitrary source.
     */
    private function entryOf(JournalLine ...$lines): JournalEntry
    {
        return JournalEntry::of(
            JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
            Instant::of(1_750_000_000),
            new Vector($lines),
        );
    }
}
