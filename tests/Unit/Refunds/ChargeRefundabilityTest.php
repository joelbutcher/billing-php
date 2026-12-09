<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Refunds;

use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Refunds\ChargeRefundability;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ChargeRefundability::class)]
final class ChargeRefundabilityTest extends TestCase
{
    private function refundability(string $captured, string $alreadyRefunded): ChargeRefundability
    {
        return new ChargeRefundability(Money::of($captured, 'GBP'), Money::of($alreadyRefunded, 'GBP'));
    }

    #[Test]
    public function theRemainingRefundableIsTheCapturedAmountLessWhatWasAlreadyRefunded(): void
    {
        self::assertTrue(Money::of('20.00', 'GBP')->isEqualTo($this->refundability('100.00', '80.00')->remaining()));
    }

    #[Test]
    public function nothingHasBeenRefundedByDefault(): void
    {
        self::assertTrue(Money::of('100.00', 'GBP')->isEqualTo($this->refundability('100.00', '0.00')->remaining()));
    }

    #[Test]
    public function aRefundEqualToTheRemainingIsPermitted(): void
    {
        self::assertTrue($this->refundability('100.00', '80.00')->permits(Money::of('20.00', 'GBP')));
    }

    #[Test]
    public function aRefundBelowTheRemainingIsPermitted(): void
    {
        self::assertTrue($this->refundability('100.00', '80.00')->permits(Money::of('19.99', 'GBP')));
    }

    #[Test]
    public function aRefundOnePennyOverTheRemainingIsRejected(): void
    {
        self::assertFalse($this->refundability('100.00', '80.00')->permits(Money::of('20.01', 'GBP')));
    }

    #[Test]
    public function aZeroRefundIsRejected(): void
    {
        self::assertFalse($this->refundability('100.00', '0.00')->permits(Money::of('0.00', 'GBP')));
    }

    #[Test]
    public function aNegativeRefundIsRejected(): void
    {
        self::assertFalse($this->refundability('100.00', '0.00')->permits(Money::of('-1.00', 'GBP')));
    }

    #[Test]
    public function aRefundInADifferentCurrencyIsRejectedRatherThanThrowing(): void
    {
        self::assertFalse($this->refundability('100.00', '0.00')->permits(Money::of('10.00', 'USD')));
    }

    #[Test]
    public function aFullyRefundedChargePermitsNothingFurther(): void
    {
        $refundability = $this->refundability('42.00', '42.00');

        self::assertTrue(Money::zero('GBP')->isEqualTo($refundability->remaining()));
        self::assertFalse($refundability->permits(Money::of('0.01', 'GBP')));
    }

    #[Test]
    public function capturedAndAlreadyRefundedMustShareACurrency(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ChargeRefundability(Money::of('100.00', 'GBP'), Money::of('10.00', 'USD'));
    }

    #[Test]
    public function aNegativeCapturedAmountIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ChargeRefundability(Money::of('-1.00', 'GBP'), Money::zero('GBP'));
    }

    #[Test]
    public function aNegativeAlreadyRefundedTotalIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ChargeRefundability(Money::of('100.00', 'GBP'), Money::of('-1.00', 'GBP'));
    }

    #[Test]
    public function anAlreadyRefundedTotalExceedingTheCaptureIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ChargeRefundability(Money::of('100.00', 'GBP'), Money::of('100.01', 'GBP'));
    }
}
