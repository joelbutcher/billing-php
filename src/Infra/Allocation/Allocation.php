<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Infra\Allocation;

use Brick\Money\Money;
use EventSauce\EventSourcing\AggregateRootBehaviour;
use JoelButcher\Billing\Contracts\Allocation\AllocatedAmount;
use JoelButcher\Billing\Contracts\Allocation\AllocationAggregateRoot;
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Allocation\FundingCapacity;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceKind;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Core\Allocation\AllocationGuards;
use JoelButcher\Billing\Core\Allocation\AllocationMatch;
use JoelButcher\Billing\Core\Allocation\AllocationMatching;
use JoelButcher\Billing\Core\Allocation\AllocationPolicy;
use JoelButcher\Billing\Core\Allocation\AllocationSplit;
use JoelButcher\Billing\Core\Allocation\Event\AllocationClosed;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOpened;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOverpaymentDetected;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use JoelButcher\Billing\Core\Allocation\Event\AllocationReversed;

/**
 * The concrete EventSauce aggregate root for an Allocation, keyed per order
 * obligation. It OWNS the cap: it is seeded at `open()` with the order total (and
 * optional per-line caps, all of which must belong to this order) and derives
 * `remaining = total − recorded` from its own stream, so a stale or duplicated
 * funding offer can never push it past the obligation. Net allocation is tracked
 * PER funding source per obligation, so a reversal is bounded by what that source
 * itself allocated — an unrelated source cannot reverse another's allocation, and
 * reversing a line-level allocation reduces that line too.
 *
 * A line-itemised order funds the same way an order-level one does, in both
 * senses: repeatedly, from as many sources as it takes, and with an over-arrival
 * capped and spilled rather than refused. Each call declares what that source is
 * offering and how the offer splits across lines; the split's SHAPE must exhaust
 * the offer exactly, but what each slice actually lands is capped at its line's
 * REMAINING cap, with any excess folded into one {@see AllocationOverpaymentDetected}
 * fact — the same {@see AllocationMatching::match()} the order-level path uses,
 * run once per line. So the order total holds across the whole sequence, and no
 * part of an over-arrival goes unaccounted for.
 *
 * The money math (cap, spill the exact excess, bound reversals, validate a split)
 * lives in the pure {@see AllocationMatching} and {@see AllocationSplit} policies;
 * this root calls them and records what they decide.
 *
 * Once its order ends the allocation is closed: every later offer is matched against
 * nothing, so it is recorded whole as an overpayment, while `remaining()` and reversals
 * work as before.
 */
final class Allocation implements AllocationAggregateRoot
{
    /** @use AggregateRootBehaviour<AllocationId> */
    use AggregateRootBehaviour;

    private OrderId $order;

    private Money $obligationTotal;

    private Money $totalAllocated;

    private Money $overpaymentExcess;

    private bool $closed;

    /** @var array<string, Money> obligation key => line cap */
    private array $lineCaps;

    /** @var array<string, Money> obligation key => net allocated to that line */
    private array $lineAllocated;

    /** @var array<string, array<string, Money>> funding source key => (obligation key => net allocated) */
    private array $bySource;

    /** @var array<string, Money> waiver source key => the amount it was recorded for, kept even once reversed */
    private array $waived;

    public static function open(
        AllocationId $allocationId,
        OrderId $order,
        Money $obligationTotal,
        AllocatedAmount ...$lineCaps,
    ): self {
        AllocationGuards::assertPositiveObligation($obligationTotal);

        $caps = $lineCaps === [] ? [] : AllocationSplit::validate($obligationTotal, ...$lineCaps);

        foreach ($caps as $cap) {
            AllocationGuards::assertBelongsToOrder($cap->obligation->order, $order);
        }

        $allocation = new self($allocationId);
        $allocation->recordThat(new AllocationOpened($order, $obligationTotal, $caps));

        return $allocation;
    }

    public function allocate(FundingSourceRef $source, Money $offered, FundingCapacity $capacity): void
    {
        AllocationPolicy::assertCanAllocateAtOrderLevel($this->lineCaps);

        if ($source->kind === FundingSourceKind::Waiver) {
            // A waiver is a decision, not money arriving, so its reference is one fact for good:
            // the same decision redelivered is recorded once, and the reference is never reused,
            // not for another amount and not after a reversal. One that outruns the order is
            // refused rather than spilled. What it has already closed is no longer owed, so the
            // replay check comes first.
            if (AllocationPolicy::isWaiverReplay(
                $source,
                $this->waived[$source->key()] ?? null,
                $this->netAllocatedBy($source, ObligationRef::forOrder($this->order)),
                $offered,
            )) {
                return;
            }

            AllocationPolicy::assertWaivable($this->owed(), $offered);
        }

        $match = AllocationMatching::match($offered, $this->owed());
        AllocationGuards::assertWithinFundingCapacity($source, $offered, $capacity);

        $this->recordMatch($source, $match, ObligationRef::forOrder($this->order));
    }

    public function allocateAcrossLines(
        FundingSourceRef $source,
        Money $offered,
        FundingCapacity $capacity,
        AllocatedAmount ...$lines,
    ): void {
        AllocationPolicy::assertCanAllocateAcrossLines($source);
        $match = AllocationPolicy::assertLineSplitAllowed(
            $this->order,
            $this->obligationTotal,
            $offered,
            $this->lineCaps,
            $this->lineAllocated,
            $this->closed,
            ...$lines,
        );
        AllocationGuards::assertWithinFundingCapacity($source, $offered, $capacity);

        foreach ($match->applied as $slice) {
            $this->recordThat(new AllocationRecorded($source, $slice->amount, $slice->obligation));
        }

        if ($match->hasOverpayment()) {
            $this->recordThat(new AllocationOverpaymentDetected($source, $match->excess));
        }
    }

    public function reverse(FundingSourceRef $source, ObligationRef $obligation, Money $amount): void
    {
        // Bounded by what THIS source allocated to THIS obligation — validated by the pure policy.
        AllocationMatching::reverse($amount, $this->netAllocatedBy($source, $obligation));

        $this->recordThat(new AllocationReversed($source, $amount, $obligation));
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->recordThat(new AllocationClosed());
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function order(): OrderId
    {
        return $this->order;
    }

    public function obligationTotal(): Money
    {
        return $this->obligationTotal;
    }

    public function totalAllocated(): Money
    {
        return $this->totalAllocated;
    }

    public function remaining(): Money
    {
        return $this->obligationTotal->minus($this->totalAllocated);
    }

    public function allocatedToLine(LineId $line): Money
    {
        return $this->allocatedToKey(ObligationRef::forLine($this->order, $line)->key());
    }

    public function overpaymentExcess(): Money
    {
        return $this->overpaymentExcess;
    }

    /**
     * What the order can still take: nothing once it is closed, whatever its total says.
     */
    private function owed(): Money
    {
        return $this->closed ? Money::zero($this->obligationTotal->getCurrency()) : $this->remaining();
    }

    private function allocatedToKey(string $key): Money
    {
        return $this->lineAllocated[$key] ?? Money::zero($this->obligationTotal->getCurrency());
    }

    private function netAllocatedBy(FundingSourceRef $source, ObligationRef $obligation): Money
    {
        return (
            $this->bySource[$source->key()][$obligation->key()] ?? Money::zero($this->obligationTotal->getCurrency())
        );
    }

    private function recordMatch(FundingSourceRef $source, AllocationMatch $match, ObligationRef $obligation): void
    {
        if ($match->hasApplied()) {
            $this->recordThat(new AllocationRecorded($source, $match->applied, $obligation));
        }

        if ($match->hasOverpayment()) {
            $this->recordThat(new AllocationOverpaymentDetected($source, $match->excess));
        }
    }

    protected function applyAllocationOpened(AllocationOpened $event): void
    {
        $this->order = $event->order;
        $this->obligationTotal = $event->obligationTotal;
        $this->totalAllocated = Money::zero($event->obligationTotal->getCurrency());
        $this->overpaymentExcess = Money::zero($event->obligationTotal->getCurrency());
        $this->lineCaps = [];
        $this->lineAllocated = [];
        $this->bySource = [];
        $this->waived = [];
        $this->closed = false;

        foreach ($event->lineCaps as $cap) {
            $this->lineCaps[$cap->obligation->key()] = $cap->amount;
        }
    }

    protected function applyAllocationRecorded(AllocationRecorded $event): void
    {
        if ($event->source->kind === FundingSourceKind::Waiver) {
            $this->waived[$event->source->key()] ??= $event->amount;
        }

        $this->totalAllocated = $this->totalAllocated->plus($event->amount);

        $key = $event->obligation->key();

        if ($event->obligation->isLineLevel()) {
            $this->lineAllocated[$key] = $this->allocatedToKey($key)->plus($event->amount);
        }

        $this->bySource[$event->source->key()][$key] = $this->netAllocatedBy(
            $event->source,
            $event->obligation,
        )->plus($event->amount);
    }

    protected function applyAllocationOverpaymentDetected(AllocationOverpaymentDetected $event): void
    {
        $this->overpaymentExcess = $this->overpaymentExcess->plus($event->excess);
    }

    protected function applyAllocationClosed(AllocationClosed $event): void
    {
        $this->closed = true;
    }

    protected function applyAllocationReversed(AllocationReversed $event): void
    {
        $this->totalAllocated = $this->totalAllocated->minus($event->amount);

        $key = $event->obligation->key();

        if ($event->obligation->isLineLevel()) {
            $this->lineAllocated[$key] = $this->allocatedToKey($key)->minus($event->amount);
        }

        $this->bySource[$event->source->key()][$key] = $this->netAllocatedBy(
            $event->source,
            $event->obligation,
        )->minus($event->amount);
    }
}
