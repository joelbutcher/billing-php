<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\CustomerBalance;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\CustomerBalance\ShortfallReleaseReason;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\CustomerBalance\Command\ApplyBalanceToOrder;
use JoelButcher\Billing\Core\CustomerBalance\Command\CreditBalance;
use JoelButcher\Billing\Core\CustomerBalance\Command\DebitBalance;
use JoelButcher\Billing\Core\CustomerBalance\Command\DebitBalanceForCharge;
use JoelButcher\Billing\Core\CustomerBalance\Command\IngestGatewayApplication;
use JoelButcher\Billing\Core\CustomerBalance\Command\PushGatewayCredit;
use JoelButcher\Billing\Core\CustomerBalance\Command\ReconcileMirror;
use JoelButcher\Billing\Core\CustomerBalance\Command\RecordBalanceShortfall;
use JoelButcher\Billing\Core\CustomerBalance\Command\RecordOwedPaidElsewhere;
use JoelButcher\Billing\Core\CustomerBalance\Command\RecoverChargeback;
use JoelButcher\Billing\Core\CustomerBalance\Command\ReleaseBalanceShortfall;
use JoelButcher\Billing\Core\CustomerBalance\Command\RestoreChargebackRecovery;
use JoelButcher\Billing\Core\CustomerBalance\Command\ReverseApplication;
use JoelButcher\Billing\Core\CustomerBalance\Command\SettleShortfallsFromCredit;
use JoelButcher\Billing\Core\CustomerBalance\Command\StopSettlingShortfallsFromCredit;
use JoelButcher\Billing\Core\CustomerBalance\Command\WriteOffOwed;
use JoelButcher\Billing\Core\CustomerBalance\Command\WriteOffShortfall;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(CreditBalance::class)]
#[CoversClass(DebitBalance::class)]
#[CoversClass(DebitBalanceForCharge::class)]
#[CoversClass(ApplyBalanceToOrder::class)]
#[CoversClass(ReverseApplication::class)]
#[CoversClass(PushGatewayCredit::class)]
#[CoversClass(IngestGatewayApplication::class)]
#[CoversClass(ReconcileMirror::class)]
#[CoversClass(RecoverChargeback::class)]
#[CoversClass(RestoreChargebackRecovery::class)]
#[CoversClass(SettleShortfallsFromCredit::class)]
#[CoversClass(StopSettlingShortfallsFromCredit::class)]
#[CoversClass(RecordBalanceShortfall::class)]
#[CoversClass(RecordOwedPaidElsewhere::class)]
#[CoversClass(WriteOffOwed::class)]
#[CoversClass(ReleaseBalanceShortfall::class)]
#[CoversClass(WriteOffShortfall::class)]
final class CustomerBalanceCommandsTest extends TestCase
{
    private static function id(): CustomerBalanceId
    {
        return CustomerBalanceId::fromString('bal-1');
    }

    private static function customer(): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'customer', 'cus_1');
    }

    #[Test]
    public function creditBalanceCarriesItsTargetAmountAndSource(): void
    {
        $command = new CreditBalance(self::id(), Money::of('20.00', 'GBP'), CreditOrigin::of(CreditSource::Goodwill));

        self::assertSame('bal-1', $command->customerBalanceId->value);
        self::assertTrue(Money::of('20.00', 'GBP')->isEqualTo($command->amount));
        self::assertSame(CreditSource::Goodwill, $command->origin->source);
    }

    #[Test]
    public function debitBalanceCarriesItsTargetAndAmount(): void
    {
        $command = new DebitBalance(self::id(), Money::of('5.00', 'GBP'));

        self::assertSame('bal-1', $command->customerBalanceId->value);
        self::assertTrue(Money::of('5.00', 'GBP')->isEqualTo($command->amount));
    }

    #[Test]
    public function debitBalanceForChargeCarriesTheChargeAndAmount(): void
    {
        $charge = new ExternalRef(Provider::fromString('billing'), 'charge', 'chg_1');

        $command = new DebitBalanceForCharge(self::id(), $charge, Money::of('4.00', 'GBP'));

        self::assertSame('bal-1', $command->customerBalanceId->value);
        self::assertSame($charge, $command->charge);
        self::assertTrue(Money::of('4.00', 'GBP')->isEqualTo($command->amount));
    }

    #[Test]
    public function applyBalanceToOrderCarriesTheOrderAndAmount(): void
    {
        $command = new ApplyBalanceToOrder(self::id(), OrderId::fromString('order-1'), Money::of('30.00', 'GBP'));

        self::assertSame('bal-1', $command->customerBalanceId->value);
        self::assertSame('order-1', $command->orderId->value);
        self::assertTrue(Money::of('30.00', 'GBP')->isEqualTo($command->amount));
    }

    #[Test]
    public function reverseApplicationCarriesTheOrderAndAmount(): void
    {
        $command = new ReverseApplication(self::id(), OrderId::fromString('order-1'), Money::of('30.00', 'GBP'));

        self::assertSame('bal-1', $command->customerBalanceId->value);
        self::assertSame('order-1', $command->orderId->value);
        self::assertTrue(Money::of('30.00', 'GBP')->isEqualTo($command->amount));
    }

    #[Test]
    public function pushGatewayCreditCarriesTheAmountSourceAndCustomer(): void
    {
        $command = new PushGatewayCredit(
            self::id(),
            Money::of('40.00', 'GBP'),
            CreditOrigin::of(CreditSource::Overpayment),
            self::customer(),
        );

        self::assertSame('bal-1', $command->customerBalanceId->value);
        self::assertTrue(Money::of('40.00', 'GBP')->isEqualTo($command->amount));
        self::assertSame(CreditSource::Overpayment, $command->origin->source);
        self::assertTrue(self::customer()->equals($command->customer));
    }

    #[Test]
    public function ingestGatewayApplicationCarriesTheAmountInvoiceAndGatewayEventId(): void
    {
        $invoice = new ExternalRef(Provider::fromString('stripe'), 'invoice', 'in_1');
        $command = new IngestGatewayApplication(self::id(), Money::of('25.00', 'GBP'), $invoice, 'evt_1');

        self::assertSame('bal-1', $command->customerBalanceId->value);
        self::assertTrue(Money::of('25.00', 'GBP')->isEqualTo($command->amount));
        self::assertTrue($invoice->equals($command->invoice));
        self::assertSame('evt_1', $command->gatewayEventId);
    }

    #[Test]
    public function reconcileMirrorCarriesTheFetchedGatewayBalance(): void
    {
        $command = new ReconcileMirror(self::id(), Money::of('35.00', 'GBP'));

        self::assertSame('bal-1', $command->customerBalanceId->value);
        self::assertTrue(Money::of('35.00', 'GBP')->isEqualTo($command->gatewayBalance));
    }

    #[Test]
    public function recoverChargebackCarriesItsTargetPaymentDisputeAndClaim(): void
    {
        $command = new RecoverChargeback(
            self::id(),
            PaymentId::fromString('payment-1'),
            'gw-dispute-1',
            Money::of('20.00', 'GBP'),
        );

        self::assertSame('bal-1', $command->customerBalanceId->value);
        self::assertSame('payment-1', $command->payment->value);
        self::assertSame('gw-dispute-1', $command->dispute);
        self::assertTrue(Money::of('20.00', 'GBP')->isEqualTo($command->claim));
    }

    #[Test]
    public function restoreChargebackRecoveryCarriesItsTargetPaymentAndDispute(): void
    {
        $command = new RestoreChargebackRecovery(self::id(), PaymentId::fromString('payment-1'), 'gw-dispute-1');

        self::assertSame('bal-1', $command->customerBalanceId->value);
        self::assertSame('payment-1', $command->payment->value);
        self::assertSame('gw-dispute-1', $command->dispute);
    }

    #[Test]
    public function theShortfallSettlementSwitchesCarryTheirTarget(): void
    {
        self::assertSame('bal-1', new SettleShortfallsFromCredit(self::id())->customerBalanceId->value);
        self::assertSame('bal-1', new StopSettlingShortfallsFromCredit(self::id())->customerBalanceId->value);
    }

    #[Test]
    public function recordBalanceShortfallCarriesItsTargetOrderAndAmount(): void
    {
        $command = new RecordBalanceShortfall(self::id(), OrderId::fromString('order-1'), Money::of('4.00', 'GBP'));

        self::assertSame('bal-1', $command->customerBalanceId->value);
        self::assertSame('order-1', $command->orderId->value);
        self::assertTrue(Money::of('4.00', 'GBP')->isEqualTo($command->amount));
    }

    #[Test]
    public function recordOwedPaidElsewhereCarriesItsTargetRecoveryAndAmount(): void
    {
        $command = new RecordOwedPaidElsewhere(
            self::id(),
            PaymentId::fromString('payment-1'),
            'gw-dispute-1',
            Money::of('6.00', 'GBP'),
            'inv-1',
        );

        self::assertSame('bal-1', $command->customerBalanceId->value);
        self::assertSame('payment-1', $command->payment->value);
        self::assertSame('gw-dispute-1', $command->dispute);
        self::assertTrue(Money::of('6.00', 'GBP')->isEqualTo($command->amount));
        self::assertSame('inv-1', $command->reference);
    }

    #[Test]
    public function writeOffOwedCarriesItsTargetRecoveryAmountAndReference(): void
    {
        $command = new WriteOffOwed(
            self::id(),
            PaymentId::fromString('payment-1'),
            'gw-dispute-1',
            Money::of('6.00', 'GBP'),
            'wo-1',
        );

        self::assertSame('bal-1', $command->customerBalanceId->value);
        self::assertSame('payment-1', $command->payment->value);
        self::assertSame('gw-dispute-1', $command->dispute);
        self::assertTrue(Money::of('6.00', 'GBP')->isEqualTo($command->amount));
        self::assertSame('wo-1', $command->reference);
    }

    #[Test]
    public function releaseBalanceShortfallCarriesItsTargetAndOrder(): void
    {
        $command = new ReleaseBalanceShortfall(
            self::id(),
            OrderId::fromString('order-1'),
            ShortfallReleaseReason::OrderFinal,
        );

        self::assertSame('bal-1', $command->customerBalanceId->value);
        self::assertSame('order-1', $command->orderId->value);
        self::assertSame(ShortfallReleaseReason::OrderFinal, $command->reason);
    }

    #[Test]
    public function writeOffShortfallCarriesItsTargetOrderAndReference(): void
    {
        $command = new WriteOffShortfall(self::id(), OrderId::fromString('order-1'), 'wo-1');

        self::assertSame('bal-1', $command->customerBalanceId->value);
        self::assertSame('order-1', $command->orderId->value);
        self::assertSame('wo-1', $command->reference);
    }
}
