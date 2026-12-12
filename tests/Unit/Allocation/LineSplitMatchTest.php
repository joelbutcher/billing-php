<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Allocation;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\AllocatedAmount;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Core\Allocation\LineSplitMatch;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(LineSplitMatch::class)]
final class LineSplitMatchTest extends TestCase
{
    #[Test]
    public function itCarriesThePerLineAppliedAmountsAndTheFoldedExcess(): void
    {
        $match = new LineSplitMatch(
            [$this->slice('goods', '30.00'), $this->slice('service', '20.00')],
            Money::of('8.00', 'GBP'),
        );

        self::assertCount(2, $match->applied);
        self::assertTrue($match->applied[0]->amount->isEqualTo(Money::of('30.00', 'GBP')));
        self::assertTrue($match->applied[1]->amount->isEqualTo(Money::of('20.00', 'GBP')));
        self::assertTrue($match->excess->isEqualTo(Money::of('8.00', 'GBP')));
    }

    #[Test]
    public function itReportsAnOverpaymentWhenTheFoldedExcessIsPositive(): void
    {
        $match = new LineSplitMatch([$this->slice('goods', '30.00')], Money::of('8.00', 'GBP'));

        self::assertTrue($match->hasOverpayment());
    }

    #[Test]
    public function itReportsNoOverpaymentWhenEveryLineAbsorbedItsSlice(): void
    {
        $match = new LineSplitMatch([$this->slice('goods', '30.00')], Money::zero('GBP'));

        self::assertFalse($match->hasOverpayment());
    }

    #[Test]
    public function itAcceptsASplitThatAppliedNothingAtAll(): void
    {
        $match = new LineSplitMatch([], Money::of('30.00', 'GBP'));

        self::assertSame([], $match->applied);
        self::assertTrue($match->hasOverpayment());
    }

    private function slice(string $line, string $amount): AllocatedAmount
    {
        return new AllocatedAmount(
            ObligationRef::forLine($this->order(), LineId::fromString($line)),
            Money::of($amount, 'GBP'),
        );
    }

    private function order(): OrderId
    {
        return OrderId::fromString('11111111-1111-4111-8111-111111111111');
    }
}
