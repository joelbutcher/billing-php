<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Allocation;

use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Allocation\FundingCapacity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(FundingCapacity::class)]
final class FundingCapacityTest extends TestCase
{
    #[Test]
    public function theRemainderIsWhatWasFundedLessWhatIsAlreadyAllocated(): void
    {
        self::assertTrue(self::gbp('20.00')->isEqualTo(self::capacity('50.00', '30.00')->remaining()));
    }

    #[Test]
    public function exactlyHasNothingAllocatedYet(): void
    {
        $capacity = FundingCapacity::exactly(self::gbp('42.00'));

        self::assertTrue(self::gbp('42.00')->isEqualTo($capacity->funded));
        self::assertTrue(self::gbp('0.00')->isEqualTo($capacity->alreadyAllocated));
        self::assertTrue(self::gbp('42.00')->isEqualTo($capacity->remaining()));
    }

    #[Test]
    public function anOfferEqualToTheRemainderIsPermitted(): void
    {
        self::assertTrue(self::capacity('50.00', '30.00')->permits(self::gbp('20.00')));
    }

    #[Test]
    public function anOfferOneMinorUnitPastTheRemainderIsNotPermitted(): void
    {
        self::assertFalse(self::capacity('50.00', '30.00')->permits(self::gbp('20.01')));
    }

    #[Test]
    public function aZeroOfferIsNotPermitted(): void
    {
        self::assertFalse(self::capacity('50.00', '0.00')->permits(self::gbp('0.00')));
    }

    #[Test]
    public function aNegativeOfferIsNotPermitted(): void
    {
        self::assertFalse(self::capacity('50.00', '0.00')->permits(self::gbp('-1.00')));
    }

    #[Test]
    public function anOfferInAnotherCurrencyIsNotPermitted(): void
    {
        self::assertFalse(self::capacity('50.00', '0.00')->permits(Money::of('10.00', 'EUR')));
    }

    #[Test]
    public function theTwoFiguresMustShareACurrency(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The funded amount and already-allocated total must share a currency.');

        new FundingCapacity(self::gbp('50.00'), Money::of('0.00', 'EUR'));
    }

    #[Test]
    public function theAlreadyAllocatedTotalCannotBeNegative(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An already-allocated total cannot be negative.');

        self::capacity('50.00', '-0.01');
    }

    #[Test]
    public function theAlreadyAllocatedTotalCannotExceedWhatWasFunded(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The already-allocated total cannot exceed the funded amount.');

        self::capacity('50.00', '50.01');
    }

    #[Test]
    public function aFullyAllocatedSourceIsAccepted(): void
    {
        self::assertTrue(self::capacity('50.00', '50.00')->remaining()->isZero());
    }

    private static function capacity(string $funded, string $alreadyAllocated): FundingCapacity
    {
        return new FundingCapacity(self::gbp($funded), self::gbp($alreadyAllocated));
    }

    private static function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }
}
