<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Allocation;

use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ObligationRef::class)]
final class ObligationRefTest extends TestCase
{
    #[Test]
    public function anOrderObligationCarriesNoLine(): void
    {
        $obligation = ObligationRef::forOrder(OrderId::fromString('order-1'));

        self::assertSame('order-1', $obligation->order->value);
        self::assertTrue($obligation->line->isNone());
        self::assertFalse($obligation->isLineLevel());
    }

    #[Test]
    public function aLineObligationCarriesItsLine(): void
    {
        $obligation = ObligationRef::forLine(OrderId::fromString('order-1'), LineId::fromString('goods'));

        self::assertSame('order-1', $obligation->order->value);
        self::assertTrue($obligation->isLineLevel());
        self::assertSame('goods', $obligation->line->expect('a line obligation carries its line')->value);
    }

    #[Test]
    public function anOrderObligationKeyIsTheOrderIdAlone(): void
    {
        self::assertSame('order-1', ObligationRef::forOrder(OrderId::fromString('order-1'))->key());
    }

    #[Test]
    public function aLineObligationKeyCombinesOrderAndLine(): void
    {
        $obligation = ObligationRef::forLine(OrderId::fromString('order-1'), LineId::fromString('goods'));

        self::assertSame('order-1#goods', $obligation->key());
    }

    #[Test]
    public function orderObligationsAreEqualOnlyWhenTheOrderMatches(): void
    {
        $obligation = ObligationRef::forOrder(OrderId::fromString('order-1'));

        self::assertTrue($obligation->equals(ObligationRef::forOrder(OrderId::fromString('order-1'))));
        self::assertFalse($obligation->equals(ObligationRef::forOrder(OrderId::fromString('order-2'))));
    }

    #[Test]
    public function anOrderObligationNeverEqualsALineObligationOfTheSameOrder(): void
    {
        $order = ObligationRef::forOrder(OrderId::fromString('order-1'));
        $line = ObligationRef::forLine(OrderId::fromString('order-1'), LineId::fromString('goods'));

        self::assertFalse($order->equals($line));
        self::assertFalse($line->equals($order));
    }

    #[Test]
    public function lineObligationsAreEqualOnlyWhenBothOrderAndLineMatch(): void
    {
        $goods = ObligationRef::forLine(OrderId::fromString('order-1'), LineId::fromString('goods'));

        self::assertTrue($goods->equals(ObligationRef::forLine(
            OrderId::fromString('order-1'),
            LineId::fromString('goods'),
        )));
        self::assertFalse($goods->equals(ObligationRef::forLine(
            OrderId::fromString('order-1'),
            LineId::fromString('service'),
        )));
        self::assertFalse($goods->equals(ObligationRef::forLine(
            OrderId::fromString('order-2'),
            LineId::fromString('goods'),
        )));
    }
}
