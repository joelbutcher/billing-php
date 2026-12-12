<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Allocation;

use Brick\Money\Money;
use EventSauce\EventSourcing\AggregateRoot;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;

/**
 * The accounting link between funding and one order's obligation.
 *
 * An order becomes paid because funding was allocated to it, not because a gateway
 * said yes. Each captured payment, balance application or lender advance is
 * offered here against the order (or its lines), and this aggregate decides how
 * much of it actually covers what is owed. An order funded by a deposit, customer
 * credit and a lender advance has three sources against one obligation, and only
 * the allocation knows what is covered.
 *
 * The cap it enforces comes from its own stream (the total it was opened with),
 * never from the caller. Funding that arrives beyond the cap is not refused: the
 * money is already in the merchant's hands, so the excess is recorded as an
 * `billing.allocation.overpayment_detected` fact for you to refund or credit to the
 * customer's balance. A reversal is an instruction rather than an arrival, so
 * reversing more than a source allocated is refused.
 *
 * The stream cannot see a source's other allocations, so the caller bounds the
 * source across them by passing its {@see FundingCapacity}. An offer past it is an
 * instruction the caller can still correct, so it is refused rather than capped.
 *
 * When the order ends (cancelled or expired) the allocation is closed. Funding that
 * still arrives is recorded whole as an overpayment rather than paying an order that no
 * longer exists.
 *
 * @extends AggregateRoot<AllocationId>
 */
interface AllocationAggregateRoot extends AggregateRoot
{
    /**
     * Apply `$offered` to the whole order. The amount recorded is capped at what
     * the order still owes, and any excess is recorded as an overpayment fact.
     *
     * `$capacity` is what `$source` still has free across every obligation it funds.
     * An offer it does not permit is refused rather than capped, and nothing is
     * recorded; see {@see FundingCapacity}.
     *
     * Refused on an allocation opened with a line breakdown: use
     * {@see self::allocateAcrossLines()} instead.
     */
    public function allocate(FundingSourceRef $source, Money $offered, FundingCapacity $capacity): void;

    /**
     * Apply `$offered` across the order's lines as one operation. The slices must
     * sum exactly to `$offered`, each target a different line of this order's
     * breakdown, and be in the order's currency; a malformed split is refused whole.
     *
     * The slices reconcile to the offer, not to the order total, so a
     * line-itemised order can be funded partially and by several sources in turn
     * (split tender, deposit then balance, staged finance). A slice larger than
     * what its line still owes is capped at that line, and the excess across the
     * call is recorded as one overpayment fact.
     *
     * The whole of `$offered` must fit `$capacity`, as for {@see self::allocate()}.
     *
     * Refused on an allocation opened without a line breakdown.
     */
    public function allocateAcrossLines(
        FundingSourceRef $source,
        Money $offered,
        FundingCapacity $capacity,
        AllocatedAmount ...$lines,
    ): void;

    /**
     * Undo `$amount` that `$source` allocated to `$obligation` (the order, or one
     * of its lines), typically on a refund or chargeback.
     *
     * Bounded by that source's own net allocation against that obligation, so a
     * source that never allocated there cannot reverse anything. Reversing more
     * than that is refused rather than capped.
     */
    public function reverse(FundingSourceRef $source, ObligationRef $obligation, Money $amount): void;

    /**
     * Close the allocation because its order has ended. Every later offer, at order or
     * line level, is recorded whole as an overpayment; capacity and mode refusals still
     * apply. What was already allocated stays allocated: `remaining()` is unchanged and
     * reversals are still accepted. Closing a closed allocation records nothing, so a
     * repeated command is harmless.
     */
    public function close(): void;

    /** Whether {@see self::close()} has been recorded. */
    public function isClosed(): bool;

    public function order(): OrderId;

    /** The total the allocation was opened with: the cap it enforces. */
    public function obligationTotal(): Money;

    /** The net value currently allocated to the order (recorded minus reversed). */
    public function totalAllocated(): Money;

    /** The still-unallocated portion of the obligation total. */
    public function remaining(): Money;

    /** The net value currently allocated to one of the order's lines; zero if none. */
    public function allocatedToLine(LineId $line): Money;

    /** The cumulative overpayment excess detected across all allocations. */
    public function overpaymentExcess(): Money;
}
