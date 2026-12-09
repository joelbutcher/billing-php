<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\CustomerBalance;

use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\CustomerBalance\ShortfallReleaseReason;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\CustomerBalance\CustomerBalancePayloads;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Type\Exception\CoercionException;
use UnexpectedValueException;

#[CoversClass(CustomerBalancePayloads::class)]
final class CustomerBalancePayloadsTest extends TestCase
{
    #[Test]
    public function orderIdRoundTripsThroughItsStringValue(): void
    {
        $orderId = OrderId::fromString('order-7');

        self::assertSame('order-7', CustomerBalancePayloads::orderId($orderId));
        self::assertTrue(CustomerBalancePayloads::orderIdFrom('order-7')->equals($orderId));
    }

    #[Test]
    public function aReleaseReasonRoundTripsThroughItsWireValue(): void
    {
        self::assertSame('order_final', CustomerBalancePayloads::releaseReason(ShortfallReleaseReason::OrderFinal));
        self::assertSame(ShortfallReleaseReason::OptedOut, CustomerBalancePayloads::releaseReasonFrom('opted_out'));
    }

    #[Test]
    public function creditSourceRoundTripsThroughItsWireValue(): void
    {
        self::assertSame('goodwill', CustomerBalancePayloads::creditSource(CreditSource::Goodwill));
        self::assertSame(CreditSource::RefundToBalance, CustomerBalancePayloads::creditSourceFrom('refund_to_balance'));
    }

    #[Test]
    public function anOrdinaryCreditOriginRoundTripsWithNoRefundOnTheWire(): void
    {
        $origin = CreditOrigin::of(CreditSource::Goodwill);

        self::assertNull(CustomerBalancePayloads::refundOf($origin));

        $restored = CustomerBalancePayloads::creditOriginFrom(
            CustomerBalancePayloads::creditSource($origin->source),
            CustomerBalancePayloads::refundOf($origin),
        );

        self::assertSame(CreditSource::Goodwill, $restored->source);
        self::assertTrue($restored->refund->isNone());
    }

    #[Test]
    public function aRefundCreditOriginRoundTripsCarryingItsRefund(): void
    {
        $origin = CreditOrigin::refundToBalance(RefundId::fromString('refund-1'));

        self::assertSame('refund-1', CustomerBalancePayloads::refundOf($origin));

        $restored = CustomerBalancePayloads::creditOriginFrom(
            CustomerBalancePayloads::creditSource($origin->source),
            CustomerBalancePayloads::refundOf($origin),
        );

        self::assertSame(CreditSource::RefundToBalance, $restored->source);
        self::assertTrue($restored->refund->isSomeAnd(static fn(RefundId $id): bool => $id->equals(RefundId::fromString(
            'refund-1',
        ))));
    }

    #[Test]
    public function aRefundCreditWithNoRefundOnTheWireIsACorruptEvent(): void
    {
        // The encoder can never write this pair, so reading it means the stored
        // event is not what this context wrote.
        $this->expectException(CoercionException::class);

        CustomerBalancePayloads::creditOriginFrom('refund_to_balance', null);
    }

    #[Test]
    public function aLinkedPrepaymentRoundTripsCarryingItsPayment(): void
    {
        $origin = CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1'));

        self::assertSame('payment-1', CustomerBalancePayloads::paymentOf($origin));
        self::assertNull(CustomerBalancePayloads::paymentOf(CreditOrigin::of(CreditSource::Prepayment)));

        $restored = CustomerBalancePayloads::creditOriginFrom(
            CustomerBalancePayloads::creditSource($origin->source),
            CustomerBalancePayloads::refundOf($origin),
            CustomerBalancePayloads::paymentOf($origin),
        );

        self::assertSame(CreditSource::Prepayment, $restored->source);
        self::assertTrue($restored->payment->isSomeAnd(static fn(PaymentId $id): bool => $id->equals(PaymentId::fromString(
            'payment-1',
        ))));
    }

    #[Test]
    public function aCreditStoredBeforePaymentsWereNamedDecodesNamingNone(): void
    {
        $restored = CustomerBalancePayloads::creditOriginFrom('prepayment', null);

        self::assertSame(CreditSource::Prepayment, $restored->source);
        self::assertTrue($restored->payment->isNone());
    }

    #[Test]
    public function aPaymentOnACreditThatIsNotAPrepaymentIsACorruptEvent(): void
    {
        // Only a prepayment can name the payment that brought it in, so the encoder can
        // never write a payment beside any other source.
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Only a prepayment credit can name a payment');

        CustomerBalancePayloads::creditOriginFrom('goodwill', null, 'payment-1');
    }

    #[Test]
    public function aCashTopUpRoundTripsCarryingItsCharge(): void
    {
        $charge = new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1');
        $origin = CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1'), $charge);

        self::assertSame(
            ['provider' => 'stripe', 'type' => 'charge', 'id' => 'ch_1'],
            CustomerBalancePayloads::chargeOf($origin),
        );
        self::assertNull(CustomerBalancePayloads::chargeOf(CreditOrigin::prepaymentFor(PaymentId::fromString(
            'payment-1',
        ))));

        $restored = CustomerBalancePayloads::creditOriginFrom(
            CustomerBalancePayloads::creditSource($origin->source),
            CustomerBalancePayloads::refundOf($origin),
            CustomerBalancePayloads::paymentOf($origin),
            CustomerBalancePayloads::chargeOf($origin),
        );

        self::assertEquals($origin, $restored);
    }

    #[Test]
    public function aChargeWithNoPaymentIsACorruptEvent(): void
    {
        // A charge is only ever written beside the payment it captured.
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('A stored "prepayment" credit names a charge but no payment.');

        CustomerBalancePayloads::creditOriginFrom('prepayment', null, null, [
            'provider' => 'stripe',
            'type' => 'charge',
            'id' => 'ch_1',
        ]);
    }

    #[Test]
    public function aChargeOnACreditThatIsNotAPrepaymentIsACorruptEvent(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('A stored "goodwill" credit names a charge but no payment.');

        CustomerBalancePayloads::creditOriginFrom('goodwill', null, null, [
            'provider' => 'stripe',
            'type' => 'charge',
            'id' => 'ch_1',
        ]);
    }

    #[Test]
    public function aCapturedPrepaymentRoundTripsCarryingItsCapture(): void
    {
        $charge = new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1');
        $origin = CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1'), $charge, 'evt_capture_1');

        self::assertSame('evt_capture_1', CustomerBalancePayloads::captureOf($origin));
        self::assertNull(CustomerBalancePayloads::captureOf(CreditOrigin::prepaymentFor(PaymentId::fromString(
            'payment-1',
        ))));

        $restored = CustomerBalancePayloads::creditOriginFrom(
            CustomerBalancePayloads::creditSource($origin->source),
            CustomerBalancePayloads::refundOf($origin),
            CustomerBalancePayloads::paymentOf($origin),
            CustomerBalancePayloads::chargeOf($origin),
            CustomerBalancePayloads::captureOf($origin),
        );

        self::assertEquals($origin, $restored);
    }

    #[Test]
    public function aCaptureCanBeNamedWithoutACharge(): void
    {
        $restored = CustomerBalancePayloads::creditOriginFrom('prepayment', null, 'payment-1', null, 'evt_capture_1');

        self::assertTrue($restored->charge->isNone());
        self::assertEquals(
            CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1'), null, 'evt_capture_1'),
            $restored,
        );
    }

    #[Test]
    public function aRefundCreditThatNamesACaptureButNoPaymentIsACorruptEvent(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('A stored "refund_to_balance" credit names a capture but no payment.');

        CustomerBalancePayloads::creditOriginFrom('refund_to_balance', 'refund-1', null, null, 'evt_capture_1');
    }

    #[Test]
    public function aRefundCreditThatNamesAChargeButNoPaymentIsACorruptEvent(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('A stored "refund_to_balance" credit names a charge but no payment.');

        CustomerBalancePayloads::creditOriginFrom('refund_to_balance', 'refund-1', null, [
            'provider' => 'stripe',
            'type' => 'charge',
            'id' => 'ch_1',
        ]);
    }

    #[Test]
    public function aCreditStoredBeforeCapturesWereNamedDecodesNamingNone(): void
    {
        $restored = CustomerBalancePayloads::creditOriginFrom('prepayment', null, 'payment-1');

        self::assertTrue($restored->capture->isNone());
        self::assertEquals(CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1')), $restored);
    }

    #[Test]
    public function aCaptureWithNoPaymentIsACorruptEvent(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('A stored "prepayment" credit names a capture but no payment.');

        CustomerBalancePayloads::creditOriginFrom('prepayment', null, null, null, 'evt_capture_1');
    }

    #[Test]
    public function externalRefRoundTripsThroughItsProviderTypeAndId(): void
    {
        $ref = new ExternalRef(Provider::fromString('stripe'), 'customer', 'cus_1');

        $encoded = CustomerBalancePayloads::externalRef($ref);

        self::assertSame(['provider' => 'stripe', 'type' => 'customer', 'id' => 'cus_1'], $encoded);
        self::assertTrue(CustomerBalancePayloads::externalRefFrom($encoded)->equals($ref));
    }

    #[Test]
    public function anApplicationIdentityRoundTripsAndDefaultsToNone(): void
    {
        self::assertSame('draw-1', CustomerBalancePayloads::applicationFrom('draw-1'));
        self::assertNull(CustomerBalancePayloads::applicationFrom(null));
    }

    #[Test]
    public function anEmptyApplicationIdentityIsACorruptEvent(): void
    {
        $this->expectException(CoercionException::class);

        CustomerBalancePayloads::applicationFrom('');
    }
}
