<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Allocation;

use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Allocation\AllocatedAmount;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Core\Allocation\AllocationPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AllocationPolicy::class)]
final class AllocationPolicyTest extends TestCase
{
    private function order(): OrderId
    {
        return OrderId::fromString('order-1');
    }

    private function key(string $line): string
    {
        return ObligationRef::forLine($this->order(), LineId::fromString($line))->key();
    }

    private function slice(string $line, string $amount): AllocatedAmount
    {
        return new AllocatedAmount(
            ObligationRef::forLine($this->order(), LineId::fromString($line)),
            Money::of($amount, 'GBP'),
        );
    }

    #[Test]
    public function anOrderWithoutLineCapsMayBeAllocatedAtOrderLevel(): void
    {
        AllocationPolicy::assertCanAllocateAtOrderLevel([]);
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function anOrderWithLineCapsRejectsOrderLevelAllocation(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('This order has a line breakdown; allocate across its lines.');

        AllocationPolicy::assertCanAllocateAtOrderLevel([$this->key('goods') => Money::of('30.00', 'GBP')]);
    }

    #[Test]
    public function aWellFormedLineSplitWithinCapsIsReturnedForRecording(): void
    {
        $match = AllocationPolicy::assertLineSplitAllowed(
            $this->order(),
            Money::of('50.00', 'GBP'),
            Money::of('50.00', 'GBP'),
            [$this->key('goods') => Money::of('30.00', 'GBP'), $this->key('service') => Money::of('20.00', 'GBP')],
            [],
            false,
            $this->slice('goods', '30.00'),
            $this->slice('service', '20.00'),
        );

        self::assertCount(2, $match->applied);
        self::assertFalse($match->hasOverpayment());
    }

    #[Test]
    public function lineCapsSummingToLessThanTheObligationTotalAreRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The line caps must sum to the obligation total.');

        // Caps sum to 40.00 against a 50.00 obligation: 10.00 of the order would
        // belong to no line and could never be funded.
        AllocationPolicy::assertLineSplitAllowed(
            $this->order(),
            Money::of('50.00', 'GBP'),
            Money::of('20.00', 'GBP'),
            [$this->key('goods') => Money::of('20.00', 'GBP'), $this->key('service') => Money::of('20.00', 'GBP')],
            [],
            false,
            $this->slice('goods', '20.00'),
        );
    }

    #[Test]
    public function lineCapsSummingToMoreThanTheObligationTotalAreRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The line caps must sum to the obligation total.');

        // Caps sum to 60.00 against a 50.00 obligation: the lines could jointly
        // absorb more than the order is actually owed.
        AllocationPolicy::assertLineSplitAllowed(
            $this->order(),
            Money::of('50.00', 'GBP'),
            Money::of('20.00', 'GBP'),
            [$this->key('goods') => Money::of('40.00', 'GBP'), $this->key('service') => Money::of('20.00', 'GBP')],
            [],
            false,
            $this->slice('goods', '20.00'),
        );
    }

    #[Test]
    public function aSplitReconcilesToTheOfferedAmountNotTheOrderTotal(): void
    {
        // A 20.00 deposit against a 50.00 order. Requiring the split to sum to the
        // order total would refuse this, making partial funding, and so every
        // second source, impossible on a line-itemised order.
        $match = AllocationPolicy::assertLineSplitAllowed(
            $this->order(),
            Money::of('50.00', 'GBP'),
            Money::of('20.00', 'GBP'),
            [$this->key('goods') => Money::of('30.00', 'GBP'), $this->key('service') => Money::of('20.00', 'GBP')],
            [],
            false,
            $this->slice('goods', '20.00'),
        );

        self::assertCount(1, $match->applied);
        self::assertFalse($match->hasOverpayment());
    }

    #[Test]
    public function aSecondSourceMayFundWhatTheFirstLeftUnderEachLinesRemainingCap(): void
    {
        // The balance after that deposit: goods has 10.00 of its 30.00 cap left,
        // service is untouched, and this second source takes exactly both.
        $match = AllocationPolicy::assertLineSplitAllowed(
            $this->order(),
            Money::of('50.00', 'GBP'),
            Money::of('30.00', 'GBP'),
            [$this->key('goods') => Money::of('30.00', 'GBP'), $this->key('service') => Money::of('20.00', 'GBP')],
            [$this->key('goods') => Money::of('20.00', 'GBP')],
            false,
            $this->slice('goods', '10.00'),
            $this->slice('service', '20.00'),
        );

        self::assertCount(2, $match->applied);
        self::assertFalse($match->hasOverpayment());
    }

    #[Test]
    public function aSplitThatDoesNotExhaustTheOfferedAmountIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The split allocations must sum exactly to the split total.');

        // 30.00 is offered but only 20.00 is distributed: the missing 10.00 would
        // otherwise be silently dropped on the floor.
        AllocationPolicy::assertLineSplitAllowed(
            $this->order(),
            Money::of('50.00', 'GBP'),
            Money::of('30.00', 'GBP'),
            [$this->key('goods') => Money::of('30.00', 'GBP'), $this->key('service') => Money::of('20.00', 'GBP')],
            [],
            false,
            $this->slice('goods', '20.00'),
        );
    }

    #[Test]
    public function anOfferInAnotherCurrencyThanTheObligationIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The allocated amount currency must match the obligation currency.');

        AllocationPolicy::assertLineSplitAllowed(
            $this->order(),
            Money::of('50.00', 'GBP'),
            Money::of('50.00', 'EUR'),
            [$this->key('goods') => Money::of('50.00', 'GBP')],
            [],
            false,
            new AllocatedAmount(
                ObligationRef::forLine($this->order(), LineId::fromString('goods')),
                Money::of('50.00', 'EUR'),
            ),
        );
    }

    #[Test]
    public function aForeignOfferIsRefusedForItsOwnCurrencyNotBlamedOnItsSlices(): void
    {
        // The slices are in the obligation's currency and the offer is not. Without the
        // up-front check the split shape would refuse first, reporting the slices as the
        // mismatch when what is wrong is the money being offered.
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The allocated amount currency must match the obligation currency.');

        AllocationPolicy::assertLineSplitAllowed(
            $this->order(),
            Money::of('50.00', 'GBP'),
            Money::of('50.00', 'EUR'),
            [$this->key('goods') => Money::of('50.00', 'GBP')],
            [],
            false,
            $this->slice('goods', '50.00'),
        );
    }

    #[Test]
    public function aSplitForAnotherOrderIsRefusedAsForeignRatherThanAsAnUnknownLine(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A split allocation must belong to this order.');

        AllocationPolicy::assertLineSplitAllowed(
            $this->order(),
            Money::of('50.00', 'GBP'),
            Money::of('50.00', 'GBP'),
            [$this->key('goods') => Money::of('50.00', 'GBP')],
            [],
            false,
            new AllocatedAmount(
                ObligationRef::forLine(OrderId::fromString('order-2'), LineId::fromString('goods')),
                Money::of('50.00', 'GBP'),
            ),
        );
    }

    #[Test]
    public function aLineSplitOnAnOrderWithoutLineCapsIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('This order has no line breakdown; allocate at order level.');

        AllocationPolicy::assertLineSplitAllowed(
            $this->order(),
            Money::of('50.00', 'GBP'),
            Money::of('50.00', 'GBP'),
            [],
            [],
            false,
            $this->slice('goods', '50.00'),
        );
    }

    #[Test]
    public function aSplitTargetingALineOutsideTheBreakdownIsRejected(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('This split targets a line that is not part of this order\'s breakdown.');

        AllocationPolicy::assertLineSplitAllowed(
            $this->order(),
            Money::of('50.00', 'GBP'),
            Money::of('50.00', 'GBP'),
            [$this->key('goods') => Money::of('50.00', 'GBP')],
            [],
            false,
            $this->slice('other', '50.00'),
        );
    }

    #[Test]
    public function aSliceBeyondItsLinesRemainingCapIsCappedAndTheShortfallSpills(): void
    {
        // Cap is 30, 20 already allocated → only 10 remains, but the slice asks for
        // 30: it lands 10 and the other 20 becomes overpayment, the same way an
        // order-level over-arrival caps at remaining() and spills the rest.
        $match = AllocationPolicy::assertLineSplitAllowed(
            $this->order(),
            Money::of('30.00', 'GBP'),
            Money::of('30.00', 'GBP'),
            [$this->key('goods') => Money::of('30.00', 'GBP')],
            [$this->key('goods') => Money::of('20.00', 'GBP')],
            false,
            $this->slice('goods', '30.00'),
        );

        self::assertCount(1, $match->applied);
        self::assertTrue($match->applied[0]->amount->isEqualTo(Money::of('10.00', 'GBP')));
        self::assertTrue($match->hasOverpayment());
        self::assertTrue($match->excess->isEqualTo(Money::of('20.00', 'GBP')));
    }

    #[Test]
    public function aSliceAgainstAFullyAllocatedLineAppliesNothingAndSpillsInFull(): void
    {
        // The line's cap is already exhausted, so nothing can land — but the
        // amount must not be dropped: it becomes the whole of the excess, not a
        // silently-ignored zero-amount slice.
        $match = AllocationPolicy::assertLineSplitAllowed(
            $this->order(),
            Money::of('30.00', 'GBP'),
            Money::of('5.00', 'GBP'),
            [$this->key('goods') => Money::of('30.00', 'GBP')],
            [$this->key('goods') => Money::of('30.00', 'GBP')],
            false,
            $this->slice('goods', '5.00'),
        );

        self::assertCount(0, $match->applied);
        self::assertTrue($match->hasOverpayment());
        self::assertTrue($match->excess->isEqualTo(Money::of('5.00', 'GBP')));
    }

    #[Test]
    public function excessAcrossSeveralOverrunSlicesInOneCallIsSummed(): void
    {
        // Goods has 10.00 left of its 30.00 cap and service has 5.00 left of its
        // 20.00 cap; both slices overrun, and the two shortfalls (20.00 + 10.00)
        // fold into a single overpayment fact for the call.
        $match = AllocationPolicy::assertLineSplitAllowed(
            $this->order(),
            Money::of('50.00', 'GBP'),
            Money::of('60.00', 'GBP'),
            [$this->key('goods') => Money::of('30.00', 'GBP'), $this->key('service') => Money::of('20.00', 'GBP')],
            [$this->key('goods') => Money::of('20.00', 'GBP'), $this->key('service') => Money::of('15.00', 'GBP')],
            false,
            $this->slice('goods', '30.00'),
            $this->slice('service', '30.00'),
        );

        self::assertCount(2, $match->applied);
        self::assertTrue($match->applied[0]->amount->isEqualTo(Money::of('10.00', 'GBP')));
        self::assertTrue($match->applied[1]->amount->isEqualTo(Money::of('5.00', 'GBP')));
        // 20.00 short on goods (30 offered, 10 remaining) plus 25.00 short on
        // service (30 offered, 5 remaining).
        self::assertTrue($match->excess->isEqualTo(Money::of('45.00', 'GBP')));
    }

    #[Test]
    public function aClosedAllocationSpillsEverySliceAsExcess(): void
    {
        $match = AllocationPolicy::assertLineSplitAllowed(
            $this->order(),
            Money::of('100.00', 'GBP'),
            Money::of('50.00', 'GBP'),
            [$this->key('goods') => Money::of('60.00', 'GBP'), $this->key('service') => Money::of('40.00', 'GBP')],
            [],
            true,
            $this->slice('goods', '30.00'),
            $this->slice('service', '20.00'),
        );

        self::assertSame([], $match->applied);
        self::assertTrue($match->excess->isEqualTo(Money::of('50.00', 'GBP')));
    }

    #[Test]
    public function aWaiverWithinWhatIsOwedIsAllowed(): void
    {
        AllocationPolicy::assertWaivable(Money::of('200.00', 'GBP'), Money::of('200.00', 'GBP'));
        AllocationPolicy::assertWaivable(Money::of('200.00', 'GBP'), Money::of('0.01', 'GBP'));
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function aWaiverLargerThanWhatIsOwedIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('only GBP 200.00 is owed');

        AllocationPolicy::assertWaivable(Money::of('200.00', 'GBP'), Money::of('200.01', 'GBP'));
    }

    #[Test]
    public function aWaiverInAnotherCurrencyIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A waiver must be in GBP, the currency the order owes.');

        AllocationPolicy::assertWaivable(Money::of('200.00', 'GBP'), Money::of('50.00', 'USD'));
    }

    #[Test]
    public function aWaiverOfNothingIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A waiver must be more than zero.');

        AllocationPolicy::assertWaivable(Money::of('200.00', 'GBP'), Money::of('0.00', 'GBP'));
    }

    #[Test]
    public function aWaiverNeverRecordedIsNew(): void
    {
        self::assertFalse(AllocationPolicy::isWaiverReplay(
            FundingSourceRef::waiver('WVR-1'),
            null,
            Money::of('0.00', 'GBP'),
            Money::of('150.00', 'GBP'),
        ));
    }

    #[Test]
    public function aWaiverRecordedForTheSameAmountIsAReplay(): void
    {
        self::assertTrue(AllocationPolicy::isWaiverReplay(
            FundingSourceRef::waiver('WVR-1'),
            Money::of('150.00', 'GBP'),
            Money::of('150.00', 'GBP'),
            Money::of('150.00', 'GBP'),
        ));
    }

    #[Test]
    public function aWaiverRecordedForAnotherAmountIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('waiver WVR-1 was already recorded for GBP 150.00');

        AllocationPolicy::isWaiverReplay(
            FundingSourceRef::waiver('WVR-1'),
            Money::of('150.00', 'GBP'),
            Money::of('150.00', 'GBP'),
            Money::of('50.00', 'GBP'),
        );
    }

    #[Test]
    public function aWaiverRecordedAndSinceReversedIsRefusedEvenForTheSameAmount(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('waiver WVR-1 was already recorded for GBP 150.00');

        AllocationPolicy::isWaiverReplay(
            FundingSourceRef::waiver('WVR-1'),
            Money::of('150.00', 'GBP'),
            Money::of('0.00', 'GBP'),
            Money::of('150.00', 'GBP'),
        );
    }

    #[Test]
    public function aWaiverRecordedInAnotherCurrencyIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('waiver WVR-1 was already recorded for GBP 150.00');

        AllocationPolicy::isWaiverReplay(
            FundingSourceRef::waiver('WVR-1'),
            Money::of('150.00', 'GBP'),
            Money::of('150.00', 'GBP'),
            Money::of('150.00', 'USD'),
        );
    }

    #[Test]
    public function aWaiverCannotBeSplitAcrossLines(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A waiver closes the order as a whole; allocate it without lines.');

        AllocationPolicy::assertCanAllocateAcrossLines(FundingSourceRef::waiver('WVR-1'));
    }

    #[Test]
    public function anyOtherSourceMayBeSplitAcrossLines(): void
    {
        AllocationPolicy::assertCanAllocateAcrossLines(FundingSourceRef::capturedPayment('pay-1'));
        AllocationPolicy::assertCanAllocateAcrossLines(FundingSourceRef::lenderAdvance('adv-1'));
        $this->expectNotToPerformAssertions();
    }
}
