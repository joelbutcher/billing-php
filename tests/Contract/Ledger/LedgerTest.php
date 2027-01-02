<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CreditNote;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\AgencyChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\AgencyComponents;
use JoelButcher\Billing\Core\Ledger\AgencyPostingPolicy;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Testing\Scenario\AggregateScenario;
use JoelButcher\Billing\Tests\Contract\Ledger\Fixtures\RegistryOnlyType;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\LedgerAggregateRoot;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Contracts\UnsupportedTransactionType;
use JoelButcher\Ledger\Core\Events\AccountOpened;
use JoelButcher\Ledger\Core\Events\JournalEntryPosted;
use JoelButcher\Ledger\Core\Events\TransactionRecorded;
use JoelButcher\Ledger\Infra\Ledger;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;
use Psl\Exception\InvariantViolationException;

#[CoversNothing]
final class LedgerTest extends TestCase
{
    private const int AT = 1_750_000_000;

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
            ->thenFailsWith(InvariantViolationException::class, 'total does not match the transaction amount');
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
    public function aTransactionWhoseTypeReusesABuiltInWireNameRecordsNothing(): void
    {
        $transaction = self::transactionOf(new RegistryOnlyType('fee'));
        $entry = self::entryFor($transaction, self::gbp('42.00'), Instant::of(self::AT));

        self::scenario()
            ->when(static fn(Ledger $ledger) => $ledger->recordTransaction($transaction, $entry))
            ->thenFailsWith(UnsupportedTransactionType::class, 'is registered to ' . Fee::class);
    }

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

        $ledger->recordEntry($source, $entry)->expect('the period is open');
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
