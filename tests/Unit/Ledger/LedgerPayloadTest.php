<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CreditNote;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\LedgerPayload;
use JoelButcher\Billing\Tests\Contract\Ledger\Fixtures\RegistryOnlyType;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Contracts\UnsupportedTransactionType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ValueError;

#[CoversClass(LedgerPayload::class)]
final class LedgerPayloadTest extends TestCase
{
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

    /**
     * The ledger reads any lower_snake_case provenance kind; billing reads only its
     * own, as it always has.
     */
    #[Test]
    public function aStoredProvenanceOfAKindBillingNeverWroteIsRefused(): void
    {
        $this->expectException(ValueError::class);

        LedgerPayload::provenanceFrom(['type' => 'lease', 'reference' => 'lease-7']);
    }

    #[Test]
    public function provenanceEncodesToItsWireShapeAndBack(): void
    {
        $provenance = new Provenance(ProvenanceType::Settlement, 'settle_9');

        self::assertSame(['type' => 'settlement', 'reference' => 'settle_9'], LedgerPayload::provenance($provenance));
        self::assertTrue(LedgerPayload::provenanceFrom(LedgerPayload::provenance($provenance))->equals($provenance));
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
     * {@see \JoelButcher\Ledger\Core\LedgerPolicy::assertCanRecordTransaction()}.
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
