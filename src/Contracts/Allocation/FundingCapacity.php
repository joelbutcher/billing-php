<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Allocation;

use Brick\Money\Money;
use InvalidArgumentException;

/**
 * How much of one funding source is still free to allocate, at the moment you
 * allocate it: what the source brought in ({@see $funded}) and how much of it has
 * already been offered to obligations ({@see $alreadyAllocated}). You supply both;
 * the allocation core queries no payment and no projection. Together they bound a
 * new offer through {@see self::permits()}.
 *
 * An allocation stream sees only its own obligation, so this is the one place a
 * source is bounded across every order or invoice it funds. Without it, one £50
 * payment could pay £30 on each of two invoices.
 *
 * {@see $alreadyAllocated} is the sum of every earlier offer from this source, each
 * at its whole offered amount. An offer larger than its obligation still consumes
 * all of it: the excess is recorded as an overpayment that you refund or credit,
 * and it is no longer free to allocate elsewhere.
 *
 * Do not subtract a reversal. An allocation is reversed when its money leaves (a
 * refund paid out, a chargeback, an advance returned to the lender), so subtracting
 * it would free money you no longer hold. Money that comes back, such as a dispute
 * you win, is added to {@see $funded} before it is offered again.
 *
 * Use {@see self::exactly()} when the offer is the whole of the source, as when a
 * capture is allocated once to the order that took it.
 *
 * This is validation from the facts you pass in, not an atomic reservation. Each
 * allocation is its own stream and cannot see the others, so two concurrent offers
 * that read the same stale total can both be accepted.
 *
 * **You are responsible for serialising allocations from one funding source.**
 * Read the already-allocated total under the same lock or transaction that records
 * the new allocation, or funnel a source's allocations through one queue
 * partitioned on the source.
 */
final readonly class FundingCapacity
{
    public function __construct(
        public Money $funded,
        public Money $alreadyAllocated,
    ) {
        if ($funded->getCurrency()->getCurrencyCode() !== $alreadyAllocated->getCurrency()->getCurrencyCode()) {
            throw new InvalidArgumentException('The funded amount and already-allocated total must share a currency.');
        }

        if ($alreadyAllocated->isNegative()) {
            throw new InvalidArgumentException('An already-allocated total cannot be negative.');
        }

        // With a non-negative already-allocated total, a negative funded amount
        // always fails this guard, so it needs no check of its own.
        if ($alreadyAllocated->isGreaterThan($funded)) {
            throw new InvalidArgumentException('The already-allocated total cannot exceed the funded amount.');
        }
    }

    /**
     * A source offered whole, with nothing allocated from it yet.
     */
    public static function exactly(Money $funded): self
    {
        return new self($funded, Money::zero($funded->getCurrency()));
    }

    /**
     * The amount still free to allocate: funded less already allocated.
     */
    public function remaining(): Money
    {
        return $this->funded->minus($this->alreadyAllocated);
    }

    /**
     * Whether an offer of `$offered` fits: it must be in the source's currency,
     * strictly positive, and no greater than {@see remaining()}. Never throws.
     */
    public function permits(Money $offered): bool
    {
        if ($offered->getCurrency()->getCurrencyCode() !== $this->funded->getCurrency()->getCurrencyCode()) {
            return false;
        }

        if (!$offered->isPositive()) {
            return false;
        }

        return $offered->isLessThanOrEqualTo($this->remaining());
    }
}
