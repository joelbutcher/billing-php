<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CreditNote;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Infra\Shared\BillingClassNames;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Core\Events\TransactionRecorded;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class LedgerEventSerializationTest extends TestCase
{
    #[Test]
    public function ledgerEventsSerializeUnderTheirStableNamesAndRoundTrip(): void
    {
        $serializer = new ConstructingMessageSerializer(BillingClassNames::inflector());
        $event = new TransactionRecorded(
            new Transaction(
                TransactionId::fromString('txn-1'),
                new Charge(),
                Money::of('42.00', 'GBP'),
                new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1'),
                new Provenance(ProvenanceType::Payment, 'pay_1'),
                Instant::of(1_750_000_000),
            ),
        );

        /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $serialized */
        $serialized = $serializer->serializeMessage(new Message($event));

        self::assertSame(
            'billing.ledger.transaction_recorded',
            $serialized['headers'][Header::EVENT_TYPE] ?? null,
            'The stored event type must be the published-language name, not the class name.',
        );

        $roundTripped = $serializer->unserializePayload($serialized)->payload();

        self::assertInstanceOf(TransactionRecorded::class, $roundTripped);
        self::assertInstanceOf(Transaction::class, $roundTripped->transaction);
        self::assertTrue($roundTripped->transaction->money->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertTrue($roundTripped->transaction->id->equals(TransactionId::fromString('txn-1')));
    }

    /**
     * @return iterable<string, array{list<TaxTotal>, array<string, mixed>}>
     */
    public static function storedTransactionBytes(): iterable
    {
        $untaxed = [
            'id' => 'txn-3',
            'type' => 'credit_note',
            'money' => ['amount' => '120.00', 'currency' => 'GBP'],
            'external_ref' => ['provider' => 'stripe', 'type' => 'balance', 'id' => 'bal_1'],
            'provenance' => ['type' => 'customer_balance', 'reference' => 'cbal_1'],
            'occurred_at' => ['second' => 1_750_000_000, 'nano' => 0],
        ];

        yield 'without a tax breakdown' => [[], $untaxed];
        yield 'with a tax breakdown' => [
            [new TaxTotal('VAT_STD', Money::of('20.00', 'GBP'))],
            [...$untaxed, 'taxes' => [['code' => 'VAT_STD', 'amount' => ['amount' => '20.00', 'currency' => 'GBP']]]],
        ];
    }

    /**
     * The stored bytes of `billing.ledger.transaction_recorded`, pinned both ways. A fact with
     * no tax breakdown is stored exactly as every transaction before the
     * breakdown existed — no `taxes` key at all — and a fact with one adds it,
     * last, in the per-code shape the order events already store.
     *
     * @param list<TaxTotal> $taxes
     * @param array<string, mixed> $bytes
     */
    #[Test]
    #[DataProvider('storedTransactionBytes')]
    public function aRecordedTransactionStoresItsTaxBreakdownOnlyWhenItHasOne(array $taxes, array $bytes): void
    {
        $serializer = new ConstructingMessageSerializer(BillingClassNames::inflector());
        $event = new TransactionRecorded(
            new Transaction(
                TransactionId::fromString('txn-3'),
                new CreditNote(),
                Money::of('120.00', 'GBP'),
                new ExternalRef(Provider::fromString('stripe'), 'balance', 'bal_1'),
                new Provenance(ProvenanceType::CustomerBalance, 'cbal_1'),
                Instant::of(1_750_000_000),
                $taxes,
            ),
        );

        /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $serialized */
        $serialized = $serializer->serializeMessage(new Message($event));

        self::assertSame($bytes, $serialized['payload']);

        $roundTripped = $serializer->unserializePayload($serialized)->payload();

        self::assertInstanceOf(TransactionRecorded::class, $roundTripped);
        self::assertInstanceOf(Transaction::class, $roundTripped->transaction);
        self::assertEquals($taxes, $roundTripped->transaction->taxes);
        self::assertSame($bytes, $roundTripped->toPayload());
    }
}
