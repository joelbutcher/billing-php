<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Allocation;

use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Allocation\AllocatedAmount;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use Psl\Iter;
use Psl\Vec;

/**
 * Validates a line-level split as a whole. A split distributes a total (the amount
 * a funding source is offering, or an order's total when seeding line caps) across
 * the lines of one order, and must reconcile exactly: it may not under-sum,
 * over-sum, include an order-level obligation, span orders, or repeat a line.
 *
 * Checking the split in one operation is what makes line allocation all or
 * nothing, rather than a series of separate calls that each look plausible.
 * Throws `DomainException` naming the first problem found.
 */
final class AllocationSplit
{
    /**
     * @param AllocatedAmount ...$slices the intended per-line allocations
     *
     * @return list<AllocatedAmount> the same slices, once validated
     */
    public static function validate(Money $total, AllocatedAmount ...$slices): array
    {
        if ($slices === []) {
            throw new DomainException('A split must contain at least one line allocation.');
        }

        $sum = Money::zero($total->getCurrency());
        $order = null;

        /** @var list<string> $seenKeys */
        $seenKeys = [];

        foreach ($slices as $slice) {
            if (!$slice->obligation->isLineLevel()) {
                throw new DomainException('A split allocation must target an order line.');
            }

            if (!$slice->amount->isPositive()) {
                throw new DomainException('A split allocation amount must be strictly positive.');
            }

            if ($slice->amount->getCurrency()->getCurrencyCode() !== $total->getCurrency()->getCurrencyCode()) {
                throw new DomainException('A split allocation currency must match the split total currency.');
            }

            $order = self::assertSingleOrder($order, $slice->obligation->order);

            $key = $slice->obligation->key();

            if (Iter\contains($seenKeys, $key)) {
                throw new DomainException('A split cannot target the same line twice.');
            }

            $seenKeys[] = $key;
            $sum = $sum->plus($slice->amount);
        }

        if (!$sum->isEqualTo($total)) {
            throw new DomainException('The split allocations must sum exactly to the split total.');
        }

        return Vec\values($slices);
    }

    private static function assertSingleOrder(?OrderId $order, OrderId $next): OrderId
    {
        if ($order !== null && !$order->equals($next)) {
            throw new DomainException('A split must target lines of a single order.');
        }

        return $next;
    }
}
