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

    public static function assertPartialRefund(Money $due, Money $refund): void
    {
        if ($refund->isNegativeOrZero() || $refund->isGreaterThanOrEqualTo($due)) {
            throw new DomainException('A partial refund must be greater than zero and less than the paid total.');
        }
    }

    public static function assertFullRefund(Money $due, Money $refund): void
    {
        if (!$refund->isEqualTo($due)) {
            throw new DomainException('Marking an order refunded requires the refund to equal the paid total exactly.');
        }
    }
}
