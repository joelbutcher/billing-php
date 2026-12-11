<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Allocation;

use Brick\Money\Money;
use DomainException;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use JoelButcher\Billing\Contracts\Allocation\AllocatedAmount;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingCapacity;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Core\Allocation\Event\AllocationClosed;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOpened;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOverpaymentDetected;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use JoelButcher\Billing\Core\Allocation\Event\AllocationReversed;
use JoelButcher\Billing\Infra\Allocation\Allocation;
use JoelButcher\Billing\Testing\Scenario\AggregateScenario;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class AllocationTest extends TestCase
{
    private const string PAY = 'pay-1';

    /**
     * A reversal is bounded by what the named source itself allocated to the named
     * obligation, so all three reversal refusals answer with this one message.
     */
    private const string OVER_REVERSAL = 'Cannot reverse more than the amount currently allocated to the obligation.';

    /** An under-summing and an over-summing split are the same violation of atomicity. */
    private const string SPLIT_SUM = 'The split allocations must sum exactly to the split total.';

    /** Raised for a seeded cap and for an allocated slice alike. */
    private const string FOREIGN_ORDER = 'must belong to this order';

    /**
     * `open()` seeds the obligation by recording `AllocationOpened`, so — unlike a
     * balance — an allocation never exists on an empty stream. Every scenario
     * replays that fact first.
     *
     * @return AggregateScenario<Allocation>
     */
    private static function scenario(string $id = 'alloc-1'): AggregateScenario
    {
        return AggregateScenario::for(Allocation::class, AllocationId::fromString($id));
    }

    private static function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    /** The offer is the whole of its source, so the source never bounds it. */
    private static function whole(Money $offered): FundingCapacity
    {
        return FundingCapacity::exactly($offered);
    }

    private static function capacity(string $funded, string $alreadyAllocated): FundingCapacity
    {
        return new FundingCapacity(self::gbp($funded), self::gbp($alreadyAllocated));
    }

    private static function source(string $reference = self::PAY): FundingSourceRef
    {
        return FundingSourceRef::capturedPayment($reference);
    }

    private static function line(string $line, string $amount, string $order = 'order-1'): AllocatedAmount
    {
        return new AllocatedAmount(self::lineObl($line, $order), self::gbp($amount));
    }

    private static function orderObl(string $order = 'order-1'): ObligationRef
    {
        return ObligationRef::forOrder(OrderId::fromString($order));
    }

    private static function lineObl(string $line, string $order = 'order-1'): ObligationRef
    {
        return ObligationRef::forLine(OrderId::fromString($order), LineId::fromString($line));
    }

    private static function goodsLine(): LineId
    {
        return LineId::fromString('goods');
    }

    private static function serviceLine(): LineId
    {
        return LineId::fromString('service');
    }

    // --- Prior facts, for replay ------------------------------------------

    /**
     * An order-level obligation: no line breakdown, so funding is allocated with
     * `allocate()` rather than across lines.
     */
    private static function opened(string $total, string $order = 'order-1'): AllocationOpened
    {
        return new AllocationOpened(OrderId::fromString($order), self::gbp($total), []);
    }

    /**
     * The recurring line breakdown: a 50.00 obligation split 30.00 goods / 20.00
     * service. Seeded as a fact rather than through `open()`, so the caps arrive by
     * replay exactly as they would from a stored stream.
     */
    private static function openedWithBreakdown(): AllocationOpened
    {
        return new AllocationOpened(OrderId::fromString('order-1'), self::gbp('50.00'), [
            self::line('goods', '30.00'),
            self::line('service', '20.00'),
        ]);
    }

    private static function recorded(
        string $amount,
        ?ObligationRef $obligation = null,
        ?FundingSourceRef $source = null,
    ): AllocationRecorded {
        return new AllocationRecorded($source ?? self::source(), self::gbp($amount), $obligation ?? self::orderObl());
    }

    private static function reversed(
        string $amount,
        ?ObligationRef $obligation = null,
        ?FundingSourceRef $source = null,
    ): AllocationReversed {
        return new AllocationReversed($source ?? self::source(), self::gbp($amount), $obligation ?? self::orderObl());
    }

    private static function overpaid(string $excess, ?FundingSourceRef $source = null): AllocationOverpaymentDetected
    {
        return new AllocationOverpaymentDetected($source ?? self::source(), self::gbp($excess));
    }

    // --- Assertions -------------------------------------------------------
    //
    // Compared with `isEqualTo()` rather than by value object identity, so an amount
    // is judged on its value and not on the scale the arithmetic left behind.

    private static function assertTotalAllocated(Allocation $allocation, Money $expected): void
    {
        self::assertTrue(
            $expected->isEqualTo($allocation->totalAllocated()),
            "Expected a total allocated of {$expected}.",
        );
    }

    private static function assertRemaining(Allocation $allocation, Money $expected): void
    {
        self::assertTrue($expected->isEqualTo($allocation->remaining()), "Expected a remaining of {$expected}.");
    }

    private static function assertOverpayment(Allocation $allocation, Money $expected): void
    {
        self::assertTrue(
            $expected->isEqualTo($allocation->overpaymentExcess()),
            "Expected an overpayment excess of {$expected}.",
        );
    }

    private static function assertAllocatedToLine(Allocation $allocation, LineId $line, Money $expected): void
    {
        self::assertTrue(
            $expected->isEqualTo($allocation->allocatedToLine($line)),
            "Expected {$expected} allocated to line {$line->value}.",
        );
    }

    // --- Direct-style helpers ---------------------------------------------
    //
    // `open()` is a creating command: it has no prior stream and yields no root to
    // hand to a scenario, so the tests that pin its refusals stay direct.

    private static function open(string $total, string $id = 'alloc-1', string $order = 'order-1'): Allocation
    {
        return Allocation::open(AllocationId::fromString($id), OrderId::fromString($order), self::gbp($total));
    }

    private static function openWithLines(string $total, AllocatedAmount ...$caps): Allocation
    {
        return Allocation::open(
            AllocationId::fromString('alloc-1'),
            OrderId::fromString('order-1'),
            self::gbp($total),
            ...$caps,
        );
    }

    /**
     * @return EventSourcedAggregateRootRepository<Allocation>
     */
    private static function repository(): EventSourcedAggregateRootRepository
    {
        return new EventSourcedAggregateRootRepository(Allocation::class, new InMemoryMessageRepository());
    }

    // --- Staged acceptance scenarios --------------------------------------

    #[Test]
    public function aCapturedPaymentFullyAllocatesToOneOrder(): void
    {
        self::scenario()
            ->given(self::opened('42.00'))
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::source(),
                self::gbp('42.00'),
                self::whole(self::gbp('42.00')),
            ))
            // Exactly one fact: fully funded, so nothing spilled.
            ->then(self::recorded('42.00'))
            ->andState(static fn(Allocation $allocation) => self::assertTotalAllocated(
                $allocation,
                self::gbp('42.00'),
            ));
    }

    #[Test]
    public function aPartialPaymentAllocatesOnlyWhatItFundsAndLeavesTheRemainder(): void
    {
        self::scenario()
            ->given(self::opened('100.00'))
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::source(),
                self::gbp('40.00'),
                self::whole(self::gbp('40.00')),
            ))
            // No overpayment fact — an under-funded obligation is not an overpayment.
            ->then(self::recorded('40.00'))
            ->andState(static function (Allocation $allocation): void {
                self::assertTotalAllocated($allocation, self::gbp('40.00'));
                self::assertRemaining($allocation, self::gbp('60.00'));
            });
    }

    #[Test]
    public function onePaymentSplitsAcrossTwoOrdersAsTwoIndependentAggregates(): void
    {
        // Two aggregates, so two scenarios: one funding source allocating to each in
        // turn. Neither can see the other; the capacity passed in is what bounds the
        // source across both.
        self::scenario('alloc-A')
            ->given(self::opened('30.00', 'A'))
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::source(),
                self::gbp('30.00'),
                self::whole(self::gbp('30.00')),
            ))
            ->then(self::recorded('30.00', self::orderObl('A')))
            ->andState(static fn(Allocation $allocation) => self::assertTotalAllocated(
                $allocation,
                self::gbp('30.00'),
            ));

        self::scenario('alloc-B')
            ->given(self::opened('20.00', 'B'))
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::source(),
                self::gbp('20.00'),
                self::capacity('50.00', '30.00'),
            ))
            ->then(self::recorded('20.00', self::orderObl('B')))
            ->andState(static fn(Allocation $allocation) => self::assertTotalAllocated(
                $allocation,
                self::gbp('20.00'),
            ));
    }

    #[Test]
    public function anOfferPastItsSourcesCapacityIsRefusedRecordingNothing(): void
    {
        // The same 50.00 payment already paid 30.00 to another order: offering 30.00
        // more here would take it to 60.00.
        self::scenario()
            ->given(self::opened('60.00'))
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::source(),
                self::gbp('30.00'),
                self::capacity('50.00', '30.00'),
            ))
            ->thenFailsWith(
                DomainException::class,
                'Cannot allocate 30.00 GBP from funding source captured_payment:pay-1: only 20.00 GBP of it is unallocated.',
            )
            ->andState(static fn(Allocation $allocation) => self::assertTotalAllocated($allocation, self::gbp('0.00')));
    }

    #[Test]
    public function anOfferInAnotherCurrencyThanItsCapacityIsRefused(): void
    {
        self::scenario()
            ->given(self::opened('60.00'))
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::source(),
                self::gbp('10.00'),
                FundingCapacity::exactly(Money::of('50.00', 'EUR')),
            ))
            ->thenFailsWith(DomainException::class, 'only 50.00 EUR of it is unallocated');
    }

    #[Test]
    public function aSplitPastItsSourcesCapacityIsRefusedWhole(): void
    {
        // Each slice fits on its own; together they take the source past its 20.00.
        self::scenario()
            ->given(self::openedWithBreakdown())
            ->when(static fn(Allocation $allocation) => $allocation->allocateAcrossLines(
                self::source(),
                self::gbp('25.00'),
                self::capacity('50.00', '30.00'),
                self::line('goods', '15.00'),
                self::line('service', '10.00'),
            ))
            ->thenFailsWith(DomainException::class, 'only 20.00 GBP of it is unallocated')
            ->andState(static fn(Allocation $allocation) => self::assertTotalAllocated($allocation, self::gbp('0.00')));
    }

    #[Test]
    public function aSplitUsingExactlyWhatIsLeftOfItsSourceIsAllocated(): void
    {
        self::scenario()
            ->given(self::openedWithBreakdown())
            ->when(static fn(Allocation $allocation) => $allocation->allocateAcrossLines(
                self::source(),
                self::gbp('20.00'),
                self::capacity('50.00', '30.00'),
                self::line('goods', '10.00'),
                self::line('service', '10.00'),
            ))
            ->then(self::recorded('10.00', self::lineObl('goods')), self::recorded('10.00', self::lineObl('service')));
    }

    #[Test]
    public function aShapeErrorKeepsItsOwnRefusalWhateverTheCapacity(): void
    {
        // A zero offer is refused for being zero, not for the capacity it never reached.
        self::scenario()
            ->given(self::opened('60.00'))
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::source(),
                self::gbp('0.00'),
                self::capacity('50.00', '50.00'),
            ))
            ->thenFailsWith(DomainException::class, 'An allocated amount must be strictly positive.');
    }

    #[Test]
    public function overpaymentAllocatesUpToTheObligationAndDetectsTheExactExcess(): void
    {
        self::scenario()
            ->given(self::opened('42.00'))
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::source(),
                self::gbp('50.00'),
                self::whole(self::gbp('50.00')),
            ))
            // Capped at the obligation, and the excess spilled exactly — in that order.
            ->then(self::recorded('42.00'), self::overpaid('8.00'))
            ->andState(static function (Allocation $allocation): void {
                self::assertTotalAllocated($allocation, self::gbp('42.00'));
                self::assertOverpayment($allocation, self::gbp('8.00'));
            });
    }

    #[Test]
    public function aRefundReversesItsAllocationLeavingTheOrderWithNothingAllocated(): void
    {
        self::scenario()
            ->given(self::opened('42.00'), self::recorded('42.00'))
            ->when(static fn(Allocation $allocation) => $allocation->reverse(
                self::source(),
                self::orderObl(),
                self::gbp('42.00'),
            ))
            ->then(self::reversed('42.00'))
            ->andState(static fn(Allocation $allocation) => self::assertTotalAllocated($allocation, self::gbp('0.00')));
    }

    #[Test]
    public function reversingALineLevelAllocationReducesBothTheTotalAndThatLine(): void
    {
        self::scenario()
            ->given(
                self::openedWithBreakdown(),
                self::recorded('30.00', self::lineObl('goods')),
                self::recorded('20.00', self::lineObl('service')),
            )
            ->when(static fn(Allocation $allocation) => $allocation->reverse(
                self::source(),
                self::lineObl('goods'),
                self::gbp('30.00'),
            ))
            ->then(self::reversed('30.00', self::lineObl('goods')))
            ->andState(static function (Allocation $allocation): void {
                self::assertTotalAllocated($allocation, self::gbp('20.00'));
                self::assertAllocatedToLine($allocation, self::goodsLine(), self::gbp('0.00'));
                // The untouched line keeps its allocation — a reversal is obligation-scoped.
                self::assertAllocatedToLine($allocation, self::serviceLine(), self::gbp('20.00'));
            });
    }

    #[Test]
    public function lineLevelAllocationSplitsValueAcrossOrderLines(): void
    {
        self::scenario()
            ->given(self::openedWithBreakdown())
            ->when(static fn(Allocation $allocation) => $allocation->allocateAcrossLines(
                self::source(),
                self::gbp('50.00'),
                self::whole(self::gbp('50.00')),
                self::line('goods', '30.00'),
                self::line('service', '20.00'),
            ))
            // One fact per line, in the order the slices were offered.
            ->then(self::recorded('30.00', self::lineObl('goods')), self::recorded('20.00', self::lineObl('service')))
            ->andState(static function (Allocation $allocation): void {
                self::assertAllocatedToLine($allocation, self::goodsLine(), self::gbp('30.00'));
                self::assertAllocatedToLine($allocation, self::serviceLine(), self::gbp('20.00'));
                self::assertTotalAllocated($allocation, self::gbp('50.00'));
            });
    }

    // --- Funding a line-itemised order over several offers ----------------
    //
    // A split reconciles to what the source is offering, not to the order total, so
    // a line-itemised order funds the same way an order-level one does: partially,
    // and from as many sources as it takes.

    #[Test]
    public function aPartialLineSplitLeavesTheRestOfTheOrderFundable(): void
    {
        // A 20.00 deposit against a 50.00 order. Reconciling the split to the order
        // total would refuse this outright.
        self::scenario()
            ->given(self::openedWithBreakdown())
            ->when(static fn(Allocation $allocation) => $allocation->allocateAcrossLines(
                self::source(),
                self::gbp('20.00'),
                self::whole(self::gbp('20.00')),
                self::line('goods', '20.00'),
            ))
            ->then(self::recorded('20.00', self::lineObl('goods')))
            ->andState(static function (Allocation $allocation): void {
                self::assertTotalAllocated($allocation, self::gbp('20.00'));
                self::assertRemaining($allocation, self::gbp('30.00'));
                self::assertAllocatedToLine($allocation, self::goodsLine(), self::gbp('20.00'));
                self::assertAllocatedToLine($allocation, self::serviceLine(), self::gbp('0.00'));
            });
    }

    #[Test]
    public function aSecondSourceFundsTheBalanceAcrossTheRemainingLineCaps(): void
    {
        // Split tender: the card took 20.00 of goods, the voucher takes what is
        // left of goods and the whole of service.
        self::scenario()
            ->given(self::openedWithBreakdown(), self::recorded('20.00', self::lineObl('goods')))
            ->when(static fn(Allocation $allocation) => $allocation->allocateAcrossLines(
                self::source('pay-2'),
                self::gbp('30.00'),
                self::whole(self::gbp('30.00')),
                self::line('goods', '10.00'),
                self::line('service', '20.00'),
            ))
            ->then(
                self::recorded('10.00', self::lineObl('goods'), self::source('pay-2')),
                self::recorded('20.00', self::lineObl('service'), self::source('pay-2')),
            )
            ->andState(static function (Allocation $allocation): void {
                self::assertTotalAllocated($allocation, self::gbp('50.00'));
                self::assertRemaining($allocation, self::gbp('0.00'));
                self::assertAllocatedToLine($allocation, self::goodsLine(), self::gbp('30.00'));
                self::assertAllocatedToLine($allocation, self::serviceLine(), self::gbp('20.00'));
            });
    }

    #[Test]
    public function aSecondSourcePastALinesRemainingCapIsCappedAndTheShortfallSpills(): void
    {
        // Goods has 10.00 of its 30.00 cap left, so a second source offering
        // 20.00 to it lands 10.00 and the other 10.00 spills as overpayment — the
        // same cap-and-spill an order-level over-arrival gets, applied per line.
        self::scenario()
            ->given(self::openedWithBreakdown(), self::recorded('20.00', self::lineObl('goods')))
            ->when(static fn(Allocation $allocation) => $allocation->allocateAcrossLines(
                self::source('pay-2'),
                self::gbp('20.00'),
                self::whole(self::gbp('20.00')),
                self::line('goods', '20.00'),
            ))
            ->then(
                self::recorded('10.00', self::lineObl('goods'), self::source('pay-2')),
                self::overpaid('10.00', self::source('pay-2')),
            )
            ->andState(static function (Allocation $allocation): void {
                self::assertTotalAllocated($allocation, self::gbp('30.00'));
                self::assertAllocatedToLine($allocation, self::goodsLine(), self::gbp('30.00'));
                self::assertOverpayment($allocation, self::gbp('10.00'));
            });
    }

    #[Test]
    public function anOfferAgainstAFullyAllocatedLineSpillsEntirelyWithoutRecordingThatSlice(): void
    {
        // Goods is already funded to its 30.00 cap, so a further 5.00 aimed at it
        // has nowhere to land — nothing is recorded for that slice, but the 5.00
        // is not silently dropped: it surfaces as the whole of the overpayment.
        self::scenario()
            ->given(self::openedWithBreakdown(), self::recorded('30.00', self::lineObl('goods')))
            ->when(static fn(Allocation $allocation) => $allocation->allocateAcrossLines(
                self::source('pay-2'),
                self::gbp('5.00'),
                self::whole(self::gbp('5.00')),
                self::line('goods', '5.00'),
            ))
            ->then(self::overpaid('5.00', self::source('pay-2')))
            ->andState(static function (Allocation $allocation): void {
                self::assertTotalAllocated($allocation, self::gbp('30.00'));
                self::assertAllocatedToLine($allocation, self::goodsLine(), self::gbp('30.00'));
                self::assertOverpayment($allocation, self::gbp('5.00'));
            });
    }

    #[Test]
    public function aLineSplitOfferedInAnotherCurrencyIsRejected(): void
    {
        self::scenario()
            ->given(self::openedWithBreakdown())
            ->when(static fn(Allocation $allocation) => $allocation->allocateAcrossLines(
                self::source(),
                Money::of('50.00', 'EUR'),
                self::whole(Money::of('50.00', 'EUR')),
                new AllocatedAmount(self::lineObl('goods'), Money::of('50.00', 'EUR')),
            ))
            ->thenFailsWith(DomainException::class, 'currency must match the obligation currency')
            ->andState(static fn(Allocation $allocation) => self::assertTotalAllocated($allocation, self::gbp('0.00')));
    }

    // --- Owned-cap invariants (BLOCKER 1) ---------------------------------

    #[Test]
    public function theObligationTotalMustBePositive(): void
    {
        self::scenario()
            ->whenCreating(static fn(): Allocation => self::open('0.00'))
            ->thenFailsWith(DomainException::class, 'An obligation total must be strictly positive.');
    }

    #[Test]
    public function theOrderAndTotalAreExposed(): void
    {
        // No interaction to run — this pins only the state `open()` seeds, which every
        // scenario above then relies on `given()` to replay.
        $allocation = self::open('50.00');

        self::assertSame('order-1', $allocation->order()->value);
        self::assertTrue($allocation->obligationTotal()->isEqualTo(self::gbp('50.00')));
        self::assertRemaining($allocation, self::gbp('50.00'));
    }

    #[Test]
    public function repeatedOffersCannotPushTotalAllocatedPastTheOwnedObligationEvenWithAStaleView(): void
    {
        // The aggregate owns the cap; the caller cannot pass an outstanding amount at
        // all, so a stale or duplicated offer is bounded by recorded state. The first
        // 30.00 offer is replayed as fact; the second sees only 12.00 left.
        self::scenario()
            ->given(self::opened('42.00'), self::recorded('30.00'))
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::source(),
                self::gbp('30.00'),
                self::whole(self::gbp('30.00')),
            ))
            ->then(self::recorded('12.00'), self::overpaid('18.00'))
            ->andState(static function (Allocation $allocation): void {
                self::assertTotalAllocated($allocation, self::gbp('42.00'));
                self::assertOverpayment($allocation, self::gbp('18.00'));
            });
    }

    #[Test]
    public function anOfferAgainstAFullyAllocatedOrderSpillsEntirelyWithoutRecording(): void
    {
        self::scenario()
            ->given(self::opened('42.00'), self::recorded('42.00'))
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::source(),
                self::gbp('10.00'),
                self::whole(self::gbp('10.00')),
            ))
            // Nothing applied, so no allocation fact at all — only the spill.
            ->then(self::overpaid('10.00'))
            ->andState(static function (Allocation $allocation): void {
                self::assertTotalAllocated($allocation, self::gbp('42.00'));
                self::assertOverpayment($allocation, self::gbp('10.00'));
            });
    }

    #[Test]
    public function aPartialReversalLeavesTheRemainderAllocated(): void
    {
        self::scenario()
            ->given(self::opened('50.00'), self::recorded('50.00'))
            ->when(static fn(Allocation $allocation) => $allocation->reverse(
                self::source(),
                self::orderObl(),
                self::gbp('20.00'),
            ))
            ->then(self::reversed('20.00'))
            ->andState(static fn(Allocation $allocation) => self::assertTotalAllocated(
                $allocation,
                self::gbp('30.00'),
            ));
    }

    #[Test]
    public function itRefusesToReverseMoreThanTheSourceAllocatedToTheObligation(): void
    {
        self::scenario()
            ->given(self::opened('50.00'), self::recorded('42.00'))
            ->when(static fn(Allocation $allocation) => $allocation->reverse(
                self::source(),
                self::orderObl(),
                self::gbp('43.00'),
            ))
            ->thenFailsWith(DomainException::class, self::OVER_REVERSAL)
            // The refusal moved nothing: the 42.00 stays allocated.
            ->andState(static fn(Allocation $allocation) => self::assertTotalAllocated(
                $allocation,
                self::gbp('42.00'),
            ));
    }

    #[Test]
    public function aFundingSourceThatNeverAllocatedCannotReverseAnotherSourcesAllocation(): void
    {
        self::scenario()
            ->given(self::opened('50.00'), self::recorded('42.00', source: self::source('pay-1')))
            // A different source has a net of zero against this obligation.
            ->when(static fn(Allocation $allocation) => $allocation->reverse(
                self::source('pay-2'),
                self::orderObl(),
                self::gbp('10.00'),
            ))
            ->thenFailsWith(DomainException::class, self::OVER_REVERSAL)
            ->andState(static fn(Allocation $allocation) => self::assertTotalAllocated(
                $allocation,
                self::gbp('42.00'),
            ));
    }

    #[Test]
    public function aFundingSourceMayReverseExactlyWhatItAllocated(): void
    {
        self::scenario()
            ->given(
                self::opened('50.00'),
                self::recorded('30.00', source: self::source('pay-1')),
                self::recorded('20.00', source: self::source('pay-2')),
            )
            // pay-1 allocated 30.00, so reversing exactly 30.00 is within its own net.
            ->when(static fn(Allocation $allocation) => $allocation->reverse(
                self::source('pay-1'),
                self::orderObl(),
                self::gbp('30.00'),
            ))
            ->then(self::reversed('30.00', source: self::source('pay-1')))
            ->andState(static fn(Allocation $allocation) => self::assertTotalAllocated(
                $allocation,
                self::gbp('20.00'),
            ));
    }

    #[Test]
    public function eachFundingSourceIsReversedAgainstOnlyItsOwnNet(): void
    {
        self::scenario()
            ->given(
                self::opened('50.00'),
                self::recorded('30.00', source: self::source('pay-1')),
                self::recorded('20.00', source: self::source('pay-2')),
                self::reversed('30.00', source: self::source('pay-1')),
            )
            // pay-2's net is its own 20.00 — never the 50.00 the obligation once held,
            // and unaffected by pay-1 having reversed.
            ->when(static fn(Allocation $allocation) => $allocation->reverse(
                self::source('pay-2'),
                self::orderObl(),
                self::gbp('21.00'),
            ))
            ->thenFailsWith(DomainException::class, self::OVER_REVERSAL)
            ->andState(static fn(Allocation $allocation) => self::assertTotalAllocated(
                $allocation,
                self::gbp('20.00'),
            ));
    }

    // --- Atomic line split invariants (BLOCKER 2) -------------------------

    #[Test]
    public function openingWithLineCapsThatDoNotSumToTheTotalIsRejected(): void
    {
        self::scenario()
            ->whenCreating(static fn(): Allocation => self::openWithLines(
                '50.00',
                self::line('goods', '30.00'),
                self::line('service', '10.00'),
            ))
            ->thenFailsWith(DomainException::class, self::SPLIT_SUM);
    }

    #[Test]
    public function aLineSplitThatUnderSumsTheFundingIsRejected(): void
    {
        self::scenario()
            ->given(self::openedWithBreakdown())
            // 50.00 is offered, 40.00 distributed: the missing 10.00 would vanish.
            ->when(static fn(Allocation $allocation) => $allocation->allocateAcrossLines(
                self::source(),
                self::gbp('50.00'),
                self::whole(self::gbp('50.00')),
                self::line('goods', '30.00'),
                self::line('service', '10.00'),
            ))
            ->thenFailsWith(DomainException::class, self::SPLIT_SUM)
            // Atomic: the valid goods slice is not recorded either.
            ->andState(static fn(Allocation $allocation) => self::assertTotalAllocated($allocation, self::gbp('0.00')));
    }

    #[Test]
    public function aLineSplitThatOverSumsTheFundingIsRejected(): void
    {
        self::scenario()
            ->given(self::openedWithBreakdown())
            // 50.00 is offered, 60.00 distributed: 10.00 would be conjured.
            ->when(static fn(Allocation $allocation) => $allocation->allocateAcrossLines(
                self::source(),
                self::gbp('50.00'),
                self::whole(self::gbp('50.00')),
                self::line('goods', '30.00'),
                self::line('service', '30.00'),
            ))
            ->thenFailsWith(DomainException::class, self::SPLIT_SUM)
            ->andState(static fn(Allocation $allocation) => self::assertTotalAllocated($allocation, self::gbp('0.00')));
    }

    #[Test]
    public function aLineSplitMixingAnOrderLevelSliceIsRejected(): void
    {
        self::scenario()
            ->given(self::openedWithBreakdown())
            ->when(static fn(Allocation $allocation) => $allocation->allocateAcrossLines(
                self::source(),
                self::gbp('50.00'),
                self::whole(self::gbp('50.00')),
                self::line('goods', '30.00'),
                new AllocatedAmount(self::orderObl(), self::gbp('20.00')),
            ))
            ->thenFailsWith(DomainException::class, 'A split allocation must target an order line.')
            ->andState(static fn(Allocation $allocation) => self::assertTotalAllocated($allocation, self::gbp('0.00')));
    }

    #[Test]
    public function aLineSplitTargetingAnUnknownLineIsRejected(): void
    {
        self::scenario()
            ->given(self::openedWithBreakdown())
            ->when(static fn(Allocation $allocation) => $allocation->allocateAcrossLines(
                self::source(),
                self::gbp('50.00'),
                self::whole(self::gbp('50.00')),
                self::line('goods', '30.00'),
                self::line('shipping', '20.00'),
            ))
            ->thenFailsWith(DomainException::class, 'targets a line that is not part of this order\'s breakdown')
            ->andState(static fn(Allocation $allocation) => self::assertTotalAllocated($allocation, self::gbp('0.00')));
    }

    #[Test]
    public function aLineSplitPushingALinePastItsCapCapsThatSliceAndSpillsTheExcess(): void
    {
        // The 50.00 offered reconciles exactly against the caller's own shape
        // (40.00 + 10.00), so AllocationSplit's atomicity is satisfied — but goods
        // only has 30.00 of cap to give, so that slice caps at 30.00 and the other
        // 10.00 spills. Service is untouched by goods' overrun and lands in full.
        self::scenario()
            ->given(self::openedWithBreakdown())
            ->when(static fn(Allocation $allocation) => $allocation->allocateAcrossLines(
                self::source(),
                self::gbp('50.00'),
                self::whole(self::gbp('50.00')),
                self::line('goods', '40.00'),
                self::line('service', '10.00'),
            ))
            ->then(
                self::recorded('30.00', self::lineObl('goods')),
                self::recorded('10.00', self::lineObl('service')),
                self::overpaid('10.00'),
            )
            ->andState(static function (Allocation $allocation): void {
                self::assertTotalAllocated($allocation, self::gbp('40.00'));
                self::assertAllocatedToLine($allocation, self::goodsLine(), self::gbp('30.00'));
                self::assertAllocatedToLine($allocation, self::serviceLine(), self::gbp('10.00'));
                self::assertOverpayment($allocation, self::gbp('10.00'));
            });
    }

    #[Test]
    public function aLineSplitOnAnOrderWithNoBreakdownIsRejected(): void
    {
        self::scenario()
            ->given(self::opened('50.00'))
            ->when(static function (Allocation $allocation): void {
                $allocation->allocateAcrossLines(
                    self::source(),
                    self::gbp('50.00'),
                    self::whole(self::gbp('50.00')),
                    self::line('goods', '50.00'),
                );
            })
            ->thenFailsWith(DomainException::class, 'has no line breakdown')
            ->andState(static fn(Allocation $allocation) => self::assertTotalAllocated($allocation, self::gbp('0.00')));
    }

    #[Test]
    public function openingWithLineCapsBelongingToADifferentOrderIsRejected(): void
    {
        // The caps are homogeneous (all order-2) but foreign to this aggregate's order-1.
        self::scenario()
            ->whenCreating(static fn(): Allocation => self::openWithLines(
                '50.00',
                self::line('goods', '30.00', 'order-2'),
                self::line('service', '20.00', 'order-2'),
            ))
            ->thenFailsWith(DomainException::class, self::FOREIGN_ORDER);
    }

    #[Test]
    public function aLineSplitTargetingAnotherOrdersLinesIsRejected(): void
    {
        self::scenario()
            ->given(self::openedWithBreakdown())
            ->when(static fn(Allocation $allocation) => $allocation->allocateAcrossLines(
                self::source(),
                self::gbp('50.00'),
                self::whole(self::gbp('50.00')),
                self::line('goods', '30.00', 'order-2'),
                self::line('service', '20.00', 'order-2'),
            ))
            ->thenFailsWith(DomainException::class, self::FOREIGN_ORDER)
            ->andState(static fn(Allocation $allocation) => self::assertTotalAllocated($allocation, self::gbp('0.00')));
    }

    // --- Reconstitution ---------------------------------------------------
    //
    // Repository round-trips: the subject is persistence and replay through a message
    // repository, not what a command records, so these stay in the direct style.

    #[Test]
    public function itReconstitutesOrderLevelStateFromItsStream(): void
    {
        $repository = self::repository();

        $allocation = self::open('50.00');
        $allocation->allocate(self::source(), self::gbp('30.00'), self::whole(self::gbp('30.00')));
        $repository->persist($allocation);

        $reloaded = $repository->retrieve(AllocationId::fromString('alloc-1'));

        self::assertTotalAllocated($reloaded, self::gbp('30.00'));
        self::assertRemaining($reloaded, self::gbp('20.00'));
        self::assertTrue($reloaded->obligationTotal()->isEqualTo(self::gbp('50.00')));
    }

    #[Test]
    public function itReconstitutesOverpaymentAndReversalState(): void
    {
        $repository = self::repository();

        $allocation = self::open('42.00');
        $allocation->allocate(self::source(), self::gbp('50.00'), self::whole(self::gbp('50.00')));
        $allocation->reverse(self::source(), self::orderObl(), self::gbp('42.00'));
        $repository->persist($allocation);

        $reloaded = $repository->retrieve(AllocationId::fromString('alloc-1'));

        self::assertTotalAllocated($reloaded, self::gbp('0.00'));
        self::assertOverpayment($reloaded, self::gbp('8.00'));
    }

    #[Test]
    public function itReconstitutesLineLevelState(): void
    {
        $repository = self::repository();

        $allocation = self::openWithLines('50.00', self::line('goods', '30.00'), self::line('service', '20.00'));
        $allocation->allocateAcrossLines(
            self::source(),
            self::gbp('50.00'),
            self::whole(self::gbp('50.00')),
            self::line('goods', '30.00'),
            self::line('service', '20.00'),
        );
        $repository->persist($allocation);

        $reloaded = $repository->retrieve(AllocationId::fromString('alloc-1'));

        self::assertAllocatedToLine($reloaded, self::goodsLine(), self::gbp('30.00'));
        self::assertAllocatedToLine($reloaded, self::serviceLine(), self::gbp('20.00'));
    }

    // --- Closing ----------------------------------------------------------

    #[Test]
    public function closingRecordsTheClosedFact(): void
    {
        self::scenario()
            ->given(self::opened('900.00'))
            ->when(static fn(Allocation $allocation) => $allocation->close())
            ->then(new AllocationClosed())
            ->andState(static function (Allocation $allocation): void {
                self::assertTrue($allocation->isClosed());
                self::assertRemaining($allocation, self::gbp('900.00'));
            });
    }

    #[Test]
    public function anAllocationIsOpenUntilClosed(): void
    {
        self::scenario()
            ->given(self::opened('900.00'))
            ->thenState(static fn(Allocation $allocation) => self::assertFalse($allocation->isClosed()));
    }

    #[Test]
    public function closingAClosedAllocationRecordsNothing(): void
    {
        self::scenario()
            ->given(self::opened('900.00'), new AllocationClosed())
            ->when(static fn(Allocation $allocation) => $allocation->close())
            ->thenNothingHappened()
            ->andState(static fn(Allocation $allocation) => self::assertTrue($allocation->isClosed()));
    }

    #[Test]
    public function fundingAfterClosingIsWhollyAnOverpayment(): void
    {
        self::scenario()
            ->given(self::opened('900.00'), new AllocationClosed())
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::source(),
                self::gbp('900.00'),
                self::whole(self::gbp('900.00')),
            ))
            ->then(self::overpaid('900.00'))
            ->andState(static function (Allocation $allocation): void {
                self::assertTotalAllocated($allocation, self::gbp('0.00'));
                self::assertRemaining($allocation, self::gbp('900.00'));
                self::assertOverpayment($allocation, self::gbp('900.00'));
            });
    }

    #[Test]
    public function aPartlyFundedClosedAllocationSpillsTheRest(): void
    {
        self::scenario()
            ->given(self::opened('100.00'), self::recorded('40.00'), new AllocationClosed())
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::source('pay-2'),
                self::gbp('60.00'),
                self::whole(self::gbp('60.00')),
            ))
            ->then(self::overpaid('60.00', self::source('pay-2')))
            ->andState(static function (Allocation $allocation): void {
                self::assertTotalAllocated($allocation, self::gbp('40.00'));
                self::assertRemaining($allocation, self::gbp('60.00'));
            });
    }

    #[Test]
    public function lineFundingAfterClosingIsWhollyAnOverpayment(): void
    {
        self::scenario()
            ->given(self::openedWithBreakdown(), new AllocationClosed())
            ->when(static fn(Allocation $allocation) => $allocation->allocateAcrossLines(
                self::source(),
                self::gbp('50.00'),
                self::whole(self::gbp('50.00')),
                self::line('goods', '30.00'),
                self::line('service', '20.00'),
            ))
            ->then(self::overpaid('50.00'))
            ->andState(static fn(Allocation $allocation) => self::assertAllocatedToLine(
                $allocation,
                self::goodsLine(),
                self::gbp('0.00'),
            ));
    }

    #[Test]
    public function aClosedAllocationCanStillBeReversed(): void
    {
        self::scenario()
            ->given(self::opened('100.00'), self::recorded('40.00'), new AllocationClosed())
            ->when(static fn(Allocation $allocation) => $allocation->reverse(
                self::source(),
                self::orderObl(),
                self::gbp('40.00'),
            ))
            ->then(self::reversed('40.00'))
            ->andState(static fn(Allocation $allocation) => self::assertRemaining($allocation, self::gbp('100.00')));
    }

    #[Test]
    public function aClosedAllocationStillRefusesAnOfferPastItsSourcesCapacity(): void
    {
        self::scenario()
            ->given(self::opened('100.00'), new AllocationClosed())
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::source(),
                self::gbp('60.00'),
                self::capacity('50.00', '0.00'),
            ))
            ->thenFailsWith(DomainException::class, 'only 50.00 GBP of it is unallocated');
    }

    private static function waiver(string $reference = 'WVR-1'): FundingSourceRef
    {
        return FundingSourceRef::waiver($reference);
    }

    #[Test]
    public function aWaiverWithinWhatIsOwedIsAllowed(): void
    {
        self::scenario()
            ->given(self::opened('900.00'), self::recorded('700.00'))
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::waiver(),
                self::gbp('150.00'),
                self::whole(self::gbp('150.00')),
            ))
            ->then(self::recorded('150.00', source: self::waiver()))
            ->andState(static fn(Allocation $allocation) => self::assertRemaining($allocation, self::gbp('50.00')));
    }

    #[Test]
    public function aWaiverClosesWhatTheOrderOwes(): void
    {
        self::scenario()
            ->given(self::opened('900.00'), self::recorded('700.00'))
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::waiver(),
                self::gbp('200.00'),
                self::whole(self::gbp('200.00')),
            ))
            ->then(self::recorded('200.00', source: self::waiver()))
            ->andState(static fn(Allocation $allocation) => self::assertRemaining($allocation, self::gbp('0.00')));
    }

    #[Test]
    public function aWaiverLargerThanWhatIsOwedIsRefusedRatherThanSpilledAsAnOverpayment(): void
    {
        self::scenario()
            ->given(self::opened('900.00'), self::recorded('700.00'))
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::waiver(),
                self::gbp('200.01'),
                self::whole(self::gbp('200.01')),
            ))
            ->thenFailsWith(DomainException::class, 'only GBP 200.00 is owed');
    }

    #[Test]
    public function aWaiverInAnotherCurrencyIsRefused(): void
    {
        self::scenario()
            ->given(self::opened('900.00'), self::recorded('700.00'))
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::waiver(),
                Money::of('50.00', 'USD'),
                FundingCapacity::exactly(Money::of('50.00', 'USD')),
            ))
            ->thenFailsWith(DomainException::class, 'A waiver must be in GBP');
    }

    #[Test]
    public function aWaiverOfNothingIsRefusedWhateverIsRecordedAlready(): void
    {
        self::scenario()
            ->given(self::opened('900.00'), self::recorded('700.00'))
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::waiver(),
                self::gbp('0.00'),
                self::whole(self::gbp('0.00')),
            ))
            ->thenFailsWith(DomainException::class, 'A waiver must be more than zero.');
    }

    #[Test]
    public function theSameWaiverAgainRecordsNothing(): void
    {
        self::scenario()
            ->given(self::opened('900.00'), self::recorded('700.00'), self::recorded('200.00', source: self::waiver()))
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::waiver(),
                self::gbp('200.00'),
                self::whole(self::gbp('200.00')),
            ))
            ->thenNothingHappened()
            ->andState(static fn(Allocation $allocation) => self::assertRemaining($allocation, self::gbp('0.00')));
    }

    #[Test]
    public function theSameWaiverAgainRecordsNothingEvenWhenOnlyPartOfTheOrderWasOwed(): void
    {
        self::scenario()
            ->given(self::opened('900.00'), self::recorded('700.00'), self::recorded('150.00', source: self::waiver()))
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::waiver(),
                self::gbp('150.00'),
                self::whole(self::gbp('150.00')),
            ))
            ->thenNothingHappened();
    }

    #[Test]
    public function aWaiverReferenceReusedForAnotherAmountWithinWhatIsOwedIsRefused(): void
    {
        self::scenario()
            ->given(self::opened('900.00'), self::recorded('700.00'), self::recorded('150.00', source: self::waiver()))
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::waiver(),
                self::gbp('50.00'),
                self::whole(self::gbp('50.00')),
            ))
            ->thenFailsWith(DomainException::class, 'waiver WVR-1 was already recorded for GBP 150.00');
    }

    #[Test]
    public function aWaiverReferenceReusedForAnotherAmountPastWhatIsOwedIsRefusedAsAReuse(): void
    {
        self::scenario()
            ->given(self::opened('900.00'), self::recorded('700.00'), self::recorded('150.00', source: self::waiver()))
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::waiver(),
                self::gbp('60.00'),
                self::whole(self::gbp('60.00')),
            ))
            ->thenFailsWith(DomainException::class, 'waiver WVR-1 was already recorded for GBP 150.00');
    }

    #[Test]
    public function aWaiverReferenceReusedInAnotherCurrencyIsRefused(): void
    {
        self::scenario()
            ->given(self::opened('900.00'), self::recorded('700.00'), self::recorded('150.00', source: self::waiver()))
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::waiver(),
                Money::of('150.00', 'USD'),
                FundingCapacity::exactly(Money::of('150.00', 'USD')),
            ))
            ->thenFailsWith(DomainException::class, 'waiver WVR-1 was already recorded for GBP 150.00');
    }

    #[Test]
    public function aWaiverReferenceCannotBeReusedAfterItsAllocationWasReversed(): void
    {
        self::scenario()
            ->given(
                self::opened('900.00'),
                self::recorded('700.00'),
                self::recorded('200.00', source: self::waiver()),
                self::reversed('200.00', source: self::waiver()),
            )
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::waiver(),
                self::gbp('200.00'),
                self::whole(self::gbp('200.00')),
            ))
            ->thenFailsWith(DomainException::class, 'waiver WVR-1 was already recorded for GBP 200.00');
    }

    #[Test]
    public function aWaiverCannotBeAllocatedAcrossLines(): void
    {
        self::scenario()
            ->given(self::openedWithBreakdown())
            ->when(static fn(Allocation $allocation) => $allocation->allocateAcrossLines(
                self::waiver(),
                self::gbp('50.00'),
                self::whole(self::gbp('50.00')),
                self::line('goods', '30.00'),
                self::line('service', '20.00'),
            ))
            ->thenFailsWith(DomainException::class, 'A waiver closes the order as a whole; allocate it without lines.');
    }

    #[Test]
    public function aDifferentWaiverForTheSameAmountIsNotAReplay(): void
    {
        self::scenario()
            ->given(self::opened('900.00'), self::recorded('600.00'), self::recorded('100.00', source: self::waiver()))
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::waiver('WVR-2'),
                self::gbp('100.00'),
                self::whole(self::gbp('100.00')),
            ))
            ->then(self::recorded('100.00', source: self::waiver('WVR-2')));
    }

    #[Test]
    public function aWaiverOnAClosedAllocationIsRefused(): void
    {
        self::scenario()
            ->given(self::opened('900.00'), self::recorded('700.00'), new AllocationClosed())
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::waiver(),
                self::gbp('200.00'),
                self::whole(self::gbp('200.00')),
            ))
            ->thenFailsWith(DomainException::class, 'only GBP 0.00 is owed');
    }

    #[Test]
    public function aWaiverOnAnOrderWithALineBreakdownIsRefused(): void
    {
        self::scenario()
            ->given(self::openedWithBreakdown())
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::waiver(),
                self::gbp('10.00'),
                self::whole(self::gbp('10.00')),
            ))
            ->thenFailsWith(DomainException::class, 'allocate across its lines');
    }

    #[Test]
    public function aWaiverIsBoundedByItsOwnCapacityLikeAnyOtherSource(): void
    {
        self::scenario()
            ->given(self::opened('900.00'), self::recorded('700.00'))
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::waiver(),
                self::gbp('200.00'),
                self::capacity('100.00', '0.00'),
            ))
            ->thenFailsWith(DomainException::class, 'only 100.00 GBP of it is unallocated');
    }

    #[Test]
    public function aNonWaiverSourceStillSpillsWhatTheOrderCannotTake(): void
    {
        self::scenario()
            ->given(self::opened('900.00'), self::recorded('700.00'))
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::source('pay-2'),
                self::gbp('250.00'),
                self::whole(self::gbp('250.00')),
            ))
            ->then(
                self::recorded('200.00', source: self::source('pay-2')),
                self::overpaid('50.00', self::source('pay-2')),
            );
    }

    #[Test]
    public function onlyAWaiverIsTreatedAsAReplayWhenItAllocatesTheSameAmountAgain(): void
    {
        self::scenario()
            ->given(self::opened('900.00'), self::recorded('100.00'))
            ->when(static fn(Allocation $allocation) => $allocation->allocate(
                self::source(),
                self::gbp('100.00'),
                self::capacity('200.00', '100.00'),
            ))
            ->then(self::recorded('100.00'));
    }
}
