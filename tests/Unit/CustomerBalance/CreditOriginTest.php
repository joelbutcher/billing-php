<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\CustomerBalance;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(CreditOrigin::class)]
final class CreditOriginTest extends TestCase
{
    #[Test]
    public function anOrdinaryCreditNamesNoRefund(): void
    {
        $origin = CreditOrigin::of(CreditSource::Goodwill);

        self::assertSame(CreditSource::Goodwill, $origin->source);
        self::assertTrue($origin->refund->isNone());
        self::assertTrue($origin->payment->isNone());
        self::assertTrue($origin->charge->isNone());
    }

    #[Test]
    public function aLinkedPrepaymentNamesThePaymentThatBroughtTheMoneyIn(): void
    {
        $origin = CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1'));

        self::assertSame(CreditSource::Prepayment, $origin->source);
        self::assertTrue($origin->refund->isNone());
        self::assertTrue($origin->payment->isSomeAnd(static fn(PaymentId $id): bool => $id->equals(PaymentId::fromString(
            'payment-1',
        ))));
        self::assertTrue($origin->charge->isNone());
    }

    #[Test]
    public function aCashTopUpNamesTheGatewayChargeThatCapturedIt(): void
    {
        $charge = new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1');

        $origin = CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1'), $charge);

        self::assertSame(CreditSource::Prepayment, $origin->source);
        self::assertTrue($origin->payment->isSomeAnd(static fn(PaymentId $id): bool => $id->equals(PaymentId::fromString(
            'payment-1',
        ))));
        self::assertTrue($origin->charge->isSomeAnd(static fn(ExternalRef $named): bool => $named->equals($charge)));
    }

    #[Test]
    public function aPrepaymentNamesNoCaptureUnlessGivenOne(): void
    {
        self::assertTrue(CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1'))->capture->isNone());
    }

    #[Test]
    public function aPrepaymentCanNameTheGatewayEventThatCapturedIt(): void
    {
        $origin = CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1'), null, 'evt_capture_1');

        self::assertSame('evt_capture_1', $origin->capture->unwrapOr(null));
    }

    #[Test]
    public function aCaptureCannotBeNamedByAnEmptyString(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A capture must be named by a non-empty gateway event id.');

        CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1'), null, '');
    }

    #[Test]
    public function noOtherCreditNamesACapture(): void
    {
        self::assertTrue(CreditOrigin::of(CreditSource::Goodwill)->capture->isNone());
        self::assertTrue(CreditOrigin::refundToBalance(RefundId::fromString('refund-1'))->capture->isNone());
    }

    /**
     * @return iterable<string, array{CreditSource}>
     */
    public static function sourcesThatAreNotRefunds(): iterable
    {
        foreach (CreditSource::cases() as $source) {
            if ($source === CreditSource::RefundToBalance) {
                continue;
            }

            yield $source->value => [$source];
        }
    }

    #[Test]
    #[DataProvider('sourcesThatAreNotRefunds')]
    public function everySourceOtherThanARefundIsConstructedWithoutOne(CreditSource $source): void
    {
        self::assertSame($source, CreditOrigin::of($source)->source);
    }

    #[Test]
    public function aRefundCreditNamesTheRefundItSettles(): void
    {
        $origin = CreditOrigin::refundToBalance(RefundId::fromString('refund-1'));

        self::assertSame(CreditSource::RefundToBalance, $origin->source);
        self::assertTrue($origin->payment->isNone());
        self::assertTrue($origin->charge->isNone());
        self::assertTrue($origin->refund->isSomeAnd(static fn(RefundId $id): bool => $id->equals(RefundId::fromString(
            'refund-1',
        ))));
    }

    #[Test]
    public function aRefundCreditCannotBeConstructedWithoutItsRefund(): void
    {
        // The bypass this closes: crediting a balance as a refund with nothing to
        // point at is how the cumulative cap used to be walked around.
        $this->expectException(InvalidArgumentException::class);

        CreditOrigin::of(CreditSource::RefundToBalance);
    }
}
