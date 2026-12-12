<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Allocation;

use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Core\Allocation\AllocationMatching;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AllocationMatching::class)]
final class AllocationMatchingTest extends TestCase
{
    private function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    // --- match: applied + excess against the OWNED remaining -------------

    #[Test]
    public function anOfferEqualToTheRemainingAllocatesItAllWithNoExcess(): void
    {
        $match = AllocationMatching::match($this->gbp('42.00'), $this->gbp('42.00'));

        self::assertTrue($match->applied->isEqualTo($this->gbp('42.00')));
        self::assertTrue($match->excess->isEqualTo($this->gbp('0.00')));
        self::assertFalse($match->hasOverpayment());
    }

    #[Test]
    public function anOfferBelowTheRemainingAllocatesOnlyWhatIsOffered(): void
    {
        $match = AllocationMatching::match($this->gbp('40.00'), $this->gbp('100.00'));

        self::assertTrue($match->applied->isEqualTo($this->gbp('40.00')));
        self::assertTrue($match->excess->isEqualTo($this->gbp('0.00')));
        self::assertFalse($match->hasOverpayment());
    }

    #[Test]
    public function anOfferAboveTheRemainingCapsAtTheRemainingAndSpillsTheExactExcess(): void
    {
        $match = AllocationMatching::match($this->gbp('50.00'), $this->gbp('42.00'));

        self::assertTrue($match->applied->isEqualTo($this->gbp('42.00')));
        self::assertTrue($match->excess->isEqualTo($this->gbp('8.00')));
        self::assertTrue($match->hasOverpayment());
    }

    #[Test]
    public function anOfferOnePennyAboveTheRemainingSpillsOnePenny(): void
    {
        $match = AllocationMatching::match($this->gbp('42.01'), $this->gbp('42.00'));

        self::assertTrue($match->applied->isEqualTo($this->gbp('42.00')));
        self::assertTrue($match->excess->isEqualTo($this->gbp('0.01')));
    }

    #[Test]
    public function anOfferAgainstAFullyAllocatedObligationSpillsEntirely(): void
    {
        $match = AllocationMatching::match($this->gbp('8.00'), $this->gbp('0.00'));

        self::assertTrue($match->applied->isEqualTo($this->gbp('0.00')));
        self::assertTrue($match->excess->isEqualTo($this->gbp('8.00')));
        self::assertTrue($match->hasOverpayment());
    }

    // --- match: guards ----------------------------------------------------

    #[Test]
    public function aZeroOfferIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An allocated amount must be strictly positive.');

        AllocationMatching::match($this->gbp('0.00'), $this->gbp('42.00'));
    }

    #[Test]
    public function aNegativeOfferIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An allocated amount must be strictly positive.');

        AllocationMatching::match($this->gbp('-1.00'), $this->gbp('42.00'));
    }

    #[Test]
    public function anOfferInADifferentCurrencyToTheObligationIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The allocated amount currency must match the obligation currency.');

        AllocationMatching::match(Money::of('42.00', 'EUR'), $this->gbp('42.00'));
    }

    // --- reverse ----------------------------------------------------------

    #[Test]
    public function reversingTheWholeAllocationLeavesNothingAllocated(): void
    {
        $net = AllocationMatching::reverse($this->gbp('42.00'), $this->gbp('42.00'));

        self::assertTrue($net->isEqualTo($this->gbp('0.00')));
    }

    #[Test]
    public function reversingPartOfTheAllocationLeavesTheRemainder(): void
    {
        $net = AllocationMatching::reverse($this->gbp('20.00'), $this->gbp('50.00'));

        self::assertTrue($net->isEqualTo($this->gbp('30.00')));
    }

    #[Test]
    public function aZeroReversalIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A reversed amount must be strictly positive.');

        AllocationMatching::reverse($this->gbp('0.00'), $this->gbp('42.00'));
    }

    #[Test]
    public function aNegativeReversalIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A reversed amount must be strictly positive.');

        AllocationMatching::reverse($this->gbp('-1.00'), $this->gbp('42.00'));
    }

    #[Test]
    public function reversingMoreThanIsAllocatedIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Cannot reverse more than the amount currently allocated to the obligation.');

        AllocationMatching::reverse($this->gbp('43.00'), $this->gbp('42.00'));
    }

    #[Test]
    public function aReversalInADifferentCurrencyIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The reversed amount currency must match the allocated currency.');

        AllocationMatching::reverse(Money::of('42.00', 'EUR'), $this->gbp('42.00'));
    }
}
