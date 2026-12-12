<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Allocation;

use Brick\Money\Money;
use JoelButcher\Billing\Core\Allocation\AllocationMatch;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AllocationMatch::class)]
final class AllocationMatchTest extends TestCase
{
    #[Test]
    public function itCarriesTheAppliedAndExcessAmounts(): void
    {
        $match = new AllocationMatch(Money::of('42.00', 'GBP'), Money::of('8.00', 'GBP'));

        self::assertTrue($match->applied->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertTrue($match->excess->isEqualTo(Money::of('8.00', 'GBP')));
    }

    #[Test]
    public function itReportsAnOverpaymentWhenTheExcessIsPositive(): void
    {
        $match = new AllocationMatch(Money::of('42.00', 'GBP'), Money::of('8.00', 'GBP'));

        self::assertTrue($match->hasOverpayment());
    }

    #[Test]
    public function itReportsNoOverpaymentWhenTheExcessIsZero(): void
    {
        $match = new AllocationMatch(Money::of('42.00', 'GBP'), Money::zero('GBP'));

        self::assertFalse($match->hasOverpayment());
    }

    #[Test]
    public function itReportsAnAppliedAmountWhenTheAppliedIsPositive(): void
    {
        $match = new AllocationMatch(Money::of('42.00', 'GBP'), Money::zero('GBP'));

        self::assertTrue($match->hasApplied());
    }

    #[Test]
    public function itReportsNothingAppliedWhenTheAppliedIsZero(): void
    {
        $match = new AllocationMatch(Money::zero('GBP'), Money::of('8.00', 'GBP'));

        self::assertFalse($match->hasApplied());
    }
}
