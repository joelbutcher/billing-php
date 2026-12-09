<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Allocation;

use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Allocation\FundingCapacity;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Core\Allocation\AllocationGuards;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AllocationGuards::class)]
final class AllocationGuardsTest extends TestCase
{
    #[Test]
    public function assertPositiveObligationPassesForAStrictlyPositiveTotal(): void
    {
        AllocationGuards::assertPositiveObligation(Money::of('0.01', 'GBP'));
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    #[DataProvider('nonPositiveTotals')]
    public function assertPositiveObligationThrowsForZeroOrNegative(string $total): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An obligation total must be strictly positive.');

        AllocationGuards::assertPositiveObligation(Money::of($total, 'GBP'));
    }

    /** @return iterable<string, array{string}> */
    public static function nonPositiveTotals(): iterable
    {
        yield 'zero' => ['0.00'];
        yield 'negative' => ['-0.01'];
    }

    #[Test]
    public function assertBelongsToOrderPassesWhenTheOrdersMatch(): void
    {
        AllocationGuards::assertBelongsToOrder(OrderId::fromString('order-1'), OrderId::fromString('order-1'));
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function assertBelongsToOrderThrowsWhenTheOrdersDiffer(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A split allocation must belong to this order.');

        AllocationGuards::assertBelongsToOrder(OrderId::fromString('order-2'), OrderId::fromString('order-1'));
    }

    #[Test]
    public function anOfferWithinItsSourcesCapacityPasses(): void
    {
        AllocationGuards::assertWithinFundingCapacity(
            FundingSourceRef::capturedPayment('pay-1'),
            Money::of('20.00', 'GBP'),
            new FundingCapacity(Money::of('50.00', 'GBP'), Money::of('30.00', 'GBP')),
        );
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function anOfferPastItsSourcesCapacityIsRefusedNamingTheSource(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'Cannot allocate 20.01 GBP from funding source captured_payment:pay-1: only 20.00 GBP of it is unallocated.',
        );

        AllocationGuards::assertWithinFundingCapacity(
            FundingSourceRef::capturedPayment('pay-1'),
            Money::of('20.01', 'GBP'),
            new FundingCapacity(Money::of('50.00', 'GBP'), Money::of('30.00', 'GBP')),
        );
    }
}
