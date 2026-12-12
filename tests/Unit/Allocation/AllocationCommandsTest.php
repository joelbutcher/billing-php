<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Allocation;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\AllocatedAmount;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingCapacity;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Core\Allocation\Command\AllocateFunding;
use JoelButcher\Billing\Core\Allocation\Command\AllocateFundingAcrossLines;
use JoelButcher\Billing\Core\Allocation\Command\CloseAllocation;
use JoelButcher\Billing\Core\Allocation\Command\OpenAllocation;
use JoelButcher\Billing\Core\Allocation\Command\ReverseAllocation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(OpenAllocation::class)]
#[CoversClass(AllocateFunding::class)]
#[CoversClass(AllocateFundingAcrossLines::class)]
#[CoversClass(ReverseAllocation::class)]
#[CoversClass(CloseAllocation::class)]
final class AllocationCommandsTest extends TestCase
{
    private function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    #[Test]
    public function openAllocationCarriesTheOrderTotalAndLineCaps(): void
    {
        $cap = new AllocatedAmount(
            ObligationRef::forLine(OrderId::fromString('order-1'), LineId::fromString('goods')),
            $this->gbp('30.00'),
        );

        $command = new OpenAllocation(
            AllocationId::fromString('alloc-1'),
            OrderId::fromString('order-1'),
            $this->gbp('50.00'),
            [$cap],
        );

        self::assertSame('alloc-1', $command->allocationId->value);
        self::assertSame('order-1', $command->order->value);
        self::assertTrue($command->obligationTotal->isEqualTo($this->gbp('50.00')));
        self::assertCount(1, $command->lineCaps);
        self::assertTrue($command->lineCaps[0]->equals($cap));
    }

    #[Test]
    public function allocateFundingCarriesTheSourceOfferedAndCapacity(): void
    {
        $command = new AllocateFunding(
            AllocationId::fromString('alloc-1'),
            FundingSourceRef::capturedPayment('pay-1'),
            $this->gbp('50.00'),
            new FundingCapacity($this->gbp('80.00'), $this->gbp('30.00')),
        );

        self::assertSame('alloc-1', $command->allocationId->value);
        self::assertTrue($command->source->equals(FundingSourceRef::capturedPayment('pay-1')));
        self::assertTrue($command->offered->isEqualTo($this->gbp('50.00')));
        self::assertTrue($command->capacity->funded->isEqualTo($this->gbp('80.00')));
        self::assertTrue($command->capacity->alreadyAllocated->isEqualTo($this->gbp('30.00')));
    }

    #[Test]
    public function allocateFundingAcrossLinesCarriesItsOfferAndLineSlices(): void
    {
        $goods = new AllocatedAmount(
            ObligationRef::forLine(OrderId::fromString('order-1'), LineId::fromString('goods')),
            $this->gbp('30.00'),
        );

        $command = new AllocateFundingAcrossLines(
            AllocationId::fromString('alloc-1'),
            FundingSourceRef::capturedPayment('pay-1'),
            $this->gbp('30.00'),
            FundingCapacity::exactly($this->gbp('30.00')),
            [$goods],
        );

        self::assertTrue($command->source->equals(FundingSourceRef::capturedPayment('pay-1')));
        self::assertTrue($command->offered->isEqualTo($this->gbp('30.00')));
        self::assertTrue($command->capacity->remaining()->isEqualTo($this->gbp('30.00')));
        self::assertCount(1, $command->lines);
        self::assertTrue($command->lines[0]->equals($goods));
    }

    #[Test]
    public function reverseAllocationCarriesTheSourceObligationAndAmount(): void
    {
        $command = new ReverseAllocation(
            AllocationId::fromString('alloc-1'),
            FundingSourceRef::capturedPayment('pay-1'),
            ObligationRef::forOrder(OrderId::fromString('order-1')),
            $this->gbp('42.00'),
        );

        self::assertSame('alloc-1', $command->allocationId->value);
        self::assertTrue($command->source->equals(FundingSourceRef::capturedPayment('pay-1')));
        self::assertTrue($command->obligation->equals(ObligationRef::forOrder(OrderId::fromString('order-1'))));
        self::assertTrue($command->amount->isEqualTo($this->gbp('42.00')));
    }

    #[Test]
    public function closeAllocationNamesTheStreamItCloses(): void
    {
        $command = new CloseAllocation(AllocationId::fromString('alloc-1'));

        self::assertSame('alloc-1', $command->allocationId->value);
    }
}
