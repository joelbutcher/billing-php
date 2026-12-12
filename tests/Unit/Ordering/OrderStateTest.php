<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use JoelButcher\Billing\Contracts\Ordering\OrderState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(OrderState::class)]
final class OrderStateTest extends TestCase
{
    #[Test]
    public function itHasAStableSerializedValueForEveryCase(): void
    {
        self::assertSame('drafted', OrderState::Drafted->value);
        self::assertSame('placed', OrderState::Placed->value);
        self::assertSame('partially_paid', OrderState::PartiallyPaid->value);
        self::assertSame('paid', OrderState::Paid->value);
        self::assertSame('cancelled', OrderState::Cancelled->value);
        self::assertSame('expired', OrderState::Expired->value);
        self::assertSame('partially_refunded', OrderState::PartiallyRefunded->value);
        self::assertSame('refunded', OrderState::Refunded->value);
        self::assertSame('completed', OrderState::Completed->value);
        self::assertCount(9, OrderState::cases());
    }

    #[Test]
    public function exactlyThePlacedAndPartiallyPaidStatesAreLive(): void
    {
        foreach (OrderState::cases() as $state) {
            $expected = $state === OrderState::Placed || $state === OrderState::PartiallyPaid;

            self::assertSame(
                $expected,
                $state->isLive(),
                "{$state->value} liveness must match what settlement can still act on.",
            );
        }
    }
}
