<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Allocation;

use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Allocation\FundingCapacity;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Ordering\OrderId;

/**
 * Guards on an allocation: the total it is opened with must be strictly positive,
 * every seeded or allocated line must belong to its order, and an offer must fit
 * what its funding source has left. Each throws `DomainException`.
 *
 * Whether a split sums correctly is {@see AllocationSplit}'s job. A line's
 * remaining cap is not guarded at all: a slice beyond it is capped, see
 * {@see AllocationPolicy::assertLineSplitAllowed()}.
 */
final class AllocationGuards
{
    public static function assertPositiveObligation(Money $obligationTotal): void
    {
        if (!$obligationTotal->isPositive()) {
            throw new DomainException('An obligation total must be strictly positive.');
        }
    }

    public static function assertBelongsToOrder(OrderId $obligationOrder, OrderId $seeded): void
    {
        if (!$obligationOrder->equals($seeded)) {
            throw new DomainException('A split allocation must belong to this order.');
        }
    }

    /**
     * Refuses an offer that would take its funding source past what it brought in,
     * counted across every obligation the source funds. An allocation is an
     * instruction, so the offer is refused whole rather than trimmed to fit.
     */
    public static function assertWithinFundingCapacity(
        FundingSourceRef $source,
        Money $offered,
        FundingCapacity $capacity,
    ): void {
        if (!$capacity->permits($offered)) {
            $remaining = $capacity->remaining();

            throw new DomainException(
                "Cannot allocate {$offered->getAmount()} {$offered->getCurrency()->getCurrencyCode()} from funding "
                . "source {$source->key()}: only {$remaining->getAmount()} "
                . "{$remaining->getCurrency()->getCurrencyCode()} of it is unallocated.",
            );
        }
    }
}
