<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Refunds;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Refund;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundToBalance;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Refunds\RefundDestination;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Refunds\RefundTransactionFactory;
use JoelButcher\Ledger\Contracts\TransactionId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(RefundTransactionFactory::class)]
final class RefundTransactionFactoryTest extends TestCase
{
    private function charge(): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1');
    }

    #[Test]
    public function itProducesAnImmutableRefundTransactionLinkedToTheOriginatingCharge(): void
    {
        $transaction = RefundTransactionFactory::forSucceededRefund(
            RefundId::fromString('refund-1'),
            RefundDestination::Gateway,
            $this->charge(),
            Money::of('42.00', 'GBP'),
            TransactionId::fromString('txn-1'),
            Instant::of(1_750_000_000),
        );

        self::assertTrue($transaction->id->equals(TransactionId::fromString('txn-1')));
        self::assertInstanceOf(Refund::class, $transaction->type);
        self::assertTrue($transaction->money->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertTrue($transaction->externalRef->equals($this->charge()));
        self::assertTrue($transaction->occurredAt->isEqualTo(Instant::of(1_750_000_000)));
    }

    #[Test]
    public function aRefundFactCarriesTheTaxItIsGivenOnEitherRoute(): void
    {
        $vat = [new TaxTotal('VAT', Money::of('7.00', 'GBP'))];

        foreach ([RefundDestination::Gateway, RefundDestination::CustomerBalance] as $destination) {
            $transaction = RefundTransactionFactory::forSucceededRefund(
                RefundId::fromString('refund-1'),
                $destination,
                $this->charge(),
                Money::of('42.00', 'GBP'),
                TransactionId::fromString('txn-1'),
                Instant::of(1_750_000_000),
                $vat,
            );

            self::assertSame($vat, $transaction->taxes);
        }
    }

    #[Test]
    public function aRefundStatingNoTaxPostsItsGrossWhole(): void
    {
        $transaction = RefundTransactionFactory::forSucceededRefund(
            RefundId::fromString('refund-1'),
            RefundDestination::Gateway,
            $this->charge(),
            Money::of('42.00', 'GBP'),
            TransactionId::fromString('txn-1'),
            Instant::of(1_750_000_000),
        );

        self::assertSame([], $transaction->taxes);
    }

    #[Test]
    public function itStampsRefundProvenanceCarryingTheRefundId(): void
    {
        $transaction = RefundTransactionFactory::forSucceededRefund(
            RefundId::fromString('refund-99'),
            RefundDestination::Gateway,
            $this->charge(),
            Money::of('10.00', 'GBP'),
            TransactionId::fromString('txn-2'),
            Instant::of(1_750_000_000),
        );

        self::assertSame(ProvenanceType::Refund->value, $transaction->provenance->type);
        self::assertSame('refund-99', $transaction->provenance->reference);
    }

    #[Test]
    public function itRejectsANonPositiveAmountThroughTheTransactionInvariant(): void
    {
        $this->expectException(InvalidArgumentException::class);

        RefundTransactionFactory::forSucceededRefund(
            RefundId::fromString('refund-1'),
            RefundDestination::Gateway,
            $this->charge(),
            Money::zero('GBP'),
            TransactionId::fromString('txn-1'),
            Instant::of(1_750_000_000),
        );
    }

    #[Test]
    public function aRefundSettledOntoStoredBalanceIsADifferentLedgerFactFromAGatewayRefund(): void
    {
        // Not a Refund: no money leaves the bank, so the contra side is the
        // customer-balance liability rather than the gateway clearing account.
        $transaction = RefundTransactionFactory::forSucceededRefund(
            RefundId::fromString('refund-1'),
            RefundDestination::CustomerBalance,
            $this->charge(),
            Money::of('42.00', 'GBP'),
            TransactionId::fromString('txn-1'),
            Instant::of(1_750_000_000),
        );

        self::assertInstanceOf(RefundToBalance::class, $transaction->type);
        // Still anchored to the charge it reverses, and still traceable to the refund.
        self::assertTrue($transaction->externalRef->equals($this->charge()));
        self::assertSame(ProvenanceType::Refund->value, $transaction->provenance->type);
        self::assertSame('refund-1', $transaction->provenance->reference);
    }

    #[Test]
    public function aReversedRefundTakesTheRefundBackOutWithTheTaxItRelieved(): void
    {
        $vat = [new TaxTotal('VAT', Money::of('7.00', 'GBP'))];

        $transaction = RefundTransactionFactory::forReversedRefund(
            RefundId::fromString('refund-1'),
            $this->charge(),
            Money::of('42.00', 'GBP'),
            TransactionId::fromString('txn-r'),
            Instant::of(1_750_000_000),
            $vat,
        );

        self::assertTrue($transaction->id->equals(TransactionId::fromString('txn-r')));
        self::assertInstanceOf(RefundReversal::class, $transaction->type);
        self::assertTrue($transaction->money->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertTrue($transaction->externalRef->equals($this->charge()));
        self::assertSame(ProvenanceType::Refund->value, $transaction->provenance->type);
        self::assertSame('refund-1', $transaction->provenance->reference);
        self::assertTrue($transaction->occurredAt->isEqualTo(Instant::of(1_750_000_000)));
        self::assertEquals($vat, $transaction->taxes);
    }

    #[Test]
    public function aReversedRefundThatStatedNoTaxCarriesNone(): void
    {
        $transaction = RefundTransactionFactory::forReversedRefund(
            RefundId::fromString('refund-1'),
            $this->charge(),
            Money::of('42.00', 'GBP'),
            TransactionId::fromString('txn-r'),
            Instant::of(1_750_000_000),
        );

        self::assertSame([], $transaction->taxes);
    }
}
