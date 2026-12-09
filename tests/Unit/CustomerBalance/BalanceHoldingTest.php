<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\CustomerBalance;

use Brick\Money\Currency;
use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\CustomerBalance\BalanceHolding;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(BalanceHolding::class)]
final class BalanceHoldingTest extends TestCase
{
    private static function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    #[Test]
    public function aZeroHoldingHoldsNothingInItsCurrency(): void
    {
        $holding = BalanceHolding::zero(Currency::of('GBP'));

        self::assertTrue(self::gbp('0.00')->isEqualTo($holding->available));
        self::assertTrue($holding->isEmpty());
    }

    #[Test]
    public function creditRaisesTheAvailableAmount(): void
    {
        $holding = BalanceHolding::zero(Currency::of('GBP'))->credit(self::gbp('20.00'));

        self::assertTrue(self::gbp('20.00')->isEqualTo($holding->available));
        self::assertFalse($holding->isEmpty());
    }

    #[Test]
    public function creditsAccumulate(): void
    {
        $holding = BalanceHolding::zero(Currency::of('GBP'))->credit(self::gbp('20.00'))->credit(self::gbp('15.50'));

        self::assertTrue(self::gbp('35.50')->isEqualTo($holding->available));
    }

    #[Test]
    public function aNonPositiveCreditIsAnInvariantViolation(): void
    {
        $this->expectException(DomainException::class);

        BalanceHolding::zero(Currency::of('GBP'))->credit(self::gbp('0.00'));
    }

    #[Test]
    public function aCreditInAnotherCurrencyIsAnInvariantViolation(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A holding in GBP cannot be combined with an amount in EUR.');

        BalanceHolding::zero(Currency::of('GBP'))->credit(Money::of('20.00', 'EUR'));
    }

    #[Test]
    public function aHoldingCoversAnAmountEqualToItsAvailable(): void
    {
        self::assertTrue(BalanceHolding::of(self::gbp('20.00'))->covers(self::gbp('20.00')));
    }

    #[Test]
    public function aHoldingCoversAnAmountBelowItsAvailable(): void
    {
        self::assertTrue(BalanceHolding::of(self::gbp('20.00'))->covers(self::gbp('19.99')));
    }

    #[Test]
    public function aHoldingDoesNotCoverAnAmountOnePennyOverItsAvailable(): void
    {
        self::assertFalse(BalanceHolding::of(self::gbp('20.00'))->covers(self::gbp('20.01')));
    }

    #[Test]
    public function aHoldingDoesNotCoverANonPositiveAmount(): void
    {
        self::assertFalse(BalanceHolding::of(self::gbp('20.00'))->covers(self::gbp('0.00')));
    }

    #[Test]
    public function coveringAnAmountInAnotherCurrencyIsAnInvariantViolation(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A holding in GBP cannot be combined with an amount in EUR.');

        BalanceHolding::of(self::gbp('20.00'))->covers(Money::of('5.00', 'EUR'));
    }

    #[Test]
    public function debitLowersTheAvailableAmount(): void
    {
        $holding = BalanceHolding::of(self::gbp('50.00'))->debit(self::gbp('30.00'));

        self::assertTrue(self::gbp('20.00')->isEqualTo($holding->available));
    }

    #[Test]
    public function debitingTheEntireBalanceLeavesItEmpty(): void
    {
        $holding = BalanceHolding::of(self::gbp('20.00'))->debit(self::gbp('20.00'));

        self::assertTrue($holding->isEmpty());
    }

    #[Test]
    public function debitingMoreThanIsHeldIsAnInvariantViolation(): void
    {
        $this->expectException(DomainException::class);

        BalanceHolding::of(self::gbp('20.00'))->debit(self::gbp('20.01'));
    }

    #[Test]
    public function aNonPositiveDebitIsAnInvariantViolation(): void
    {
        $this->expectException(DomainException::class);

        BalanceHolding::of(self::gbp('20.00'))->debit(self::gbp('0.00'));
    }

    #[Test]
    public function aHoldingCannotBeCreatedWithANegativeAvailable(): void
    {
        $this->expectException(DomainException::class);

        BalanceHolding::of(self::gbp('-0.01'));
    }
}
