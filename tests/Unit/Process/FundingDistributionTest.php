<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Process;

use Brick\Money\Money;
use DomainException;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceKind;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Process\ObligationTarget;
use JoelButcher\Billing\Core\Process\FundingDistribution;
use JoelButcher\Billing\Core\Process\FundingPlanKind;
use JoelButcher\Billing\Core\Process\ObligationTargets;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Vec;

#[CoversClass(FundingDistribution::class)]
#[CoversClass(ObligationTargets::class)]
#[CoversClass(FundingPlanKind::class)]
#[CoversClass(ObligationTarget::class)]
final class FundingDistributionTest extends TestCase
{
    private static function advance(): FundingSourceRef
    {
        return FundingSourceRef::lenderAdvance('advance-1');
    }

    private static function target(string $order, string $amount): ObligationTarget
    {
        return new ObligationTarget(
            AllocationId::fromString("alloc-{$order}"),
            OrderId::fromString($order),
            Money::of($amount, 'GBP'),
        );
    }

    #[Test]
    public function aTargetCarriesItsAllocationOrderAndMoneyBound(): void
    {
        $target = self::target('order-1', '120.00');

        self::assertSame('alloc-order-1', $target->allocation->value);
        self::assertSame('order-1', $target->order->value);
        self::assertTrue($target->amount->isEqualTo(Money::of('120.00', 'GBP')));
    }

    #[Test]
    public function aTargetsMoneyBoundCannotBeNegative(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An obligation target amount cannot be negative.');

        new ObligationTarget(
            AllocationId::fromString('alloc-1'),
            OrderId::fromString('order-1'),
            Money::of('-1.00', 'GBP'),
        );
    }

    #[Test]
    public function aZeroMoneyBoundIsAValidTarget(): void
    {
        self::assertTrue(self::target('order-1', '0.00')->amount->isZero());
    }

    #[Test]
    public function aSingleOrderReceivesTheWholeAdvanceSoAllocationOwnsTheCap(): void
    {
        $commands = FundingDistribution::plan(
            self::advance(),
            Money::of('500.00', 'GBP'),
            self::target('order-1', '120.00'),
        );

        self::assertCount(1, $commands);
        self::assertSame('alloc-order-1', $commands[0]->allocationId->value);
        self::assertTrue($commands[0]->source->equals(self::advance()));
        self::assertSame(FundingSourceKind::LenderAdvance, $commands[0]->source->kind);
        self::assertTrue($commands[0]->offered->isEqualTo(Money::of('500.00', 'GBP')));
    }

    #[Test]
    public function severalOrdersAreFilledInOrderAndTheLastOneAbsorbsTheRest(): void
    {
        $commands = FundingDistribution::plan(
            self::advance(),
            Money::of('300.00', 'GBP'),
            self::target('order-1', '120.00'),
            self::target('order-2', '50.00'),
            self::target('order-3', '80.00'),
        );

        self::assertCount(3, $commands);
        self::assertSame(
            ['alloc-order-1', 'alloc-order-2', 'alloc-order-3'],
            Vec\map($commands, static fn($command): string => $command->allocationId->value),
        );
        self::assertSame(
            ['120.00', '50.00', '130.00'],
            Vec\map($commands, static fn($command): string => (string) $command->offered->getAmount()),
        );
        // Each offer is bounded by what the plan has not yet handed to an earlier target.
        self::assertSame(
            ['300.00/0.00', '300.00/120.00', '300.00/170.00'],
            Vec\map(
                $commands,
                static fn($command): string => "{$command->capacity->funded->getAmount()}/{$command
                    ->capacity
                    ->alreadyAllocated
                    ->getAmount()}",
            ),
        );
    }

    #[Test]
    public function anAdvanceThatRunsOutMidwayStopsRatherThanOfferingNothing(): void
    {
        $commands = FundingDistribution::plan(
            self::advance(),
            Money::of('120.00', 'GBP'),
            self::target('order-1', '120.00'),
            self::target('order-2', '50.00'),
        );

        self::assertCount(1, $commands);
        self::assertSame('alloc-order-1', $commands[0]->allocationId->value);
        self::assertTrue($commands[0]->offered->isEqualTo(Money::of('120.00', 'GBP')));
    }

    #[Test]
    public function anAdvanceShorterThanTheFirstOrderIsOfferedInFullToIt(): void
    {
        $commands = FundingDistribution::plan(
            self::advance(),
            Money::of('30.00', 'GBP'),
            self::target('order-1', '120.00'),
            self::target('order-2', '50.00'),
        );

        self::assertCount(1, $commands);
        self::assertTrue($commands[0]->offered->isEqualTo(Money::of('30.00', 'GBP')));
    }

    #[Test]
    public function anAlreadySettledOrderIsSkippedWithoutConsumingTheAdvance(): void
    {
        $commands = FundingDistribution::plan(
            self::advance(),
            Money::of('200.00', 'GBP'),
            self::target('order-1', '0.00'),
            self::target('order-2', '80.00'),
        );

        self::assertCount(1, $commands);
        self::assertSame('alloc-order-2', $commands[0]->allocationId->value);
        self::assertTrue($commands[0]->offered->isEqualTo(Money::of('200.00', 'GBP')));
    }

    #[Test]
    public function aFinalTargetIsNeverSkippedForBeingSettledBecauseAllocationOwnsTheCap(): void
    {
        $commands = FundingDistribution::plan(
            self::advance(),
            Money::of('200.00', 'GBP'),
            self::target('order-1', '0.00'),
        );

        self::assertCount(1, $commands);
        self::assertTrue($commands[0]->offered->isEqualTo(Money::of('200.00', 'GBP')));
    }

    #[Test]
    public function anAdvanceMustHaveSomewhereToGo(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A funding distribution must name at least one obligation target.');

        FundingDistribution::plan(self::advance(), Money::of('100.00', 'GBP'));
    }

    #[Test]
    public function aZeroAdvanceIsNotADistribution(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A distributed funding amount must be strictly positive.');

        FundingDistribution::plan(self::advance(), Money::of('0.00', 'GBP'), self::target('order-1', '120.00'));
    }

    #[Test]
    public function aNegativeAdvanceIsNotADistribution(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A distributed funding amount must be strictly positive.');

        FundingDistribution::plan(self::advance(), Money::of('-1.00', 'GBP'), self::target('order-1', '120.00'));
    }

    #[Test]
    public function everyTargetMustShareTheFundingCurrency(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An obligation target currency must match the distributed funding currency.');

        FundingDistribution::plan(
            self::advance(),
            Money::of('100.00', 'GBP'),
            self::target('order-1', '120.00'),
            new ObligationTarget(
                AllocationId::fromString('alloc-order-2'),
                OrderId::fromString('order-2'),
                Money::of('50.00', 'EUR'),
            ),
        );
    }

    #[Test]
    public function theSameOrderCannotBeTargetedTwice(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A funding distribution cannot target the same obligation twice.');

        FundingDistribution::plan(
            self::advance(),
            Money::of('100.00', 'GBP'),
            self::target('order-1', '60.00'),
            self::target('order-1', '60.00'),
        );
    }
}
