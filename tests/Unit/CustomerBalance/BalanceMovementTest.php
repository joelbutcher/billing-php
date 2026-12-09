<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\CustomerBalance;

use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Core\CustomerBalance\BalanceMovement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(BalanceMovement::class)]
final class BalanceMovementTest extends TestCase
{
    #[Test]
    public function assertPositiveMovementPassesForAStrictlyPositiveAmount(): void
    {
        BalanceMovement::assertPositiveMovement(Money::of('0.01', 'GBP'), 'unused message');
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    #[DataProvider('nonPositiveAmounts')]
    public function assertPositiveMovementThrowsTheGivenMessageForZeroOrNegative(string $amount): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A credit amount must be strictly positive.');

        BalanceMovement::assertPositiveMovement(
            Money::of($amount, 'GBP'),
            'A credit amount must be strictly positive.',
        );
    }

    /** @return iterable<string, array{string}> */
    public static function nonPositiveAmounts(): iterable
    {
        yield 'zero' => ['0.00'];
        yield 'negative' => ['-0.01'];
    }

    #[Test]
    #[DataProvider('validReversals')]
    public function assertReversiblePassesForAPositiveAmountUpToTheApplied(string $amount): void
    {
        BalanceMovement::assertReversible(Money::of($amount, 'GBP'), Money::of('50.00', 'GBP'));
        $this->expectNotToPerformAssertions();
    }

    /** @return iterable<string, array{string}> */
    public static function validReversals(): iterable
    {
        yield 'smallest positive' => ['0.01'];
        yield 'exactly the applied' => ['50.00'];
    }

    #[Test]
    #[DataProvider('invalidReversals')]
    public function assertReversibleThrowsForNonPositiveOrBeyondTheApplied(string $amount): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'A reversal cannot exceed the amount previously applied to the order in that currency.',
        );

        BalanceMovement::assertReversible(Money::of($amount, 'GBP'), Money::of('50.00', 'GBP'));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidReversals(): iterable
    {
        yield 'zero' => ['0.00'];
        yield 'negative' => ['-0.01'];
        yield 'one penny beyond the applied' => ['50.01'];
    }
}
