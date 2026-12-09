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
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\Events\AccountingPeriodClosed;
use JoelButcher\Billing\Core\Ledger\Events\AccountOpened;
use JoelButcher\Billing\Core\Ledger\Events\AgencyPlacementBooked;
use JoelButcher\Billing\Core\Ledger\Events\AgencyPlacementReversed;
use JoelButcher\Billing\Core\Ledger\Events\JournalEntryPosted;
use JoelButcher\Billing\Core\Ledger\Events\TaxPassThroughElected;
use JoelButcher\Billing\Core\Ledger\Events\TaxPassThroughRevoked;
use JoelButcher\Billing\Core\Ledger\Events\TransactionRecorded;
use JoelButcher\Billing\Core\Ledger\LedgerEventNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;

#[CoversClass(TransactionRecorded::class)]
#[CoversClass(AccountOpened::class)]
#[CoversClass(AccountingPeriodClosed::class)]
#[CoversClass(JournalEntryPosted::class)]
#[CoversClass(LedgerEventNames::class)]
final class LedgerEventsTest extends TestCase
{
    #[Test]
    public function transactionRecordedRoundTripsThroughItsPayload(): void
    {
        $event = new TransactionRecorded($this->transaction());

        self::assertSame('charge', $event->toPayload()['type']);

        $rebuilt = TransactionRecorded::fromPayload($event->toPayload());
        self::assertTrue($rebuilt->transaction->equals($this->transaction()));
        self::assertInstanceOf(Charge::class, $rebuilt->transaction->type);
        self::assertTrue($rebuilt->transaction->money->isEqualTo(Money::of('42.00', 'GBP')));
    }

    #[Test]
    public function accountingPeriodClosedRoundTripsThroughItsPayload(): void
    {
        $event = new AccountingPeriodClosed(new AccountingPeriod('2026-01', Instant::of(1_767_225_600)));

        self::assertSame(
            ['label' => '2026-01', 'closes_at' => ['second' => 1_767_225_600, 'nano' => 0]],
            $event->toPayload(),
        );

        $rebuilt = AccountingPeriodClosed::fromPayload($event->toPayload());

        self::assertSame('2026-01', $rebuilt->period->label);
        self::assertTrue($rebuilt->period->closesAt->isEqualTo(Instant::of(1_767_225_600)));
    }

    #[Test]
    public function accountOpenedRoundTripsThroughItsPayload(): void
    {
        $event = new AccountOpened(new AccountReference(AccountType::Asset, 'gateway_clearing:stripe'));

        self::assertSame(['type' => 'asset', 'code' => 'gateway_clearing:stripe'], $event->toPayload());

        $rebuilt = AccountOpened::fromPayload($event->toPayload());
        self::assertTrue($rebuilt->account->equals(new AccountReference(
            AccountType::Asset,
            'gateway_clearing:stripe',
        )));
    }

    #[Test]
    public function journalEntryPostedRoundTripsThroughItsPayload(): void
    {
        $event = new JournalEntryPosted($this->entry());

        $rebuilt = JournalEntryPosted::fromPayload($event->toPayload());
        self::assertTrue(
            $rebuilt->entry->source->equals(JournalSource::fromTransaction(TransactionId::fromString('txn-1'))),
        );
        self::assertCount(2, $rebuilt->entry->lines);
        self::assertTrue($rebuilt->entry->lines->at(0)->isDebit());
        self::assertSame('accounts_receivable', $rebuilt->entry->lines->at(0)->account->code);
    }

    #[Test]
    public function theEventNameMapPinsEveryStableSerializedName(): void
    {
        self::assertSame(
            [
                TransactionRecorded::class => 'billing.ledger.transaction_recorded',
                AccountOpened::class => 'billing.ledger.account_opened',
                JournalEntryPosted::class => 'billing.ledger.journal_entry_posted',
                AccountingPeriodClosed::class => 'billing.ledger.accounting_period_closed',
                AgencyPlacementBooked::class => 'billing.agency_placement.booked',
                AgencyPlacementReversed::class => 'billing.agency_placement.reversed',
                TaxPassThroughElected::class => 'billing.principal_terms.tax_pass_through_elected',
                TaxPassThroughRevoked::class => 'billing.principal_terms.tax_pass_through_revoked',
            ],
            LedgerEventNames::MAP,
        );
    }

    private function transaction(): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-1'),
            new Charge(),
            Money::of('42.00', 'GBP'),
            new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1'),
            new Provenance(ProvenanceType::Payment, 'pay_1'),
            Instant::of(1_750_000_000),
        );
    }

    private function entry(): JournalEntry
    {
        return JournalEntry::of(
            JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
            Instant::of(1_750_000_000),
            new Vector([
                JournalLine::debit(
                    new AccountReference(AccountType::Asset, 'accounts_receivable'),
                    Money::of('42.00', 'GBP'),
                ),
                JournalLine::credit(new AccountReference(AccountType::Income, 'revenue'), Money::of('42.00', 'GBP')),
            ]),
        );
    }
}
