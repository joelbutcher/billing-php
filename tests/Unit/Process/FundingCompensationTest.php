<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Process;

use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Process\ObligationTarget;
use JoelButcher\Billing\Core\Process\FundingCompensation;
use JoelButcher\Billing\Core\Process\FundingPlanKind;
use JoelButcher\Billing\Core\Process\ObligationTargets;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Vec;

#[CoversClass(FundingCompensation::class)]
#[CoversClass(ObligationTargets::class)]
#[CoversClass(FundingPlanKind::class)]
final class FundingCompensationTest extends TestCase
{
    private static function advance(): FundingSourceRef
    {
        return FundingSourceRef::lenderAdvance('advance-1');
    }

    private static function target(string $order, string $allocated): ObligationTarget
    {
        return new ObligationTarget(
            AllocationId::fromString("alloc-{$order}"),
            OrderId::fromString($order),
            Money::of($allocated, 'GBP'),
        );
    }

    #[Test]
    public function aFullClawbackReversesEverythingTheAdvanceAllocated(): void
    {
        $commands = FundingCompensation::plan(
            self::advance(),
            Money::of('120.00', 'GBP'),
            self::target('order-1', '120.00'),
        );

        self::assertCount(1, $commands);
        self::assertSame('alloc-order-1', $commands[0]->allocationId->value);
        self::assertTrue($commands[0]->source->equals(self::advance()));
        self::assertTrue($commands[0]->amount->isEqualTo(Money::of('120.00', 'GBP')));
        self::assertTrue($commands[0]->obligation->equals(ObligationRef::forOrder(OrderId::fromString('order-1'))));
    }

    #[Test]
    public function aReversalTargetsTheOrderObligationNotALine(): void
    {
        $commands = FundingCompensation::plan(
            self::advance(),
            Money::of('50.00', 'GBP'),
            self::target('order-1', '120.00'),
        );

        self::assertFalse($commands[0]->obligation->isLineLevel());
    }

    #[Test]
    public function aPartialClawbackUnwindsTheEarliestObligationsFirst(): void
    {
        $commands = FundingCompensation::plan(
            self::advance(),
            Money::of('150.00', 'GBP'),
            self::target('order-1', '120.00'),
            self::target('order-2', '80.00'),
        );

        self::assertCount(2, $commands);
        self::assertSame(
            ['alloc-order-1', 'alloc-order-2'],
            Vec\map($commands, static fn($command): string => $command->allocationId->value),
        );
        self::assertSame(
            ['120.00', '30.00'],
            Vec\map($commands, static fn($command): string => (string) $command->amount->getAmount()),
        );
    }

    #[Test]
    public function anObligationTheSourceNeverFundedIsSkipped(): void
    {
        $commands = FundingCompensation::plan(
            self::advance(),
            Money::of('80.00', 'GBP'),
            self::target('order-1', '0.00'),
            self::target('order-2', '80.00'),
        );

        self::assertCount(1, $commands);
        self::assertSame('alloc-order-2', $commands[0]->allocationId->value);
        self::assertTrue($commands[0]->amount->isEqualTo(Money::of('80.00', 'GBP')));
    }

    #[Test]
    public function aClawbackSmallerThanTheFirstObligationStopsThere(): void
    {
        $commands = FundingCompensation::plan(
            self::advance(),
            Money::of('20.00', 'GBP'),
            self::target('order-1', '120.00'),
            self::target('order-2', '80.00'),
        );

        self::assertCount(1, $commands);
        self::assertTrue($commands[0]->amount->isEqualTo(Money::of('20.00', 'GBP')));
    }

    #[Test]
    public function aClawbackCannotExceedWhatTheSourceAllocated(): void
    {
        // The compensation boundary. Unlike a distribution, a reversal may not
        // overflow onto the last obligation: Allocation bounds a reversal by that
        // source's own net, so an over-large command is one the saga knows would
        // be rejected — it must not be emitted at all.
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'A funding compensation cannot exceed the GBP 200.00 the funding source allocated.',
        );

        FundingCompensation::plan(
            self::advance(),
            Money::of('200.01', 'GBP'),
            self::target('order-1', '120.00'),
            self::target('order-2', '80.00'),
        );
    }

    #[Test]
    public function aClawbackExactlyEqualToTheAllocatedTotalIsAdmissible(): void
    {
        $commands = FundingCompensation::plan(
            self::advance(),
            Money::of('200.00', 'GBP'),
            self::target('order-1', '120.00'),
            self::target('order-2', '80.00'),
        );

        self::assertCount(2, $commands);
        self::assertSame(
            ['120.00', '80.00'],
            Vec\map($commands, static fn($command): string => (string) $command->amount->getAmount()),
        );
    }

    #[Test]
    public function nothingCanBeReversedWhenTheSourceAllocatedNothing(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'A funding compensation cannot exceed the GBP 0.00 the funding source allocated.',
        );

        FundingCompensation::plan(self::advance(), Money::of('10.00', 'GBP'), self::target('order-1', '0.00'));
    }

    #[Test]
    public function aCompensationMustHaveSomewhereToGo(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A funding compensation must name at least one obligation target.');

        FundingCompensation::plan(self::advance(), Money::of('100.00', 'GBP'));
    }

    #[Test]
    public function aZeroCompensationIsNotACompensation(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A compensated funding amount must be strictly positive.');

        FundingCompensation::plan(self::advance(), Money::of('0.00', 'GBP'), self::target('order-1', '120.00'));
    }

    #[Test]
    public function aNegativeCompensationIsNotACompensation(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A compensated funding amount must be strictly positive.');

        FundingCompensation::plan(self::advance(), Money::of('-1.00', 'GBP'), self::target('order-1', '120.00'));
    }

    #[Test]
    public function everyTargetMustShareTheCompensationCurrency(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An obligation target currency must match the compensated funding currency.');

        FundingCompensation::plan(
            self::advance(),
            Money::of('100.00', 'GBP'),
            new ObligationTarget(
                AllocationId::fromString('alloc-order-1'),
                OrderId::fromString('order-1'),
                Money::of('120.00', 'EUR'),
            ),
        );
    }

    #[Test]
    public function theSameOrderCannotBeCompensatedTwice(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A funding compensation cannot target the same obligation twice.');

        FundingCompensation::plan(
            self::advance(),
            Money::of('100.00', 'GBP'),
            self::target('order-1', '60.00'),
            self::target('order-1', '60.00'),
        );
    }
}
