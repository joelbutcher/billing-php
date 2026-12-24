<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Payments;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Chargeback;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\DisputeFee;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Payments\Event\PaymentCaptured;
use JoelButcher\Billing\Core\Payments\Event\PaymentConfirmed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputeFeeCharged;
use JoelButcher\Billing\Core\Payments\PaymentTransactionFactory;
use JoelButcher\Ledger\Contracts\TransactionId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(PaymentTransactionFactory::class)]
final class PaymentTransactionFactoryTest extends TestCase
{
    private function ref(string $type = 'charge', string $id = 'ch_1'): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), $type, $id);
    }

    #[Test]
    public function aCaptureEventProducesAChargeFactProvenancedToThePayment(): void
    {
        $event = new PaymentCaptured(Money::of('42.00', 'GBP'), $this->ref(), 'evt-1', Instant::of(1_750_000_000));

        $transaction = PaymentTransactionFactory::fromCaptured(
            $event,
            TransactionId::fromString('txn-1'),
            PaymentId::fromString('pay-1'),
        );

        self::assertTrue($transaction->id->equals(TransactionId::fromString('txn-1')));
        self::assertInstanceOf(Charge::class, $transaction->type);
        self::assertTrue($transaction->money->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertTrue($transaction->externalRef->equals($this->ref()));
        self::assertSame(ProvenanceType::Payment->value, $transaction->provenance->type);
        self::assertSame('pay-1', $transaction->provenance->reference);
        self::assertTrue($transaction->occurredAt->isEqualTo(Instant::of(1_750_000_000)));
    }

    #[Test]
    public function aConfirmedCollectionProducesAChargeFact(): void
    {
        $event = new PaymentConfirmed(
            Money::of('42.00', 'GBP'),
            $this->ref('collection', 'co_1'),
            'evt-9',
            Instant::of(1_750_000_500),
        );

        $transaction = PaymentTransactionFactory::fromConfirmed(
            $event,
            TransactionId::fromString('txn-2'),
            PaymentId::fromString('pay-1'),
        );

        self::assertInstanceOf(Charge::class, $transaction->type);
        self::assertTrue($transaction->externalRef->equals($this->ref('collection', 'co_1')));
        self::assertSame('pay-1', $transaction->provenance->reference);
        self::assertTrue($transaction->occurredAt->isEqualTo(Instant::of(1_750_000_500)));
    }

    #[Test]
    public function aDisputeEventProducesAChargebackFactProvenancedToThePayment(): void
    {
        $event = new PaymentDisputed(
            Money::of('42.00', 'GBP'),
            $this->ref('indemnity', 'ic_1'),
            'evt-4',
            Instant::of(1_750_100_000),
        );

        $transaction = PaymentTransactionFactory::fromDisputed(
            $event,
            TransactionId::fromString('txn-3'),
            PaymentId::fromString('pay-1'),
        );

        self::assertInstanceOf(Chargeback::class, $transaction->type);
        self::assertSame(ProvenanceType::Payment->value, $transaction->provenance->type);
        self::assertSame('pay-1', $transaction->provenance->reference);
        self::assertTrue($transaction->money->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertTrue($transaction->occurredAt->isEqualTo(Instant::of(1_750_100_000)));
    }

    #[Test]
    public function aDisputeFeeEventProducesADisputeFeeFactProvenancedToThePayment(): void
    {
        // The whole point of the type: the fee keeps its provenance back to the payment it was
        // charged for, instead of arriving later as an anonymous `Fee` on a payout report with
        // its origin lost — and it posts to dispute_fees, never pooled into processing cost.
        $event = new PaymentDisputeFeeCharged(
            Money::of('15.00', 'GBP'),
            $this->ref('dispute_fee', 'fee_1'),
            'evt-5',
            Instant::of(1_750_200_000),
        );

        $transaction = PaymentTransactionFactory::fromDisputeFeeCharged(
            $event,
            TransactionId::fromString('txn-4'),
            PaymentId::fromString('pay-1'),
        );

        self::assertInstanceOf(DisputeFee::class, $transaction->type);
        self::assertTrue($transaction->money->isEqualTo(Money::of('15.00', 'GBP')));
        self::assertTrue($transaction->externalRef->equals($this->ref('dispute_fee', 'fee_1')));
        self::assertSame(ProvenanceType::Payment->value, $transaction->provenance->type);
        self::assertSame('pay-1', $transaction->provenance->reference);
        self::assertTrue($transaction->occurredAt->isEqualTo(Instant::of(1_750_200_000)));
    }
}
