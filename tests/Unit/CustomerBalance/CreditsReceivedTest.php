<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\CustomerBalance;

use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Core\CustomerBalance\CreditsReceived;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(CreditsReceived::class)]
final class CreditsReceivedTest extends TestCase
{
    #[Test]
    public function aBalanceThatReceivedNothingHasReceivedNoCredit(): void
    {
        $none = CreditsReceived::none();

        self::assertFalse($none->contains(self::refund('refund-1')));
        self::assertFalse($none->contains(self::capture('payment-1', 'evt_1')));
    }

    #[Test]
    public function aRefundCreditIsRecognisedByItsRefund(): void
    {
        $received = self::received(self::refund('refund-1'));

        self::assertTrue($received->contains(self::refund('refund-1')));
        self::assertFalse($received->contains(self::refund('refund-2')));
    }

    #[Test]
    public function aCapturedTopUpIsRecognisedByItsPaymentAndCapture(): void
    {
        $received = self::received(self::capture('payment-1', 'evt_1'));

        self::assertTrue($received->contains(self::capture('payment-1', 'evt_1')));
        self::assertFalse($received->contains(self::capture('payment-1', 'evt_2')));
        self::assertFalse($received->contains(self::capture('payment-2', 'evt_1')));
    }

    #[Test]
    public function aRefundAndACaptureWithTheSameNameAreDifferentCredits(): void
    {
        $received = self::received(self::refund('evt_1'));

        self::assertFalse($received->contains(self::capture('evt_1', 'evt_1')));
    }

    #[Test]
    public function aCreditThatNamesNothingDurableIsNeverRecognised(): void
    {
        $uncaptured = CreditOrigin::prepaymentFor(PaymentId::fromString('payment-1'));
        $goodwill = CreditOrigin::of(CreditSource::Goodwill);

        $received = self::received($uncaptured, $goodwill);

        self::assertFalse($received->contains($uncaptured));
        self::assertFalse($received->contains($goodwill));
        self::assertEquals(CreditsReceived::none(), $received);
    }

    #[Test]
    public function aRecordKeepsEveryCreditItReceived(): void
    {
        $received = self::received(
            self::refund('refund-1'),
            self::capture('payment-1', 'evt_1'),
            self::refund('refund-2'),
        );

        self::assertTrue($received->contains(self::refund('refund-1')));
        self::assertTrue($received->contains(self::capture('payment-1', 'evt_1')));
        self::assertTrue($received->contains(self::refund('refund-2')));
    }

    private static function received(CreditOrigin ...$origins): CreditsReceived
    {
        $received = CreditsReceived::none();

        foreach ($origins as $origin) {
            $received->record($origin);
        }

        return $received;
    }

    private static function refund(string $id): CreditOrigin
    {
        return CreditOrigin::refundToBalance(RefundId::fromString($id));
    }

    /**
     * @param non-empty-string $capture
     */
    private static function capture(string $payment, string $capture): CreditOrigin
    {
        return CreditOrigin::prepaymentFor(PaymentId::fromString($payment), null, $capture);
    }
}
