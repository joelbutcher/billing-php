<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\CustomerBalance;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\ShortfallReleaseReason;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceAppliedToOrder;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackOwedPaidElsewhere;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackOwedSettled;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackOwedWrittenOff;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecoveryRestored;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallRecorded;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallReleased;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallSettlementDisabled;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallSettlementEnabled;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallWrittenOff;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Pins the payloads of the events a balance records when it settles what is owed from new
 * credit, key by key, and the decode default of `settles_shortfall` on applications stored
 * before it existed.
 */
#[CoversClass(BalanceAppliedToOrder::class)]
#[CoversClass(BalanceChargebackOwedSettled::class)]
#[CoversClass(BalanceChargebackOwedPaidElsewhere::class)]
#[CoversClass(BalanceChargebackOwedWrittenOff::class)]
#[CoversClass(BalanceShortfallWrittenOff::class)]
#[CoversClass(BalanceChargebackRecoveryRestored::class)]
#[CoversClass(BalanceShortfallRecorded::class)]
#[CoversClass(BalanceShortfallReleased::class)]
#[CoversClass(BalanceShortfallSettlementEnabled::class)]
#[CoversClass(BalanceShortfallSettlementDisabled::class)]
final class ShortfallEventsTest extends TestCase
{
    #[Test]
    public function aSettlingApplicationStoresAndReadsBackItsFlag(): void
    {
        $payload = new BalanceAppliedToOrder(
            OrderId::fromString('order-1'),
            Money::of('4.00', 'GBP'),
            'shortfall:order-1:1',
            true,
        )->toPayload();

        self::assertSame(
            [
                'order_id' => 'order-1',
                'amount' => ['amount' => '4.00', 'currency' => 'GBP'],
                'application' => 'shortfall:order-1:1',
                'settles_shortfall' => true,
            ],
            $payload,
        );
        self::assertTrue(BalanceAppliedToOrder::fromPayload($payload)->settlesShortfall);
        self::assertSame('shortfall:order-1:1', BalanceAppliedToOrder::fromPayload($payload)->application);
    }

    #[Test]
    public function anOrdinaryApplicationStoresItsFlagAsFalse(): void
    {
        $payload = new BalanceAppliedToOrder(OrderId::fromString('order-1'), Money::of('4.00', 'GBP'))->toPayload();

        self::assertFalse($payload['settles_shortfall'] ?? null);
        self::assertFalse(BalanceAppliedToOrder::fromPayload($payload)->settlesShortfall);
    }

    #[Test]
    public function anApplicationStoredBeforeTheFlagExistedReadsAsOrdinary(): void
    {
        $applied = BalanceAppliedToOrder::fromPayload([
            'order_id' => 'order-1',
            'amount' => ['amount' => '30.00', 'currency' => 'GBP'],
        ]);

        self::assertFalse($applied->settlesShortfall);
        self::assertSame('order-1', $applied->orderId->value);
        self::assertTrue($applied->amount->isEqualTo(Money::of('30.00', 'GBP')));
    }

    #[Test]
    public function aRecordedShortfallStoresExactlyItsPermanentKeysAndRoundTrips(): void
    {
        $payload = new BalanceShortfallRecorded(
            OrderId::fromString('order-1'),
            Money::of('4.00', 'GBP'),
            3,
        )->toPayload();

        self::assertSame(
            ['order_id' => 'order-1', 'amount' => ['amount' => '4.00', 'currency' => 'GBP'], 'sequence' => 3],
            $payload,
        );

        $event = BalanceShortfallRecorded::fromPayload($payload);
        self::assertSame('order-1', $event->orderId->value);
        self::assertTrue($event->amount->isEqualTo(Money::of('4.00', 'GBP')));
        self::assertSame(3, $event->sequence);
    }

    #[Test]
    public function aReleasedShortfallStoresExactlyItsPermanentKeysAndRoundTrips(): void
    {
        $payload = new BalanceShortfallReleased(
            OrderId::fromString('order-1'),
            Money::of('1.00', 'GBP'),
            Money::of('3.00', 'GBP'),
            ShortfallReleaseReason::Superseded,
        )->toPayload();

        self::assertSame(
            [
                'order_id' => 'order-1',
                'outstanding' => ['amount' => '1.00', 'currency' => 'GBP'],
                'settled' => ['amount' => '3.00', 'currency' => 'GBP'],
                'reason' => 'superseded',
            ],
            $payload,
        );

        $event = BalanceShortfallReleased::fromPayload($payload);
        self::assertSame('order-1', $event->orderId->value);
        self::assertTrue($event->outstanding->isEqualTo(Money::of('1.00', 'GBP')));
        self::assertTrue($event->settled->isEqualTo(Money::of('3.00', 'GBP')));
        self::assertSame(ShortfallReleaseReason::Superseded, $event->reason);
    }

    #[Test]
    public function debtPaidElsewhereStoresExactlyItsPermanentKeysAndRoundTrips(): void
    {
        $payload = new BalanceChargebackOwedPaidElsewhere(
            PaymentId::fromString('payment-1'),
            'gw-dispute-1',
            Money::of('6.00', 'GBP'),
            'inv-1',
        )->toPayload();

        self::assertSame(
            [
                'payment' => 'payment-1',
                'dispute' => 'gw-dispute-1',
                'amount' => ['amount' => '6.00', 'currency' => 'GBP'],
                'reference' => 'inv-1',
            ],
            $payload,
        );

        $event = BalanceChargebackOwedPaidElsewhere::fromPayload($payload);
        self::assertSame('payment-1', $event->payment->value);
        self::assertSame('gw-dispute-1', $event->dispute);
        self::assertTrue($event->amount->isEqualTo(Money::of('6.00', 'GBP')));
        self::assertSame('inv-1', $event->reference);
    }

    #[Test]
    public function debtWrittenOffStoresExactlyItsPermanentKeysAndRoundTrips(): void
    {
        $payload = new BalanceChargebackOwedWrittenOff(
            PaymentId::fromString('payment-1'),
            'gw-dispute-1',
            Money::of('6.00', 'GBP'),
            'wo-1',
        )->toPayload();

        self::assertSame(
            [
                'payment' => 'payment-1',
                'dispute' => 'gw-dispute-1',
                'amount' => ['amount' => '6.00', 'currency' => 'GBP'],
                'reference' => 'wo-1',
            ],
            $payload,
        );

        $event = BalanceChargebackOwedWrittenOff::fromPayload($payload);
        self::assertSame('payment-1', $event->payment->value);
        self::assertSame('gw-dispute-1', $event->dispute);
        self::assertTrue($event->amount->isEqualTo(Money::of('6.00', 'GBP')));
        self::assertSame('wo-1', $event->reference);
    }

    #[Test]
    public function aRestorationCarriesWhatWasPaidElsewhereAndCountsItInTheClaim(): void
    {
        $restored = new BalanceChargebackRecoveryRestored(
            PaymentId::fromString('payment-1'),
            'gw-dispute-1',
            Money::of('4.00', 'GBP'),
            Money::of('7.00', 'GBP'),
            Money::of('6.00', 'GBP'),
            Money::of('3.00', 'GBP'),
        );
        $decoded = BalanceChargebackRecoveryRestored::fromPayload($restored->toPayload());

        self::assertSame(['amount' => '6.00', 'currency' => 'GBP'], $restored->toPayload()['paid_elsewhere'] ?? null);
        self::assertSame(['amount' => '3.00', 'currency' => 'GBP'], $restored->toPayload()['written_off'] ?? null);
        self::assertTrue($decoded->paidElsewhere->isEqualTo(Money::of('6.00', 'GBP')));
        self::assertTrue($decoded->writtenOff->isEqualTo(Money::of('3.00', 'GBP')));
        self::assertTrue($restored->claim()->isEqualTo(Money::of('20.00', 'GBP')));
    }

    #[Test]
    public function aRestorationStoredBeforeDebtCouldBeClearedOutsideTheBalanceReadsAsNoneCleared(): void
    {
        $restored = BalanceChargebackRecoveryRestored::fromPayload([
            'payment' => 'payment-1',
            'dispute' => 'gw-dispute-1',
            'restored' => ['amount' => '4.00', 'currency' => 'GBP'],
            'cleared' => ['amount' => '16.00', 'currency' => 'GBP'],
        ]);

        self::assertTrue($restored->paidElsewhere->isZero());
        self::assertSame('GBP', $restored->paidElsewhere->getCurrency()->getCurrencyCode());
        self::assertTrue($restored->writtenOff->isZero());
        self::assertSame('GBP', $restored->writtenOff->getCurrency()->getCurrencyCode());
        self::assertTrue($restored->claim()->isEqualTo(Money::of('20.00', 'GBP')));

        $inEuros = new BalanceChargebackRecoveryRestored(
            PaymentId::fromString('payment-1'),
            'gw-dispute-1',
            Money::of('4.00', 'EUR'),
            Money::of('16.00', 'EUR'),
        );
        self::assertTrue($inEuros->paidElsewhere->isEqualTo(Money::zero('EUR')));
        self::assertTrue($inEuros->writtenOff->isEqualTo(Money::zero('EUR')));
    }

    #[Test]
    public function aSettledDebtStoresExactlyItsPermanentKeysAndRoundTrips(): void
    {
        $payload = new BalanceChargebackOwedSettled(
            PaymentId::fromString('payment-1'),
            'gw-dispute-1',
            Money::of('16.00', 'GBP'),
        )->toPayload();

        self::assertSame(
            [
                'payment' => 'payment-1',
                'dispute' => 'gw-dispute-1',
                'amount' => ['amount' => '16.00', 'currency' => 'GBP'],
            ],
            $payload,
        );

        $event = BalanceChargebackOwedSettled::fromPayload($payload);
        self::assertSame('payment-1', $event->payment->value);
        self::assertSame('gw-dispute-1', $event->dispute);
        self::assertTrue($event->amount->isEqualTo(Money::of('16.00', 'GBP')));
    }

    #[Test]
    public function theSettlementSwitchesCarryNoPayload(): void
    {
        self::assertSame([], new BalanceShortfallSettlementEnabled()->toPayload());
        self::assertSame([], new BalanceShortfallSettlementDisabled()->toPayload());
        self::assertInstanceOf(
            BalanceShortfallSettlementEnabled::class,
            BalanceShortfallSettlementEnabled::fromPayload([]),
        );
        self::assertInstanceOf(
            BalanceShortfallSettlementDisabled::class,
            BalanceShortfallSettlementDisabled::fromPayload([]),
        );
    }

    #[Test]
    public function aWrittenOffShortfallStoresExactlyItsPermanentKeysAndRoundTrips(): void
    {
        $payload = new BalanceShortfallWrittenOff(
            OrderId::fromString('order-1'),
            Money::of('3.00', 'GBP'),
            Money::of('1.00', 'GBP'),
            'wo-1',
        )->toPayload();

        self::assertSame(
            [
                'order_id' => 'order-1',
                'outstanding' => ['amount' => '3.00', 'currency' => 'GBP'],
                'settled' => ['amount' => '1.00', 'currency' => 'GBP'],
                'reference' => 'wo-1',
            ],
            $payload,
        );

        $event = BalanceShortfallWrittenOff::fromPayload($payload);
        self::assertSame('order-1', $event->orderId->value);
        self::assertTrue($event->outstanding->isEqualTo(Money::of('3.00', 'GBP')));
        self::assertTrue($event->settled->isEqualTo(Money::of('1.00', 'GBP')));
        self::assertSame('wo-1', $event->reference);
    }
}
