<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\CustomerBalance;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\ExplicitlyMappedClassNameInflector;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\CustomerBalance\ShortfallReleaseReason;
use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\CustomerBalance\CustomerBalanceEventNames;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceApplicationReversed;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceAppliedToOrder;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackOwedPaidElsewhere;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackOwedSettled;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackOwedWrittenOff;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecovered;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceChargebackRecoveryRestored;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceCredited;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceDebited;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceGatewayApplicationIngested;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceGatewayCreditPushed;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceMirrorDiscrepancyDetected;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallRecorded;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallReleased;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallSettlementDisabled;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallSettlementEnabled;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallWrittenOff;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceWithdrawalFailed;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceWithdrawalPaid;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceWithdrawalRequested;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceWithdrawalSubmitted;
use JoelButcher\Billing\Core\Shared\EventNames;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

#[CoversNothing]
final class CustomerBalanceEventSerializationTest extends TestCase
{
    private static function customer(): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'customer', 'cus_1');
    }

    private static function invoice(): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'invoice', 'in_1');
    }

    /**
     * @return iterable<string, array{object, non-empty-string}>
     */
    public static function balanceEvents(): iterable
    {
        yield 'credited' => [
            new BalanceCredited(Money::of('20.00', 'GBP'), CreditOrigin::of(CreditSource::Goodwill)),
            'billing.balance.credited',
        ];

        yield 'credited from a cash top-up' => [
            new BalanceCredited(
                Money::of('20.00', 'GBP'),
                CreditOrigin::prepaymentFor(
                    PaymentId::fromString('payment-1'),
                    new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1'),
                ),
            ),
            'billing.balance.credited',
        ];
        yield 'credited from a top-up' => [
            new BalanceCredited(
                Money::of('20.00', 'GBP'),
                CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1')),
            ),
            'billing.balance.credited',
        ];

        yield 'credited from a captured top-up' => [
            new BalanceCredited(
                Money::of('20.00', 'GBP'),
                CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1'), null, 'evt_capture_1'),
            ),
            'billing.balance.credited',
        ];

        yield 'debited' => [
            new BalanceDebited(Money::of('5.00', 'GBP')),
            'billing.balance.debited',
        ];

        yield 'debited for a charge' => [
            new BalanceDebited(
                Money::of('4.00', 'GBP'),
                Some(new ExternalRef(Provider::fromString('billing'), 'charge', 'chg_1')),
            ),
            'billing.balance.debited',
        ];

        yield 'applied_to_order' => [
            new BalanceAppliedToOrder(OrderId::fromString('order-1'), Money::of('30.00', 'GBP')),
            'billing.balance.applied_to_order',
        ];

        yield 'applied_to_order settling a shortfall' => [
            new BalanceAppliedToOrder(
                OrderId::fromString('order-1'),
                Money::of('4.00', 'GBP'),
                'shortfall:order-1:1',
                settlesShortfall: true,
            ),
            'billing.balance.applied_to_order',
        ];

        yield 'applied_to_order, naming the application' => [
            new BalanceAppliedToOrder(OrderId::fromString('order-1'), Money::of('30.00', 'GBP'), 'draw-1'),
            'billing.balance.applied_to_order',
        ];

        yield 'application_reversed' => [
            new BalanceApplicationReversed(OrderId::fromString('order-1'), Money::of('30.00', 'GBP')),
            'billing.balance.application_reversed',
        ];

        yield 'gateway_credit_pushed' => [
            new BalanceGatewayCreditPushed(
                Money::of('40.00', 'GBP'),
                CreditOrigin::of(CreditSource::Overpayment),
                self::customer(),
            ),
            'billing.balance.gateway_credit_pushed',
        ];

        yield 'gateway_application_ingested' => [
            new BalanceGatewayApplicationIngested(Money::of('25.00', 'GBP'), self::invoice(), 'evt_1'),
            'billing.balance.gateway_application_ingested',
        ];

        yield 'chargeback_recovered' => [
            new BalanceChargebackRecovered(
                PaymentId::fromString('payment-1'),
                'gw-dispute-1',
                Money::of('4.00', 'GBP'),
                Money::of('16.00', 'GBP'),
            ),
            'billing.balance.chargeback_recovered',
        ];

        yield 'chargeback_recovery_restored' => [
            new BalanceChargebackRecoveryRestored(
                PaymentId::fromString('payment-1'),
                'gw-dispute-1',
                Money::of('4.00', 'GBP'),
                Money::of('16.00', 'GBP'),
            ),
            'billing.balance.chargeback_recovery_restored',
        ];

        yield 'chargeback_owed_settled' => [
            new BalanceChargebackOwedSettled(
                PaymentId::fromString('payment-1'),
                'gw-dispute-1',
                Money::of('16.00', 'GBP'),
            ),
            'billing.balance.chargeback_owed_settled',
        ];

        yield 'chargeback_owed_paid_elsewhere' => [
            new BalanceChargebackOwedPaidElsewhere(
                PaymentId::fromString('payment-1'),
                'gw-dispute-1',
                Money::of('6.00', 'GBP'),
                'inv-1',
            ),
            'billing.balance.chargeback_owed_paid_elsewhere',
        ];

        yield 'chargeback_owed_written_off' => [
            new BalanceChargebackOwedWrittenOff(
                PaymentId::fromString('payment-1'),
                'gw-dispute-1',
                Money::of('3.00', 'GBP'),
                'wo-1',
            ),
            'billing.balance.chargeback_owed_written_off',
        ];

        yield 'chargeback_recovery_restored, naming what was paid elsewhere and written off' => [
            new BalanceChargebackRecoveryRestored(
                PaymentId::fromString('payment-1'),
                'gw-dispute-1',
                Money::of('4.00', 'GBP'),
                Money::of('7.00', 'GBP'),
                Money::of('6.00', 'GBP'),
                Money::of('3.00', 'GBP'),
            ),
            'billing.balance.chargeback_recovery_restored',
        ];

        yield 'shortfall_settlement_enabled' => [
            new BalanceShortfallSettlementEnabled(),
            'billing.balance.shortfall_settlement_enabled',
        ];

        yield 'shortfall_settlement_disabled' => [
            new BalanceShortfallSettlementDisabled(),
            'billing.balance.shortfall_settlement_disabled',
        ];

        yield 'shortfall_recorded' => [
            new BalanceShortfallRecorded(OrderId::fromString('order-1'), Money::of('4.00', 'GBP'), 1),
            'billing.balance.shortfall_recorded',
        ];

        yield 'shortfall_released' => [
            new BalanceShortfallReleased(
                OrderId::fromString('order-1'),
                Money::of('1.00', 'GBP'),
                Money::of('3.00', 'GBP'),
                ShortfallReleaseReason::PaidElsewhere,
            ),
            'billing.balance.shortfall_released',
        ];

        yield 'shortfall_written_off' => [
            new BalanceShortfallWrittenOff(
                OrderId::fromString('order-1'),
                Money::of('3.00', 'GBP'),
                Money::of('1.00', 'GBP'),
                'wo-1',
            ),
            'billing.balance.shortfall_written_off',
        ];

        yield 'mirror_discrepancy_detected' => [
            new BalanceMirrorDiscrepancyDetected(Money::of('35.00', 'GBP'), Money::of('40.00', 'GBP')),
            'billing.balance.mirror_discrepancy_detected',
        ];

        yield 'withdrawal_requested' => [
            new BalanceWithdrawalRequested(
                WithdrawalId::fromString('wd-1'),
                Money::of('16.00', 'GBP'),
                new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1'),
            ),
            'billing.balance.withdrawal_requested',
        ];

        yield 'withdrawal_submitted' => [
            new BalanceWithdrawalSubmitted(
                WithdrawalId::fromString('wd-1'),
                new ExternalRef(Provider::fromString('stripe'), 'refund', 're_1'),
                Instant::of(1_750_000_000),
            ),
            'billing.balance.withdrawal_submitted',
        ];

        yield 'withdrawal_paid' => [
            new BalanceWithdrawalPaid(
                WithdrawalId::fromString('wd-1'),
                TransactionId::fromString('balance_payout:bal-1:wd-1'),
                Instant::of(1_750_000_100),
            ),
            'billing.balance.withdrawal_paid',
        ];

        yield 'withdrawal_failed' => [
            new BalanceWithdrawalFailed(
                WithdrawalId::fromString('wd-1'),
                new GatewayError(Provider::fromString('stripe'), 'card_declined', 'Declined', false, None()),
                Instant::of(1_750_000_200),
            ),
            'billing.balance.withdrawal_failed',
        ];
    }

    /**
     * @param non-empty-string $expectedName
     */
    #[Test]
    #[DataProvider('balanceEvents')]
    public function balanceEventsSerializeUnderTheirStableNamesAndRoundTrip(object $event, string $expectedName): void
    {
        $serializer = new ConstructingMessageSerializer(new ExplicitlyMappedClassNameInflector(EventNames::merge(
            CustomerBalanceEventNames::MAP,
        )));

        /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $serialized */
        $serialized = $serializer->serializeMessage(new Message($event));

        self::assertSame(
            $expectedName,
            $serialized['headers'][Header::EVENT_TYPE] ?? null,
            'The stored event type must be the published-language name, not the class name.',
        );

        $roundTripped = $serializer->unserializePayload($serialized)->payload();

        self::assertEquals($event, $roundTripped);
    }

    /**
     * A credit stored before a prepayment could name its payment has no `payment` key, and
     * must still decode, naming none.
     */
    #[Test]
    public function aCreditStoredBeforeThePaymentKeyExistedDecodesNamingNoPayment(): void
    {
        $older = ['amount' => ['amount' => '20.00', 'currency' => 'GBP'], 'source' => 'prepayment', 'refund' => null];

        $credited = BalanceCredited::fromPayload($older);
        $pushed = BalanceGatewayCreditPushed::fromPayload([
            ...$older,
            'customer' => ['provider' => 'stripe', 'type' => 'customer', 'id' => 'cus_1'],
        ]);

        self::assertTrue($credited->origin->payment->isNone());
        self::assertSame(CreditSource::Prepayment, $credited->origin->source);
        self::assertTrue($pushed->origin->payment->isNone());
    }

    /**
     * A credit stored before a top-up could name its charge has no `charge` key, and must
     * still decode, naming none.
     */
    #[Test]
    public function aCreditStoredBeforeTheChargeKeyExistedDecodesNamingNoCharge(): void
    {
        $older = [
            'amount' => ['amount' => '20.00', 'currency' => 'GBP'],
            'source' => 'prepayment',
            'refund' => null,
            'payment' => 'payment-1',
        ];

        $credited = BalanceCredited::fromPayload($older);
        $pushed = BalanceGatewayCreditPushed::fromPayload([
            ...$older,
            'customer' => ['provider' => 'stripe', 'type' => 'customer', 'id' => 'cus_1'],
        ]);

        self::assertTrue($credited->origin->payment->isSome());
        self::assertTrue($credited->origin->charge->isNone());
        self::assertTrue($pushed->origin->charge->isNone());
    }

    #[Test]
    public function aCashTopUpStoresTheChargeThatCapturedIt(): void
    {
        $origin = CreditOrigin::prepaymentFor(
            PaymentId::fromString('payment-1'),
            new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1'),
        );
        $wire = ['provider' => 'stripe', 'type' => 'charge', 'id' => 'ch_1'];

        self::assertSame($wire, new BalanceCredited(Money::of('20.00', 'GBP'), $origin)->toPayload()['charge'] ?? null);
        self::assertSame(
            $wire,
            new BalanceGatewayCreditPushed(Money::of('20.00', 'GBP'), $origin, self::customer())->toPayload()['charge']
            ?? null,
        );
    }

    #[Test]
    public function aLinkedPrepaymentStoresThePaymentItCameFrom(): void
    {
        $credited = new BalanceCredited(
            Money::of('20.00', 'GBP'),
            CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1')),
        );
        $pushed = new BalanceGatewayCreditPushed(
            Money::of('20.00', 'GBP'),
            CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1')),
            self::customer(),
        );

        self::assertSame('payment-1', $credited->toPayload()['payment'] ?? null);
        self::assertSame('payment-1', $pushed->toPayload()['payment'] ?? null);
    }

    /**
     * A credit stored before a prepayment could name its capture has no `capture` key, and
     * must still decode, naming none.
     */
    #[Test]
    public function aCreditStoredBeforeTheCaptureKeyExistedDecodesNamingNoCapture(): void
    {
        $older = [
            'amount' => ['amount' => '20.00', 'currency' => 'GBP'],
            'source' => 'prepayment',
            'refund' => null,
            'payment' => 'payment-1',
        ];

        $credited = BalanceCredited::fromPayload($older);
        $pushed = BalanceGatewayCreditPushed::fromPayload([
            ...$older,
            'customer' => ['provider' => 'stripe', 'type' => 'customer', 'id' => 'cus_1'],
        ]);

        self::assertTrue($credited->origin->capture->isNone());
        self::assertTrue($credited->origin->payment->isSome());
        self::assertTrue($pushed->origin->capture->isNone());
    }

    #[Test]
    public function aCapturedPrepaymentStoresTheCaptureItCameFrom(): void
    {
        $origin = CreditOrigin::prepaymentFor(
            PaymentId::fromString('payment-1'),
            new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1'),
            'evt_capture_1',
        );
        $credited = new BalanceCredited(Money::of('20.00', 'GBP'), $origin);
        $pushed = new BalanceGatewayCreditPushed(Money::of('20.00', 'GBP'), $origin, self::customer());

        self::assertSame('evt_capture_1', $credited->toPayload()['capture'] ?? null);
        self::assertSame('evt_capture_1', $pushed->toPayload()['capture'] ?? null);
        self::assertEquals($origin, BalanceGatewayCreditPushed::fromPayload($pushed->toPayload())->origin);
    }

    /**
     * An application stored before an application could name its identity, or say it settles
     * a shortfall, has neither key, and must still decode as an ordinary application naming none.
     */
    #[Test]
    public function anApplicationStoredBeforeTheApplicationKeyExistedDecodesNamingNone(): void
    {
        $applied = BalanceAppliedToOrder::fromPayload([
            'order_id' => 'order-1',
            'amount' => ['amount' => '30.00', 'currency' => 'GBP'],
        ]);

        self::assertNull($applied->application);
        self::assertFalse($applied->settlesShortfall);
        self::assertTrue(Money::of('30.00', 'GBP')->isEqualTo($applied->amount));
    }

    #[Test]
    public function anApplicationStoresTheIdentityThatNamesIt(): void
    {
        $named = new BalanceAppliedToOrder(OrderId::fromString('order-1'), Money::of('30.00', 'GBP'), 'draw-1');
        $unnamed = new BalanceAppliedToOrder(OrderId::fromString('order-1'), Money::of('30.00', 'GBP'));

        self::assertSame('draw-1', $named->toPayload()['application'] ?? 'missing');
        self::assertArrayHasKey('application', $unnamed->toPayload());
        self::assertNull($unnamed->toPayload()['application']);
    }

    #[Test]
    public function theNewPayloadsStoreTheirPermanentKeys(): void
    {
        self::assertSame(
            [
                'order_id' => 'order-1',
                'amount' => ['amount' => '4.00', 'currency' => 'GBP'],
                'application' => 'shortfall:order-1:1',
                'settles_shortfall' => true,
            ],
            new BalanceAppliedToOrder(
                OrderId::fromString('order-1'),
                Money::of('4.00', 'GBP'),
                'shortfall:order-1:1',
                true,
            )->toPayload(),
        );
        self::assertSame(
            ['order_id' => 'order-1', 'amount' => ['amount' => '4.00', 'currency' => 'GBP'], 'sequence' => 3],
            new BalanceShortfallRecorded(OrderId::fromString('order-1'), Money::of('4.00', 'GBP'), 3)->toPayload(),
        );
        self::assertSame(
            [
                'order_id' => 'order-1',
                'outstanding' => ['amount' => '1.00', 'currency' => 'GBP'],
                'settled' => ['amount' => '3.00', 'currency' => 'GBP'],
                'reason' => 'paid_elsewhere',
            ],
            new BalanceShortfallReleased(
                OrderId::fromString('order-1'),
                Money::of('1.00', 'GBP'),
                Money::of('3.00', 'GBP'),
                ShortfallReleaseReason::PaidElsewhere,
            )->toPayload(),
        );
        self::assertSame(
            [
                'order_id' => 'order-1',
                'outstanding' => ['amount' => '3.00', 'currency' => 'GBP'],
                'settled' => ['amount' => '1.00', 'currency' => 'GBP'],
                'reference' => 'wo-1',
            ],
            new BalanceShortfallWrittenOff(
                OrderId::fromString('order-1'),
                Money::of('3.00', 'GBP'),
                Money::of('1.00', 'GBP'),
                'wo-1',
            )->toPayload(),
        );
        self::assertSame(
            [
                'payment' => 'payment-1',
                'dispute' => 'gw-dispute-1',
                'amount' => ['amount' => '16.00', 'currency' => 'GBP'],
            ],
            new BalanceChargebackOwedSettled(
                PaymentId::fromString('payment-1'),
                'gw-dispute-1',
                Money::of('16.00', 'GBP'),
            )->toPayload(),
        );
        self::assertSame([], new BalanceShortfallSettlementEnabled()->toPayload());
        self::assertSame([], new BalanceShortfallSettlementDisabled()->toPayload());
    }
}
