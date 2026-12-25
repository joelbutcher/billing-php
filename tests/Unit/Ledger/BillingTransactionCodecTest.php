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
use JoelButcher\Billing\Contracts\Ledger\UnsupportedTransactionType;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\BillingTransactionCodec;
use JoelButcher\Ledger\Contracts\Direction;
use JoelButcher\Ledger\Contracts\PostedTransaction;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Contracts\TransactionType as LedgerTransactionType;
use JoelButcher\Ledger\Contracts\UnsupportedTransactionType as LedgerUnsupportedTransactionType;
use JoelButcher\Ledger\Core\TransactionTypeRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The codec that keeps `billing.ledger.transaction_recorded` in the shape billing
 * has stored since its first release.
 */
#[CoversClass(BillingTransactionCodec::class)]
#[CoversClass(UnsupportedTransactionType::class)]
final class BillingTransactionCodecTest extends TestCase
{
    #[Test]
    public function itStoresBillingsFactsAndNoOneElses(): void
    {
        $codec = new BillingTransactionCodec();

        self::assertTrue($codec->supports(self::credit([])));
        self::assertFalse($codec->supports(
            new PostedTransaction(
                TransactionId::fromString('txn-1'),
                new Charge(),
                Money::of('1.00', 'GBP'),
                new Provenance('manual', 'm-1'),
                Instant::of(1_750_000_000),
            ),
        ));
    }

    #[Test]
    public function anUntaxedFactIsStoredWithNoTaxesKeyAndTheExternalReferenceBeforeItsProvenance(): void
    {
        self::assertSame(
            [
                'id' => 'txn-1',
                'type' => 'credit_note',
                'money' => ['amount' => '70.00', 'currency' => 'GBP'],
                'external_ref' => ['provider' => 'internal', 'type' => 'balance', 'id' => 'bal_1'],
                'provenance' => ['type' => 'customer_balance', 'reference' => 'cbal_1'],
                'occurred_at' => ['second' => 1_750_000_000, 'nano' => 5],
            ],
            new BillingTransactionCodec()->encode(self::credit([]), 'credit_note'),
        );
    }

    /**
     * The ledger records a fact only if its payload reads back as the same payload,
     * so the breakdown, negative codes included, must survive the trip exactly.
     */
    #[Test]
    public function aBreakdownWithTaxTheFactStillOwesReadsBackAsTheSamePayload(): void
    {
        $codec = new BillingTransactionCodec();
        $credit = self::credit([
            new TaxTotal('VAT_STD', Money::of('20.00', 'GBP')),
            new TaxTotal('VAT_RED', Money::of('-2.38', 'GBP')),
        ]);
        $stored = $codec->encode($credit, 'credit_note');

        self::assertSame(
            [
                ['code' => 'VAT_STD', 'amount' => ['amount' => '20.00', 'currency' => 'GBP']],
                ['code' => 'VAT_RED', 'amount' => ['amount' => '-2.38', 'currency' => 'GBP']],
            ],
            $stored['taxes'] ?? null,
        );

        $read = $codec->decode($stored, new CreditNote());

        self::assertSame($stored, $codec->encode($read, 'credit_note'));
        self::assertEquals($credit->taxes, $read->taxes);
        self::assertTrue($read->externalRef->equals($credit->externalRef));
        self::assertTrue($read->provenance->equals($credit->provenance));

        TransactionTypeRegistry::global()->assertRecordable($credit);
    }

    #[Test]
    public function itWritesTheWireNameItIsGiven(): void
    {
        self::assertSame('x_alias', new BillingTransactionCodec()->encode(self::credit([]), 'x_alias')['type']);
    }

    #[Test]
    public function itRefusesToStoreAFactThatIsNotBillings(): void
    {
        $this->expectException(LedgerUnsupportedTransactionType::class);
        $this->expectExceptionMessage(
            'The codec '
            . BillingTransactionCodec::class
            . ' registered for the transaction type wire name "charge" cannot store the fact: it does not support '
            . PostedTransaction::class
            . '.',
        );

        new BillingTransactionCodec()->encode(
            new PostedTransaction(
                TransactionId::fromString('txn-1'),
                new Charge(),
                Money::of('1.00', 'GBP'),
                new Provenance('manual', 'm-1'),
                Instant::of(1_750_000_000),
            ),
            'charge',
        );
    }

    #[Test]
    public function itRefusesToReadAFactOfATypeWithoutBillingsContract(): void
    {
        $type = new readonly class implements LedgerTransactionType {
            public function wireName(): string
            {
                return 'x_ledger_only';
            }

            public function direction(): Direction
            {
                return Direction::Forward;
            }
        };

        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage(
            'Transaction type '
            . $type::class
            . ' under the wire name "x_ledger_only" does not implement '
            . TransactionType::class
            . ', so billing cannot post or store a fact of it.',
        );

        new BillingTransactionCodec()->decode(
            new BillingTransactionCodec()->encode(self::credit([]), 'x_ledger_only'),
            $type,
        );
    }

    /**
     * @param list<TaxTotal> $taxes
     */
    private static function credit(array $taxes): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-1'),
            new CreditNote(),
            Money::of('70.00', 'GBP'),
            new ExternalRef(Provider::fromString('internal'), 'balance', 'bal_1'),
            new Provenance(ProvenanceType::CustomerBalance, 'cbal_1'),
            Instant::of(1_750_000_000, 5),
            $taxes,
        );
    }
}
