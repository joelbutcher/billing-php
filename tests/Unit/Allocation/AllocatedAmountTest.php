<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Allocation;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\AllocatedAmount;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AllocatedAmount::class)]
final class AllocatedAmountTest extends TestCase
{
    #[Test]
    public function itPairsAnObligationWithItsAllocatedMoney(): void
    {
        $record = new AllocatedAmount(
            ObligationRef::forOrder(OrderId::fromString('order-1')),
            Money::of('42.00', 'GBP'),
        );

        self::assertSame('order-1', $record->obligation->order->value);
        self::assertTrue($record->amount->isEqualTo(Money::of('42.00', 'GBP')));
    }

    #[Test]
    public function recordsAreEqualOnlyWhenObligationAndAmountMatch(): void
    {
        $record = new AllocatedAmount(
            ObligationRef::forOrder(OrderId::fromString('order-1')),
            Money::of('42.00', 'GBP'),
        );

        self::assertTrue($record->equals(
            new AllocatedAmount(ObligationRef::forOrder(OrderId::fromString('order-1')), Money::of('42.00', 'GBP')),
        ));
        self::assertFalse($record->equals(
            new AllocatedAmount(ObligationRef::forOrder(OrderId::fromString('order-1')), Money::of('43.00', 'GBP')),
        ));
        self::assertFalse($record->equals(
            new AllocatedAmount(ObligationRef::forOrder(OrderId::fromString('order-2')), Money::of('42.00', 'GBP')),
        ));
    }
}
