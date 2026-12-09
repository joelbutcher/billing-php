<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Payments;

use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Core\Payments\PaymentAmountPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(PaymentAmountPolicy::class)]
final class PaymentAmountPolicyTest extends TestCase
{
    #[Test]
    public function assertPositivePassesForAStrictlyPositiveAmount(): void
    {
        PaymentAmountPolicy::assertPositive(Money::of('0.01', 'GBP'), 'An authorization amount');
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    #[DataProvider('nonPositiveAmounts')]
    public function assertPositiveThrowsWithTheSubjectForZeroOrNegative(string $amount): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An authorization amount must be strictly positive.');

        PaymentAmountPolicy::assertPositive(Money::of($amount, 'GBP'), 'An authorization amount');
    }

    /** @return iterable<string, array{string}> */
    public static function nonPositiveAmounts(): iterable
    {
        yield 'zero' => ['0.00'];
        yield 'negative' => ['-0.01'];
    }

    #[Test]
    public function assertSameCurrencyPassesWhenCurrenciesMatch(): void
    {
        PaymentAmountPolicy::assertSameCurrency(Money::of('5.00', 'GBP'), Money::of('10.00', 'GBP'));
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function assertSameCurrencyThrowsWithThePaymentCurrencyCodeWhenTheyDiffer(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The amount currency must match the payment currency GBP.');

        PaymentAmountPolicy::assertSameCurrency(Money::of('5.00', 'EUR'), Money::of('10.00', 'GBP'));
    }

    #[Test]
    #[DataProvider('withinCeiling')]
    public function assertWithinCeilingPassesUpToTheCeiling(string $captured, string $increment): void
    {
        PaymentAmountPolicy::assertWithinCeiling(
            Money::of($captured, 'GBP'),
            Money::of($increment, 'GBP'),
            Money::of('100.00', 'GBP'),
        );
        $this->expectNotToPerformAssertions();
    }

    /** @return iterable<string, array{string, string}> */
    public static function withinCeiling(): iterable
    {
        yield 'fresh, exactly at ceiling' => ['0.00', '100.00'];
        yield 'partial then up to ceiling' => ['40.00', '60.00'];
    }

    #[Test]
    public function assertWithinCeilingThrowsPositivityFirstForANonPositiveIncrement(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A captured amount must be strictly positive.');

        PaymentAmountPolicy::assertWithinCeiling(
            Money::of('0.00', 'GBP'),
            Money::of('0.00', 'GBP'),
            Money::of('100.00', 'GBP'),
        );
    }

    #[Test]
    #[DataProvider('exceedsCeiling')]
    public function assertWithinCeilingThrowsWhenTheCumulativeTotalExceedsTheCeiling(
        string $captured,
        string $increment,
    ): void {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The cumulative captured amount cannot exceed the authorized amount.');

        PaymentAmountPolicy::assertWithinCeiling(
            Money::of($captured, 'GBP'),
            Money::of($increment, 'GBP'),
            Money::of('100.00', 'GBP'),
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function exceedsCeiling(): iterable
    {
        yield 'fresh, one penny over' => ['0.00', '100.01'];
        yield 'partial, one penny over' => ['50.00', '50.01'];
    }

    #[Test]
    #[DataProvider('withinSettled')]
    public function assertDisputeWithinSettledPassesUpToTheCapturedTotal(string $increment): void
    {
        PaymentAmountPolicy::assertDisputeWithinSettled(Money::of($increment, 'GBP'), Money::of('100.00', 'GBP'));
        $this->expectNotToPerformAssertions();
    }

    /** @return iterable<string, array{string}> */
    public static function withinSettled(): iterable
    {
        yield 'a partial claim' => ['40.00'];
        yield 'exactly the captured total' => ['100.00'];
    }

    #[Test]
    public function assertDisputeWithinSettledThrowsPositivityFirstForANonPositiveIncrement(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A dispute amount must be strictly positive.');

        PaymentAmountPolicy::assertDisputeWithinSettled(Money::of('-0.01', 'GBP'), Money::of('100.00', 'GBP'));
    }

    #[Test]
    public function assertDisputeWithinSettledThrowsWhenTheClaimExceedsTheCapturedTotal(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A dispute cannot exceed the captured or confirmed amount.');

        PaymentAmountPolicy::assertDisputeWithinSettled(Money::of('100.01', 'GBP'), Money::of('100.00', 'GBP'));
    }

    #[Test]
    public function assertWithinUndrawnHoldPassesUpToTheWholeResidual(): void
    {
        // Releasing the entire residual after a partial capture is the ordinary use of a partial
        // reversal, so the boundary is inclusive.
        PaymentAmountPolicy::assertWithinUndrawnHold(
            Money::of('60.00', 'GBP'),
            Money::of('40.00', 'GBP'),
            Money::of('100.00', 'GBP'),
        );
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function assertWithinUndrawnHoldThrowsPositivityFirstForANonPositiveAmount(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An authorization reversal must be strictly positive.');

        PaymentAmountPolicy::assertWithinUndrawnHold(
            Money::of('0.00', 'GBP'),
            Money::of('0.00', 'GBP'),
            Money::of('100.00', 'GBP'),
        );
    }

    #[Test]
    public function assertWithinUndrawnHoldThrowsWhenTheReversalWouldEatCapturedMoney(): void
    {
        // Only the undrawn part of a hold can be given back; the captured part is already money.
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An authorization reversal cannot exceed the undrawn part of the hold.');

        PaymentAmountPolicy::assertWithinUndrawnHold(
            Money::of('60.00', 'GBP'),
            Money::of('40.01', 'GBP'),
            Money::of('100.00', 'GBP'),
        );
    }
}
