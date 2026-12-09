<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Allocation;

use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Allocation\AllocatedAmount;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Core\Allocation\AllocationSplit;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Vec;

#[CoversClass(AllocationSplit::class)]
final class AllocationSplitTest extends TestCase
{
    private function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    private function line(string $line, string $amount, string $order = 'order-1'): AllocatedAmount
    {
        return new AllocatedAmount(
            ObligationRef::forLine(OrderId::fromString($order), LineId::fromString($line)),
            $this->gbp($amount),
        );
    }

    private function order(string $amount, string $order = 'order-1'): AllocatedAmount
    {
        return new AllocatedAmount(ObligationRef::forOrder(OrderId::fromString($order)), $this->gbp($amount));
    }

    #[Test]
    public function aWellFormedLineSplitIsReturnedUnchanged(): void
    {
        $validated = AllocationSplit::validate(
            $this->gbp('50.00'),
            $this->line('goods', '30.00'),
            $this->line('service', '20.00'),
        );

        self::assertCount(2, $validated);
        self::assertTrue($validated[0]->amount->isEqualTo($this->gbp('30.00')));
        self::assertTrue($validated[1]->amount->isEqualTo($this->gbp('20.00')));
    }

    #[Test]
    public function aSingleLineCoveringTheWholeTotalIsValid(): void
    {
        $validated = AllocationSplit::validate($this->gbp('50.00'), $this->line('goods', '50.00'));

        self::assertCount(1, $validated);
    }

    #[Test]
    public function anEmptySplitIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A split must contain at least one line allocation.');

        AllocationSplit::validate($this->gbp('50.00'));
    }

    #[Test]
    public function anOrderLevelSliceIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A split allocation must target an order line.');

        AllocationSplit::validate($this->gbp('50.00'), $this->line('goods', '30.00'), $this->order('20.00'));
    }

    #[Test]
    public function aNonPositiveSliceIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A split allocation amount must be strictly positive.');

        AllocationSplit::validate($this->gbp('50.00'), $this->line('goods', '50.00'), $this->line('service', '0.00'));
    }

    #[Test]
    public function aSliceInADifferentCurrencyIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A split allocation currency must match the split total currency.');

        AllocationSplit::validate(
            $this->gbp('50.00'),
            new AllocatedAmount(
                ObligationRef::forLine(OrderId::fromString('order-1'), LineId::fromString('goods')),
                Money::of('50.00', 'EUR'),
            ),
        );
    }

    #[Test]
    public function linesOfDifferentOrdersAreRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A split must target lines of a single order.');

        AllocationSplit::validate(
            $this->gbp('50.00'),
            $this->line('goods', '30.00', 'order-1'),
            $this->line('service', '20.00', 'order-2'),
        );
    }

    #[Test]
    public function theSameLineTwiceIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A split cannot target the same line twice.');

        AllocationSplit::validate($this->gbp('60.00'), $this->line('goods', '30.00'), $this->line('goods', '30.00'));
    }

    #[Test]
    public function anUnderSumIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The split allocations must sum exactly to the split total.');

        AllocationSplit::validate($this->gbp('50.00'), $this->line('goods', '30.00'), $this->line('service', '10.00'));
    }

    #[Test]
    public function anOverSumIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The split allocations must sum exactly to the split total.');

        AllocationSplit::validate($this->gbp('50.00'), $this->line('goods', '30.00'), $this->line('service', '30.00'));
    }

    #[Test]
    public function theReturnedSlicesPreserveTheirObligations(): void
    {
        $validated = AllocationSplit::validate(
            $this->gbp('50.00'),
            $this->line('goods', '30.00'),
            $this->line('service', '20.00'),
        );

        $keys = Vec\map($validated, static fn(AllocatedAmount $s): string => $s->obligation->key());

        self::assertSame(['order-1#goods', 'order-1#service'], $keys);
    }
}
