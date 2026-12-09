<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use JoelButcher\Billing\Contracts\Ledger\AccountingPeriod;
use JoelButcher\Billing\Contracts\Ledger\AccountReference;
use JoelButcher\Billing\Contracts\Ledger\AccountType;
use JoelButcher\Billing\Contracts\Ledger\ClosedAccountingPeriod;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\JournalLine;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ledger\LedgerAggregateRoot;
use JoelButcher\Billing\Contracts\Ledger\LedgerId;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CreditNote;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee;
use JoelButcher\Billing\Contracts\Ledger\UnsupportedTransactionType;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\AgencyChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\AgencyComponents;
use JoelButcher\Billing\Core\Ledger\AgencyPostingPolicy;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Core\Ledger\Events\AccountingPeriodClosed;
use JoelButcher\Billing\Core\Ledger\Events\AccountOpened;
use JoelButcher\Billing\Core\Ledger\Events\JournalEntryPosted;
use JoelButcher\Billing\Core\Ledger\Events\TransactionRecorded;
use JoelButcher\Billing\Infra\Ledger\Ledger;
use JoelButcher\Billing\Testing\Scenario\AggregateScenario;
use JoelButcher\Billing\Tests\Contract\Ledger\Fixtures\RegistryOnlyType;
use LogicException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;

#[CoversNothing]
final class LedgerTest extends TestCase
{
    private const int AT = 1_750_000_000;
    private const int JANUARY_ENDS = 1_769_904_000; // 2026-02-01T00:00:00Z
    private const int FEBRUARY_ENDS = 1_772_323_200; // 2026-03-01T00:00:00Z
    private const int AFTER_JANUARY = 1_771_113_600; // 2026-02-15T00:00:00Z

    /**
     * `open()` records nothing — it only names the stream — so a scenario with no
     * `given()` events is exactly a freshly opened ledger.
     *
     * @return AggregateScenario<Ledger>
     */
    private static function scenario(string $id = 'ledger-1'): AggregateScenario
    {
        return AggregateScenario::for(Ledger::class, LedgerId::fromString($id));
    }

    private static function policy(): DefaultPostingPolicy
    {
        return new DefaultPostingPolicy();
    }

    private static function chart(): DefaultChartOfAccounts
    {
        return new DefaultChartOfAccounts();
    }

    private static function stripe(): Provider
    {
        return Provider::fromString('stripe');
    }

    private static function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    private static function charge(string $id): Transaction
    {
        return new Transaction(
            TransactionId::fromString($id),
            new Charge(),
            self::gbp('42.00'),
            new ExternalRef(self::stripe(), 'charge', 'ch_' . $id),
            new Provenance(ProvenanceType::Payment, 'pay_' . $id),
            Instant::of(self::AT),
        );
    }

    private static function transactionOf(TransactionType $type): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-1'),
            $type,
            self::gbp('42.00'),
            new ExternalRef(self::stripe(), 'charge', 'ch_txn-1'),
            new Provenance(ProvenanceType::Payment, 'pay_txn-1'),
            Instant::of(self::AT),
        );
    }

    private static function mixedCredit(): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-credit'),
            new CreditNote(),
            self::gbp('70.00'),
            new ExternalRef(Provider::fromString('internal'), 'credit', 'cr_txn-credit'),
            new Provenance(ProvenanceType::CustomerBalance, 'cbal_txn-credit'),
            Instant::of(self::AT),
            [new TaxTotal('VAT_STD', self::gbp('20.00')), new TaxTotal('VAT_RED', self::gbp('-2.38'))],
        );
    }

    private static function january(): AccountingPeriod
    {
        return new AccountingPeriod('2026-01', Instant::of(self::JANUARY_ENDS));
    }

    private static function chargeAt(string $id, Instant $occurredAt): Transaction
    {
        return new Transaction(
            TransactionId::fromString($id),
            new Charge(),
            self::gbp('42.00'),
            new ExternalRef(self::stripe(), 'charge', 'ch_' . $id),
            new Provenance(ProvenanceType::Payment, 'pay_' . $id),
            $occurredAt,
        );
    }

    /**
     * The entry the default policy derives for a transaction — the only entry a
     * caller is ever supposed to hand `recordTransaction()`.
     */
    private static function posted(Transaction $transaction): JournalEntry
    {
        return self::policy()->post($transaction, self::chart());
    }

    /**
     * A balanced entry for the transaction's source, deliberately parameterised on
     * amount and timestamp so a *contradictory* posting can be built.
     */
    private static function entryFor(Transaction $transaction, Money $amount, Instant $occurredAt): JournalEntry
    {
        return JournalEntry::of(JournalSource::fromTransaction($transaction->id), $occurredAt, new Vector([
            JournalLine::debit(self::chart()->gatewayClearing(self::stripe()), $amount),
            JournalLine::credit(self::chart()->accountsReceivable(), $amount),
        ]));
    }

    /**
     * The merchant placement posting: revenue earned on placement, receivable from
     * the customer. Event-backed — there is no transaction behind it.
     */
    private static function placement(JournalSource $source, string $amount = '100.00'): JournalEntry
    {
        return JournalEntry::of($source, Instant::of(self::AT), new Vector([
            JournalLine::debit(self::chart()->accountsReceivable(), self::gbp($amount)),
            JournalLine::credit(self::chart()->revenue(), self::gbp($amount)),
        ]));
    }

    // --- Prior facts, for replay -------------------------------------------

    /**
     * The stream a recorded charge leaves behind: both accounts opened in line
     * order, the fact, then the entry. Replayed rather than re-commanded so the
     * `apply*` folds the next command is judged against — the open-account map and
     * the dedup key derived from the posted entry — are the ones under test.
     *
     * @return list<object>
     */
    private static function chargeRecorded(Transaction $transaction): array
    {
        return [
            new AccountOpened(self::chart()->gatewayClearing(self::stripe())),
            new AccountOpened(self::chart()->accountsReceivable()),
            new TransactionRecorded($transaction),
            new JournalEntryPosted(self::posted($transaction)),
        ];
    }

    /**
     * The stream an event-backed placement posting leaves behind: no transaction
     * fact, because there is no transaction.
     *
     * @return list<object>
     */
    private static function placementRecorded(JournalSource $source): array
    {
        return [
            new AccountOpened(self::chart()->accountsReceivable()),
            new AccountOpened(self::chart()->revenue()),
            new JournalEntryPosted(self::placement($source)),
        ];
    }

    // --- Recording ---------------------------------------------------------

    #[Test]
    public function recordingATransactionOpensItsAccountsThenRecordsTheFactThenPostsTheEntry(): void
    {
        $transaction = self::charge('txn-1');

        self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($transaction, self::posted($transaction)))
            // Exhaustive and ordered: an account is opened per line before either fact
            // is posted, so no entry ever references an account the stream has not
            // opened, and the transaction fact precedes the posting it justifies.
            ->then(
                new AccountOpened(self::chart()->gatewayClearing(self::stripe())),
                new AccountOpened(self::chart()->accountsReceivable()),
                new TransactionRecorded($transaction),
                new JournalEntryPosted(self::posted($transaction)),
            );
    }

    #[Test]
    public function aSuccessfulPostingAnswersWithTheSourceItWasRecordedUnder(): void
    {
        // Returned rather than re-derived: the source is the ledger's dedup key for
        // the posting, and an outbox needs it without rebuilding the string.
        $transaction = self::charge('txn-1');

        self::scenario()
            ->when(static function (Ledger $ledger) use ($transaction): void {
                $source = $ledger
                    ->recordTransaction($transaction, self::posted($transaction))
                    ->expect('an open ledger accepts a well-formed posting');

                self::assertInstanceOf(JournalSource::class, $source);
                self::assertTrue($source->equals(JournalSource::fromTransaction($transaction->id)));
            })
            ->andReleased(static function (array $released): void {
                self::assertCount(4, $released, 'Ok is not a licence to record nothing.');
            });
    }

    /**
     * The disposal of a netted credit that outweighed a reduced-rate charge, as
     * {@see \JoelButcher\Billing\Core\Ordering\OrderNettingPolicy} emits it:
     * 20.00 of VAT_STD to relieve and 2.38 of VAT_RED still owed. The default
     * policy credits the owed code beside the gross, so the entry moves 72.38 a
     * side — and the ledger must record the posting its own policy builds.
     */
    #[Test]
    public function aTaxedCreditThatStillOwesACodeIsRecordedWithEveryCodePosted(): void
    {
        $transaction = self::mixedCredit();

        self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($transaction, self::posted($transaction)))
            ->then(
                new AccountOpened(self::chart()->creditNotes()),
                new AccountOpened(self::chart()->taxLiability('VAT_STD')),
                new AccountOpened(self::chart()->taxLiability('VAT_RED')),
                new AccountOpened(self::chart()->customerBalance('internal')),
                new TransactionRecorded($transaction),
                new JournalEntryPosted(JournalEntry::of(
                    JournalSource::fromTransaction($transaction->id),
                    Instant::of(self::AT),
                    new Vector([
                        JournalLine::debit(self::chart()->creditNotes(), self::gbp('52.38')),
                        JournalLine::debit(self::chart()->taxLiability('VAT_STD'), self::gbp('20.00')),
                        JournalLine::credit(self::chart()->taxLiability('VAT_RED'), self::gbp('2.38')),
                        JournalLine::credit(self::chart()->customerBalance('internal'), self::gbp('70.00')),
                    ]),
                )),
            );
    }

    #[Test]
    public function aTaxedCreditThatStillOwesACodeIsRefusedWhenPostedAsItsGrossAlone(): void
    {
        $transaction = self::mixedCredit();

        // Balanced, for the right gross, source and time — but it drops the 2.38 the
        // fact says is still owed.
        $flat = JournalEntry::of(JournalSource::fromTransaction($transaction->id), Instant::of(self::AT), new Vector([
            JournalLine::debit(self::chart()->creditNotes(), self::gbp('70.00')),
            JournalLine::credit(self::chart()->customerBalance('internal'), self::gbp('70.00')),
        ]));

        self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($transaction, $flat))
            ->thenFailsWith(LogicException::class, 'total does not match the transaction amount');
    }

    #[Test]
    public function itPersistsAMerchantPlacementPostingWhichHasNoBackingTransaction(): void
    {
        $source = JournalSource::fromEvent('billing.order.placed:order-1');
        $entry = self::placement($source);

        self::scenario()
            // Typed as the domain contract — the way every handler holds it — so this
            // exercises {@see LedgerAggregateRoot::recordEntry()} rather than the
            // concrete root's method.
            ->when(static fn(LedgerAggregateRoot $ledger) => $ledger->recordEntry($source, $entry))
            // 2 AccountOpened + 1 JournalEntryPosted, and NO TransactionRecorded: an
            // event-backed placement posting has no transaction fact to record, and an
            // exhaustive expectation is what proves one is not invented.
            ->then(
                new AccountOpened(self::chart()->accountsReceivable()),
                new AccountOpened(self::chart()->revenue()),
                new JournalEntryPosted($entry),
            );
    }

    #[Test]
    public function anAccountReferencedTwiceIsOpenedOnlyOnce(): void
    {
        $first = self::charge('txn-1');
        $second = self::charge('txn-2');

        self::scenario()
            ->given(...self::chargeRecorded($first))
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($second, self::posted($second)))
            // The second transaction posts to the same two accounts and opens neither
            // again: exactly its own fact and entry, nothing else.
            ->then(new TransactionRecorded($second), new JournalEntryPosted(self::posted($second)));
    }

    // --- The accounting period ---------------------------------------------

    #[Test]
    public function closingAPeriodRecordsTheCloseAndNothingElse(): void
    {
        self::scenario()
            ->when(static fn(LedgerAggregateRoot $ledger) => $ledger->closePeriod(self::january()))
            ->then(new AccountingPeriodClosed(self::january()));
    }

    #[Test]
    public function aLedgerClosedThroughJanuaryRefusesAnEntryDatedInDecember(): void
    {
        $transaction = self::charge('txn-1');

        self::scenario()
            ->given(new AccountingPeriodClosed(self::january()))
            // Asserting inside when() is the DSL's documented pattern for a command
            // that answers with a Result rather than throwing.
            ->when(static function (Ledger $ledger) use ($transaction): void {
                $refusal = $ledger
                    ->recordTransaction($transaction, self::posted($transaction))
                    ->expectErr('a ledger closed through January refuses a June entry');

                self::assertInstanceOf(ClosedAccountingPeriod::class, $refusal);
                // The boundary comes back as data, not prose: it is what the caller
                // needs to choose an open period to re-date into.
                self::assertTrue($refusal->closedThrough->isEqualTo(Instant::of(self::JANUARY_ENDS)));
                self::assertTrue($refusal->occurredAt->isEqualTo(Instant::of(self::AT)));
            })
            // The recorded-nothing half of a refusal. A refusal that had already opened
            // the entry's accounts would write billing.ledger.account_opened into permanent
            // history on a path that recorded nothing else — and a Result refusal
            // returns rather than throwing, so thenFailsWith() cannot check it; this does.
            ->thenNothingHappened();
    }

    #[Test]
    public function aClosedPeriodRefusesAnEventBackedPostingToo(): void
    {
        $source = JournalSource::fromEvent('billing.order.placed:order-1');

        self::scenario()
            ->given(new AccountingPeriodClosed(self::january()))
            ->when(static function (LedgerAggregateRoot $ledger) use ($source): void {
                self::assertInstanceOf(
                    ClosedAccountingPeriod::class,
                    $ledger->recordEntry($source, self::placement($source))->expectErr('the period is closed'),
                );
            })
            ->thenNothingHappened();
    }

    #[Test]
    public function aRedeliveredEntryInASinceClosedPeriodThrowsRatherThanAnsweringWithARefusal(): void
    {
        // Order matters now that the refusal is a value. A caller doing the
        // documented thing with Err(ClosedAccountingPeriod) — re-date into an open
        // period and post — would DOUBLE-POST a fact the ledger already holds. So
        // the already-recorded guard runs first and throws, loudly.
        $transaction = self::charge('txn-1');

        self::scenario()
            ->given(...self::chargeRecorded($transaction), ...[new AccountingPeriodClosed(self::january())])
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($transaction, self::posted($transaction)))
            ->thenFailsWith(LogicException::class, 'has already been recorded');
    }

    #[Test]
    public function aClosedLedgerStillAcceptsAPostingDatedAfterTheClose(): void
    {
        // Closing stops the books moving BEHIND the boundary; it does not stop the
        // ledger. A close that froze everything would be a bug nobody notices until
        // the first of the month.
        $transaction = self::chargeAt('txn-later', Instant::of(self::AFTER_JANUARY));

        self::scenario()
            ->given(new AccountingPeriodClosed(self::january()))
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($transaction, self::posted($transaction)))
            ->then(
                new AccountOpened(self::chart()->gatewayClearing(self::stripe())),
                new AccountOpened(self::chart()->accountsReceivable()),
                new TransactionRecorded($transaction),
                new JournalEntryPosted(self::posted($transaction)),
            );
    }

    #[Test]
    public function closingTheSamePeriodTwiceIsRefusedRatherThanIgnored(): void
    {
        self::scenario()
            ->given(new AccountingPeriodClosed(self::january()))
            ->when(static fn(LedgerAggregateRoot $ledger) => $ledger->closePeriod(self::january()))
            ->thenFailsWith(LogicException::class, 'must move forward');
    }

    #[Test]
    public function closesRunForwardAcrossPeriods(): void
    {
        $february = new AccountingPeriod('2026-02', Instant::of(self::FEBRUARY_ENDS));

        self::scenario()
            ->given(new AccountingPeriodClosed(self::january()))
            ->when(static fn(LedgerAggregateRoot $ledger) => $ledger->closePeriod($february))
            ->then(new AccountingPeriodClosed($february));
    }

    // --- Refusals ----------------------------------------------------------

    #[Test]
    public function recordEntryRejectsATransactionBackedSource(): void
    {
        $transaction = self::charge('txn-1');

        self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->recordEntry(
                JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
                self::posted($transaction),
            ))
            ->thenFailsWith(LogicException::class);
    }

    /**
     * A type replay could not read back is refused before anything is recorded —
     * not when the fact is serialized, by which point the accounts it opens and
     * the fact itself would already be in the buffer. The entry is otherwise
     * valid, so the empty-buffer half of `thenFailsWith()` is the assertion that
     * the registry check runs in the guard.
     */
    #[Test]
    public function aTransactionOfAnUnregisteredTypeRecordsNothing(): void
    {
        $transaction = self::transactionOf(new RegistryOnlyType('transfer'));
        $entry = self::entryFor($transaction, self::gbp('42.00'), Instant::of(self::AT));

        self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($transaction, $entry))
            ->thenFailsWith(UnsupportedTransactionType::class, 'is not registered');
    }

    #[Test]
    public function aTransactionWhoseTypeReusesABuiltInWireNameRecordsNothing(): void
    {
        $transaction = self::transactionOf(new RegistryOnlyType('fee'));
        $entry = self::entryFor($transaction, self::gbp('42.00'), Instant::of(self::AT));

        self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($transaction, $entry))
            ->thenFailsWith(UnsupportedTransactionType::class, 'is registered to ' . Fee::class);
    }

    #[Test]
    public function itRejectsAnEntryWhoseSourceDoesNotMatchTheTransaction(): void
    {
        $foreignEntry = self::posted(self::charge('txn-2'));

        self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction(self::charge('txn-1'), $foreignEntry))
            ->thenFailsWith(LogicException::class);
    }

    #[Test]
    public function itRejectsABalancedEntryWhoseAmountContradictsTheTransaction(): void
    {
        $transaction = self::charge('txn-1'); // 42.00 GBP

        // Balanced, right source and timestamp, but posts 50.00 not 42.00.
        $wrongAmount = self::entryFor($transaction, self::gbp('50.00'), Instant::of(self::AT));

        self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($transaction, $wrongAmount))
            ->thenFailsWith(LogicException::class);
    }

    #[Test]
    public function itRejectsABalancedEntryWhoseCurrencyContradictsTheTransaction(): void
    {
        $transaction = self::charge('txn-1'); // GBP

        $wrongCurrency = self::entryFor($transaction, Money::of('42.00', 'USD'), Instant::of(self::AT));

        self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($transaction, $wrongCurrency))
            ->thenFailsWith(LogicException::class);
    }

    #[Test]
    public function itRejectsAnEntryWhoseTimestampContradictsTheTransaction(): void
    {
        $transaction = self::charge('txn-1');

        $wrongTime = self::entryFor($transaction, self::gbp('42.00'), Instant::of(self::AT + 1));

        self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($transaction, $wrongTime))
            ->thenFailsWith(LogicException::class);
    }

    #[Test]
    public function itRejectsReopeningAnAccountCodeWithADifferentClassification(): void
    {
        // 'accounts_receivable' is already open as an Asset, from the placement posting.
        $conflicting = JournalSource::fromEvent('billing.order.placed:order-2');
        $reclassifying = JournalEntry::of($conflicting, Instant::of(self::AT), new Vector([
            JournalLine::debit(self::chart()->revenue(), self::gbp('10.00')),
            JournalLine::credit(
                new AccountReference(AccountType::Liability, 'accounts_receivable'),
                self::gbp('10.00'),
            ),
        ]));

        self::scenario()
            ->given(...self::placementRecorded(JournalSource::fromEvent('billing.order.placed:order-1')))
            ->when(static fn(Ledger $ledger) => $ledger->recordEntry($conflicting, $reclassifying))
            ->thenFailsWith(LogicException::class, 'cannot be reclassified');
    }

    /**
     * Guard-before-record across lines. Every line in the test above names an account
     * the placement already opened, so the conflict is reached before anything new could
     * be recorded. Here the *first* line opens a fresh code and the second reclassifies:
     * an aggregate that walked the lines recording as it went would release
     * `AccountOpened` for `bank` — serialized name `billing.ledger.account_opened` — and advance
     * its version before refusing, writing a bug into permanent, immutable history.
     *
     * `thenFailsWith()`'s empty-buffer half is the whole assertion here; the exception
     * type was never in doubt.
     */
    #[Test]
    public function aReclassifyingEntryRecordsNothingEvenWhenAnEarlierLineOpensAFreshAccount(): void
    {
        $conflicting = JournalSource::fromEvent('billing.order.placed:order-2');
        $freshThenReclassifying = JournalEntry::of($conflicting, Instant::of(self::AT), new Vector([
            // 'bank' has never been seen; 'accounts_receivable' is open as an Asset.
            JournalLine::debit(new AccountReference(AccountType::Asset, 'bank'), self::gbp('10.00')),
            JournalLine::credit(
                new AccountReference(AccountType::Liability, 'accounts_receivable'),
                self::gbp('10.00'),
            ),
        ]));

        self::scenario()
            ->given(...self::placementRecorded(JournalSource::fromEvent('billing.order.placed:order-1')))
            ->when(static fn(Ledger $ledger) => $ledger->recordEntry($conflicting, $freshThenReclassifying))
            ->thenFailsWith(LogicException::class, 'cannot be reclassified');
    }

    #[Test]
    public function itRejectsRecordingTheSameTransactionTwiceEvenAfterReconstitution(): void
    {
        $transaction = self::charge('txn-1');

        self::scenario()
            // `given()` *is* reconstitution: the dedup key is rebuilt by
            // applyJournalEntryPosted during replay, not carried in command-path state.
            ->given(...self::chargeRecorded($transaction))
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($transaction, self::posted($transaction)))
            ->thenFailsWith(LogicException::class);
    }

    /**
     * A refusal raised by an `apply*` method rather than a command: this history cannot
     * be reduced to a coherent state at all. There is no recorded-nothing half to assert
     * — replay never touches `recordThat()`.
     */
    #[Test]
    public function itRejectsAStreamThatReopensAnAccountCodeWithADifferentClassification(): void
    {
        self::scenario()
            ->given(
                new AccountOpened(new AccountReference(AccountType::Asset, 'accounts_receivable')),
                new AccountOpened(new AccountReference(AccountType::Liability, 'accounts_receivable')),
            )
            ->thenReplayFailsWith(LogicException::class, 'Ledger stream is corrupt');
    }

    // --- Persistence -------------------------------------------------------

    #[Test]
    public function itPersistsAAgencyPlacementPostingEndToEnd(): void
    {
        // Direct style: a repository round-trip, asserting the persisted version.
        $repository = self::repository();
        $ledger = Ledger::open(LedgerId::fromString('ledger-1'));
        $source = JournalSource::fromEvent('billing.order.placed:order-2');
        $entry = new AgencyPostingPolicy()->postPlacement(
            $source,
            Instant::of(self::AT),
            new AgencyComponents(
                Provider::fromString('acme_principal'),
                self::gbp('80.00'),
                self::gbp('15.00'),
                self::gbp('5.00'),
            ),
            new AgencyChartOfAccounts(),
        );

        $ledger->recordEntry($source, $entry);
        $repository->persist($ledger);

        $reconstituted = $repository->retrieve(LedgerId::fromString('ledger-1'));

        // AR + principal_creditor + fee_income + commission_income opened, + 1 posted = 5 events.
        self::assertSame(5, $reconstituted->aggregateRootVersion());
    }

    /**
     * @return EventSourcedAggregateRootRepository<Ledger>
     */
    private static function repository(): EventSourcedAggregateRootRepository
    {
        return new EventSourcedAggregateRootRepository(Ledger::class, new InMemoryMessageRepository());
    }
}
