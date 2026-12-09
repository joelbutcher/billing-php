<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\CustomerBalance;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceApplicationReversed;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceAppliedToOrder;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecovered;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecoveryRestored;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceCredited;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceDebited;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceGatewayApplicationIngested;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceGatewayCreditPushed;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceMirrorDiscrepancyDetected;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Pins each billing.balance.* event's payload round-trip (toPayload → fromPayload) with
 * exact-value assertions, so the serialization surface is mutation-tight. The
 * contract serialization test is CoversNothing; this unit test attributes the
 * event-class coverage (matching the Payments/Ledger convention).
 */
use function Superscript\Monads\Option\Some;

#[CoversClass(BalanceCredited::class)]
#[CoversClass(BalanceDebited::class)]
#[CoversClass(BalanceAppliedToOrder::class)]
#[CoversClass(BalanceApplicationReversed::class)]
#[CoversClass(BalanceGatewayCreditPushed::class)]
#[CoversClass(BalanceGatewayApplicationIngested::class)]
#[CoversClass(BalanceMirrorDiscrepancyDetected::class)]
#[CoversClass(BalanceChargebackRecovered::class)]
#[CoversClass(BalanceChargebackRecoveryRestored::class)]
final class CustomerBalanceEventsTest extends TestCase
{
    #[Test]
    public function balanceCreditedRoundTrips(): void
    {
        $event = BalanceCredited::fromPayload(
            new BalanceCredited(Money::of('20.00', 'GBP'), CreditOrigin::of(CreditSource::Goodwill))->toPayload(),
        );

        self::assertTrue($event->amount->isEqualTo(Money::of('20.00', 'GBP')), 'The credited amount must round-trip.');
        self::assertSame(CreditSource::Goodwill, $event->origin->source, 'The credit source must round-trip.');
        self::assertTrue($event->origin->refund->isNone(), 'A goodwill credit names no refund.');
    }

    #[Test]
    public function balanceCreditedRoundTripsTheRefundARefundCreditSettles(): void
    {
        $event = BalanceCredited::fromPayload(
            new BalanceCredited(
                Money::of('12.00', 'GBP'),
                CreditOrigin::refundToBalance(RefundId::fromString('refund-1')),
            )->toPayload(),
        );

        self::assertSame(CreditSource::RefundToBalance, $event->origin->source);
        self::assertTrue(
            $event
                ->origin
                ->refund
                ->isSomeAnd(static fn(RefundId $refund): bool => $refund->equals(RefundId::fromString('refund-1'))),
            'The refund a credit settles must round-trip.',
        );
    }

    #[Test]
    public function balanceDebitedRoundTrips(): void
    {
        $event = BalanceDebited::fromPayload(new BalanceDebited(Money::of('5.00', 'GBP'))->toPayload());

        self::assertTrue($event->amount->isEqualTo(Money::of('5.00', 'GBP')), 'The debited amount must round-trip.');
        self::assertTrue($event->charge->isNone(), 'A debit for no charge must round-trip as none.');
    }

    #[Test]
    public function balanceDebitedForAChargeRoundTripsTheCharge(): void
    {
        $charge = new ExternalRef(Provider::fromString('billing'), 'charge', 'chg_1');

        $event = BalanceDebited::fromPayload(new BalanceDebited(Money::of('4.00', 'GBP'), Some($charge))->toPayload());

        self::assertTrue(
            $event->charge->isSomeAnd(static fn(ExternalRef $ref): bool => $ref->equals($charge)),
            'The charge a debit settles must round-trip.',
        );
    }

    #[Test]
    public function aBalanceDebitedStoredBeforeChargesExistedDecodesWithNoCharge(): void
    {
        $event = BalanceDebited::fromPayload(['amount' => ['amount' => '5.00', 'currency' => 'GBP']]);

        self::assertTrue($event->charge->isNone());
    }

    #[Test]
    public function balanceAppliedToOrderRoundTrips(): void
    {
        $event = BalanceAppliedToOrder::fromPayload(
            new BalanceAppliedToOrder(OrderId::fromString('order-1'), Money::of('30.00', 'GBP'))->toPayload(),
        );

        self::assertSame('order-1', $event->orderId->toString(), 'The order id must round-trip.');
        self::assertTrue($event->amount->isEqualTo(Money::of('30.00', 'GBP')), 'The applied amount must round-trip.');
    }

    #[Test]
    public function aNamedApplicationRoundTripsItsIdentity(): void
    {
        $payload = new BalanceAppliedToOrder(
            OrderId::fromString('order-1'),
            Money::of('30.00', 'GBP'),
            'draw-1',
        )->toPayload();

        self::assertSame('draw-1', $payload['application'] ?? null);
        self::assertSame('draw-1', BalanceAppliedToOrder::fromPayload($payload)->application);
    }

    #[Test]
    public function balanceApplicationReversedRoundTrips(): void
    {
        $event = BalanceApplicationReversed::fromPayload(
            new BalanceApplicationReversed(OrderId::fromString('order-1'), Money::of('30.00', 'GBP'))->toPayload(),
        );

        self::assertSame('order-1', $event->orderId->toString(), 'The order id must round-trip.');
        self::assertTrue($event->amount->isEqualTo(Money::of('30.00', 'GBP')), 'The reversed amount must round-trip.');
    }

    #[Test]
    public function balanceGatewayCreditPushedRoundTrips(): void
    {
        $customer = new ExternalRef(Provider::fromString('stripe'), 'customer', 'cus_1');
        $event = BalanceGatewayCreditPushed::fromPayload(
            new BalanceGatewayCreditPushed(
                Money::of('40.00', 'GBP'),
                CreditOrigin::of(CreditSource::Overpayment),
                $customer,
            )->toPayload(),
        );

        self::assertTrue($event->amount->isEqualTo(Money::of('40.00', 'GBP')), 'The pushed amount must round-trip.');
        self::assertSame(CreditSource::Overpayment, $event->origin->source, 'The credit source must round-trip.');
        self::assertTrue($event->origin->refund->isNone(), 'An overpayment credit names no refund.');
        self::assertTrue($event->customer->equals($customer), 'The gateway customer ref must round-trip.');
    }

    #[Test]
    public function balanceGatewayApplicationIngestedRoundTrips(): void
    {
        $invoice = new ExternalRef(Provider::fromString('stripe'), 'invoice', 'in_1');
        $event = BalanceGatewayApplicationIngested::fromPayload(
            new BalanceGatewayApplicationIngested(Money::of('25.00', 'GBP'), $invoice, 'evt_1')->toPayload(),
        );

        self::assertTrue($event->amount->isEqualTo(Money::of('25.00', 'GBP')), 'The ingested amount must round-trip.');
        self::assertTrue($event->invoice->equals($invoice), 'The invoice ref must round-trip.');
        self::assertSame('evt_1', $event->gatewayEventId, 'The gateway event id must round-trip.');
    }

    #[Test]
    public function balanceMirrorDiscrepancyDetectedRoundTrips(): void
    {
        $event = BalanceMirrorDiscrepancyDetected::fromPayload(
            new BalanceMirrorDiscrepancyDetected(Money::of('35.00', 'GBP'), Money::of('40.00', 'GBP'))->toPayload(),
        );

        self::assertTrue(
            $event->gatewayBalance->isEqualTo(Money::of('35.00', 'GBP')),
            'The gateway balance must round-trip.',
        );
        self::assertTrue(
            $event->mirroredBalance->isEqualTo(Money::of('40.00', 'GBP')),
            'The mirrored balance must round-trip.',
        );
    }

    #[Test]
    public function balanceChargebackRecoveredRoundTripsBothHalvesOfTheClaim(): void
    {
        $event = BalanceChargebackRecovered::fromPayload(
            new BalanceChargebackRecovered(
                PaymentId::fromString('payment-1'),
                'gw-dispute-1',
                Money::of('4.00', 'GBP'),
                Money::of('16.00', 'GBP'),
            )->toPayload(),
        );

        self::assertSame('payment-1', $event->payment->value);
        self::assertSame('gw-dispute-1', $event->dispute);
        self::assertTrue($event->recovered->isEqualTo(Money::of('4.00', 'GBP')));
        self::assertTrue($event->outstanding->isEqualTo(Money::of('16.00', 'GBP')));
        self::assertTrue($event->claim()->isEqualTo(Money::of('20.00', 'GBP')));
    }

    #[Test]
    public function balanceChargebackRecoveryRestoredRoundTripsWhatItGivesBack(): void
    {
        $event = BalanceChargebackRecoveryRestored::fromPayload(
            new BalanceChargebackRecoveryRestored(
                PaymentId::fromString('payment-1'),
                'gw-dispute-1',
                Money::of('4.00', 'GBP'),
                Money::of('16.00', 'GBP'),
            )->toPayload(),
        );

        self::assertSame('payment-1', $event->payment->value);
        self::assertSame('gw-dispute-1', $event->dispute);
        self::assertTrue($event->restored->isEqualTo(Money::of('4.00', 'GBP')));
        self::assertTrue($event->cleared->isEqualTo(Money::of('16.00', 'GBP')));
        self::assertTrue($event->claim()->isEqualTo(Money::of('20.00', 'GBP')));
    }

    #[Test]
    public function balanceChargebackRecoveredStoresExactlyItsPermanentKeys(): void
    {
        self::assertSame(
            [
                'payment' => 'payment-1',
                'dispute' => 'gw-dispute-1',
                'recovered' => ['amount' => '4.00', 'currency' => 'GBP'],
                'outstanding' => ['amount' => '16.00', 'currency' => 'GBP'],
            ],
            new BalanceChargebackRecovered(
                PaymentId::fromString('payment-1'),
                'gw-dispute-1',
                Money::of('4.00', 'GBP'),
                Money::of('16.00', 'GBP'),
            )->toPayload(),
        );
    }

    #[Test]
    public function balanceChargebackRecoveryRestoredStoresExactlyItsPermanentKeys(): void
    {
        self::assertSame(
            [
                'payment' => 'payment-1',
                'dispute' => 'gw-dispute-1',
                'restored' => ['amount' => '4.00', 'currency' => 'GBP'],
                'cleared' => ['amount' => '16.00', 'currency' => 'GBP'],
                'paid_elsewhere' => ['amount' => '0.00', 'currency' => 'GBP'],
                'written_off' => ['amount' => '0.00', 'currency' => 'GBP'],
            ],
            new BalanceChargebackRecoveryRestored(
                PaymentId::fromString('payment-1'),
                'gw-dispute-1',
                Money::of('4.00', 'GBP'),
                Money::of('16.00', 'GBP'),
            )->toPayload(),
        );
    }
}
