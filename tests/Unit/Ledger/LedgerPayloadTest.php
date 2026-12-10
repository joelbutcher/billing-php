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
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CreditNote;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee;
use JoelButcher\Billing\Contracts\Ledger\UnsupportedTransactionType;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\LedgerPayload;
use JoelButcher\Billing\Tests\Contract\Ledger\Fixtures\RegistryOnlyType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;

#[CoversClass(LedgerPayload::class)]
final class LedgerPayloadTest extends TestCase
{
    #[Test]
    public function anAccountingPeriodRoundTripsThroughItsWireShape(): void
    {
        $period = new AccountingPeriod('2026-01', Instant::of(1_767_225_600));

        self::assertSame(
            ['label' => '2026-01', 'closes_at' => ['second' => 1_767_225_600, 'nano' => 0]],
            LedgerPayload::accountingPeriod($period),
        );

        $decoded = LedgerPayload::accountingPeriodFrom(LedgerPayload::accountingPeriod($period));

        self::assertSame('2026-01', $decoded->label);
        self::assertTrue($decoded->closesAt->isEqualTo($period->closesAt));
    }

    #[Test]
    public function externalRefEncodesToItsWireShapeAndBack(): void
    {
        $ref = new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1');

        self::assertSame(
            ['provider' => 'stripe', 'type' => 'charge', 'id' => 'ch_1'],
            LedgerPayload::externalRef($ref),
        );
        self::assertTrue(LedgerPayload::externalRefFrom(LedgerPayload::externalRef($ref))->equals($ref));
    }

    #[Test]
    public function provenanceEncodesToItsWireShapeAndBack(): void
    {
        $provenance = new Provenance(ProvenanceType::Settlement, 'settle_9');

        self::assertSame(['type' => 'settlement', 'reference' => 'settle_9'], LedgerPayload::provenance($provenance));
        self::assertTrue(LedgerPayload::provenanceFrom(LedgerPayload::provenance($provenance))->equals($provenance));
    }

    #[Test]
    public function accountReferenceEncodesToItsWireShapeAndBack(): void
    {
        $account = new AccountReference(AccountType::ContraIncome, 'chargebacks');

        self::assertSame(
            ['type' => 'contra_income', 'code' => 'chargebacks'],
            LedgerPayload::accountReference($account),
        );
        self::assertTrue(LedgerPayload::accountReferenceFrom(LedgerPayload::accountReference($account))->equals(
            $account,
        ));
    }

    #[Test]
    public function transactionEncodesEveryFieldToItsWireShape(): void
    {
        $transaction = $this->transaction();

        self::assertSame(
            [
                'id' => 'txn-1',
                'type' => 'charge',
                'money' => ['amount' => '42.00', 'currency' => 'GBP'],
                'external_ref' => ['provider' => 'stripe', 'type' => 'charge', 'id' => 'ch_1'],
                'provenance' => ['type' => 'payment', 'reference' => 'pay_1'],
                'occurred_at' => ['second' => 1_750_000_000, 'nano' => 0],
            ],
            LedgerPayload::transaction($transaction),
        );
    }

    #[Test]
    public function transactionSurvivesAFullRoundTrip(): void
    {
        $transaction = $this->transaction();
        $rebuilt = LedgerPayload::transactionFrom(LedgerPayload::transaction($transaction));

        self::assertTrue($rebuilt->id->equals($transaction->id));
        self::assertInstanceOf(Charge::class, $rebuilt->type);
        self::assertTrue($rebuilt->money->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertTrue($rebuilt->externalRef->equals($transaction->externalRef));
        self::assertTrue($rebuilt->provenance->equals($transaction->provenance));
        self::assertTrue($rebuilt->occurredAt->isEqualTo($transaction->occurredAt));
    }

    /**
     * A breakdown is added under its own `taxes` key, after every key an untaxed
     * fact has, in the shape `billing.order.netted_to_credit` stores — signs included.
     */
    #[Test]
    public function aTaxedTransactionAddsItsBreakdownUnderItsOwnKey(): void
    {
        $transaction = new Transaction(
            TransactionId::fromString('txn-2'),
            new CreditNote(),
            Money::of('20.00', 'GBP'),
            new ExternalRef(Provider::fromString('stripe'), 'balance', 'bal_1'),
            new Provenance(ProvenanceType::CustomerBalance, 'cbal_1'),
            Instant::of(1_750_000_000),
            [new TaxTotal('VAT_STD', Money::of('4.00', 'GBP')), new TaxTotal('VAT_RED', Money::of('-1.00', 'GBP'))],
        );

        $encoded = LedgerPayload::transaction($transaction);

        self::assertSame(
            [
                'id' => 'txn-2',
                'type' => 'credit_note',
                'money' => ['amount' => '20.00', 'currency' => 'GBP'],
                'external_ref' => ['provider' => 'stripe', 'type' => 'balance', 'id' => 'bal_1'],
                'provenance' => ['type' => 'customer_balance', 'reference' => 'cbal_1'],
                'occurred_at' => ['second' => 1_750_000_000, 'nano' => 0],
                'taxes' => [
                    ['code' => 'VAT_STD', 'amount' => ['amount' => '4.00', 'currency' => 'GBP']],
                    ['code' => 'VAT_RED', 'amount' => ['amount' => '-1.00', 'currency' => 'GBP']],
                ],
            ],
            $encoded,
        );

        $replayed = LedgerPayload::transactionFrom($encoded);

        self::assertCount(2, $replayed->taxes);
        self::assertSame('VAT_STD', $replayed->taxes[0]->code);
        self::assertTrue($replayed->taxes[0]->amount->isEqualTo(Money::of('4.00', 'GBP')));
        self::assertSame('VAT_RED', $replayed->taxes[1]->code);
        self::assertTrue($replayed->taxes[1]->amount->isEqualTo(Money::of('-1.00', 'GBP')));
        self::assertSame($encoded, LedgerPayload::transaction($replayed));
    }

    #[Test]
    public function aStoredTransactionWithNoTaxesKeyReplaysWithNoBreakdown(): void
    {
        self::assertSame([], LedgerPayload::transactionFrom(LedgerPayload::transaction($this->transaction()))->taxes);
    }

    /**
     * Every transaction wire name a stored fact may carry, written out literally
     * rather than read from a type, because the bytes already in storage are the
     * fixed point and the code is what has to match them.
     *
     * @return iterable<non-empty-string, array{non-empty-string}>
     */
    public static function storedWireNames(): iterable
    {
        foreach ([
            'charge',
            'refund',
            'fee',
            'payout',
            'chargeback',
            'chargeback_reversal',
            'additional_charge',
            'balance_credit',
            'balance_debit',
            'lender_advance',
            'advance_clawback',
            'commission',
            'principal_remittance',
            'dispute_fee',
            'refund_to_balance',
            'goodwill_credit',
            'credit_note',
            'write_off',
            'fee_reversal',
            'payout_reversal',
            'refund_reversal',
        ] as $wireName) {
            yield $wireName => [$wireName];
        }
    }

    /**
     * A stored transaction of every type replays and re-encodes to exactly the
     * bytes it was stored as. The type is decoded through the wire-name registry
     * and encoded from the type's own wire name, so this is what proves the move
     * from the enum's backed values to type objects left every stored fact readable and
     * every re-emitted one identical.
     *
     * @param non-empty-string $wireName
     */
    #[Test]
    #[DataProvider('storedWireNames')]
    public function aStoredTransactionOfEveryTypeReplaysToTheSameBytes(string $wireName): void
    {
        $stored = [
            'id' => 'txn-1',
            'type' => $wireName,
            'money' => ['amount' => '42.00', 'currency' => 'GBP'],
            'external_ref' => ['provider' => 'stripe', 'type' => 'charge', 'id' => 'ch_1'],
            'provenance' => ['type' => 'payment', 'reference' => 'pay_1'],
            'occurred_at' => ['second' => 1_750_000_000, 'nano' => 0],
        ];

        $replayed = LedgerPayload::transactionFrom($stored);

        self::assertSame($wireName, $replayed->type->wireName());
        self::assertSame($stored, LedgerPayload::transaction($replayed));
    }

    #[Test]
    public function aStoredTransactionOfAnUnregisteredTypeIsRefused(): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage('No transaction type is registered under the wire name "transfer".');

        LedgerPayload::transactionFrom([
            'id' => 'txn-1',
            'type' => 'transfer',
            'money' => ['amount' => '42.00', 'currency' => 'GBP'],
            'external_ref' => ['provider' => 'stripe', 'type' => 'charge', 'id' => 'ch_1'],
            'provenance' => ['type' => 'payment', 'reference' => 'pay_1'],
            'occurred_at' => ['second' => 1_750_000_000, 'nano' => 0],
        ]);
    }

    /**
     * Encoding is checked against the registry decoding uses, so a type nobody
     * registered cannot be serialized into a stream replay could not read back.
     *
     * This is the backstop, not the guard. It runs when a message is serialized,
     * after `recordThat()`; the ledger refuses the type before recording it, in
     * {@see \JoelButcher\Billing\Core\Ledger\LedgerPolicy::assertCanRecordTransaction()}.
     * The encode check still covers every other event that carries a transaction,
     * such as a settlement discrepancy.
     */
    #[Test]
    public function aTransactionOfAnUnregisteredTypeIsRefusedWhenEncoded(): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage('its wire name "transfer" is not registered');

        LedgerPayload::transaction($this->transaction(new RegistryOnlyType('transfer')));
    }

    /**
     * A type that reuses a built-in's wire name would encode without complaint
     * and replay as the built-in — a fee refund stored as `fee` would come back as
     * a {@see Fee} and post the opposite side.
     */
    #[Test]
    public function aTransactionWhoseTypeReusesABuiltInWireNameIsRefusedWhenEncoded(): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage('its wire name "fee" is registered to ' . Fee::class);

        LedgerPayload::transaction($this->transaction(new RegistryOnlyType('fee')));
    }

    #[Test]
    public function aDebitLineEncodesToItsWireShapeAndBack(): void
    {
        $line = JournalLine::debit(
            new AccountReference(AccountType::Asset, 'accounts_receivable'),
            Money::of('42.00', 'GBP'),
        );

        self::assertSame(
            [
                'account' => ['type' => 'asset', 'code' => 'accounts_receivable'],
                'amount' => ['amount' => '42.00', 'currency' => 'GBP'],
                'side' => 'debit',
            ],
            LedgerPayload::journalLine($line),
        );

        $rebuilt = LedgerPayload::journalLineFrom(LedgerPayload::journalLine($line));
        self::assertTrue($rebuilt->isDebit());
        self::assertSame('accounts_receivable', $rebuilt->account->code);
        self::assertTrue($rebuilt->amount->isEqualTo(Money::of('42.00', 'GBP')));
    }

    #[Test]
    public function aCreditLineRoundTripsPreservingItsSide(): void
    {
        $line = JournalLine::credit(new AccountReference(AccountType::Income, 'revenue'), Money::of('42.00', 'GBP'));

        self::assertSame('credit', LedgerPayload::journalLine($line)['side']);
        self::assertTrue(LedgerPayload::journalLineFrom(LedgerPayload::journalLine($line))->isCredit());
    }

    #[Test]
    public function aTransactionSourceEncodesToItsWireShapeAndBack(): void
    {
        $source = JournalSource::fromTransaction(TransactionId::fromString('txn-1'));

        self::assertSame(['type' => 'transaction', 'reference' => 'txn-1'], LedgerPayload::journalSource($source));
        self::assertTrue(LedgerPayload::journalSourceFrom(LedgerPayload::journalSource($source))->equals($source));
    }

    #[Test]
    public function anEventSourceEncodesToItsWireShapeAndBack(): void
    {
        $source = JournalSource::fromEvent('billing.order.placed:order-1');

        self::assertSame(
            ['type' => 'event', 'reference' => 'billing.order.placed:order-1'],
            LedgerPayload::journalSource($source),
        );

        $rebuilt = LedgerPayload::journalSourceFrom(LedgerPayload::journalSource($source));
        self::assertTrue($rebuilt->equals($source));
        self::assertFalse($rebuilt->isTransaction());
    }

    #[Test]
    public function aBalancedMultiLineEntryRoundTrips(): void
    {
        $entry = JournalEntry::of(
            JournalSource::fromEvent('billing.order.placed:order-1'),
            Instant::of(1_750_000_000),
            new Vector([
                JournalLine::debit(
                    new AccountReference(AccountType::Asset, 'accounts_receivable'),
                    Money::of('100.00', 'GBP'),
                ),
                JournalLine::credit(new AccountReference(AccountType::Income, 'revenue'), Money::of('99.99', 'GBP')),
                JournalLine::credit(new AccountReference(AccountType::Income, 'revenue'), Money::of('0.01', 'GBP')),
            ]),
        );

        $rebuilt = LedgerPayload::journalEntryFrom(LedgerPayload::journalEntry($entry));

        self::assertTrue($rebuilt->source->equals(JournalSource::fromEvent('billing.order.placed:order-1')));
        self::assertTrue($rebuilt->occurredAt->isEqualTo(Instant::of(1_750_000_000)));
        self::assertCount(3, $rebuilt->lines);
        self::assertTrue($rebuilt->lines->at(0)->isDebit());
        self::assertSame('accounts_receivable', $rebuilt->lines->at(0)->account->code);
        self::assertTrue($rebuilt->lines->at(2)->amount->isEqualTo(Money::of('0.01', 'GBP')));
    }

    private function transaction(TransactionType $type = new Charge()): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-1'),
            $type,
            Money::of('42.00', 'GBP'),
            new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1'),
            new Provenance(ProvenanceType::Payment, 'pay_1'),
            Instant::of(1_750_000_000),
        );
    }
}
