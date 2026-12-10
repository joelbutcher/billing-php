<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering;

use Brick\Money\Money;
use DomainException;

/**
 * Checks that an amount allocated or refunded against an order fits the state it
 * is asked to produce: partial means strictly between zero and the total, full
 * means exactly the total. Each method throws a `DomainException` when it does not.
 */
final class OrderAllocationPolicy
{
    /**
     * A partial allocation is strictly between nothing and the whole obligation.
     *
     * Zero is refused: an order with nothing allocated is not partially paid, it
     * is unpaid, and it falls back to `Placed` through its own command. Accepting
     * zero here would make a fully charged-back order indistinguishable by state
     * from one that has paid a penny. {@see self::assertPartialRefund()} draws the
     * same line on the refund side.
     */
    public static function assertPartialAllocation(Money $due, Money $allocation): void
    {
        if ($allocation->isNegativeOrZero() || $allocation->isGreaterThanOrEqualTo($due)) {
            throw new DomainException('A partial allocation must be greater than zero and less than the amount due.');
        }
    }

    public static function assertFullAllocation(Money $due, Money $allocation): void
    {
        if (!$allocation->isEqualTo($due)) {
            throw new DomainException('Marking an order paid requires the allocation to equal the amount due exactly.');
        }
    }

    /**
     * A partial refund's running total is strictly between nothing and what the
     * order was funded, and more than it has already refunded: each refund adds
     * to the total, so a total that does not grow is a stale or repeated one.
     */
    public static function assertPartialRefund(Money $funded, Money $alreadyRefunded, Money $refund): void
    {
        if ($refund->isNegativeOrZero() || $refund->isGreaterThanOrEqualTo($funded)) {
            throw new DomainException('A partial refund must be greater than zero and less than the paid total.');
        }

        self::assertRefundGrows($alreadyRefunded, $refund);
    }

    /** Refunded means the running refunded total equals what the order was funded. */
    public static function assertFullRefund(Money $funded, Money $alreadyRefunded, Money $refund): void
    {
        if (!$refund->isEqualTo($funded)) {
            throw new DomainException('Marking an order refunded requires the refund to equal the paid total exactly.');
        }

        self::assertRefundGrows($alreadyRefunded, $refund);
    }

    private static function assertRefundGrows(Money $alreadyRefunded, Money $refund): void
    {
        if (!$refund->isGreaterThan($alreadyRefunded)) {
            throw new DomainException(
                "A refunded total only grows: {$refund->getAmount()} is not more than the "
                . "{$alreadyRefunded->getAmount()} already refunded.",
            );
        }
    }
}
