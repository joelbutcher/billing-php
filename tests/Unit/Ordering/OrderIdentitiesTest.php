<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use EventSauce\EventSourcing\AggregateRootId;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Shared\AggregateRootIdentifier;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Contracts\Shared\Identifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(OrderId::class)]
#[CoversClass(LineId::class)]
#[CoversClass(CustomerId::class)]
final class OrderIdentitiesTest extends TestCase
{
    #[Test]
    public function orderIdIsAnEventSauceAggregateRootId(): void
    {
        $id = OrderId::fromString('order-1');

        self::assertInstanceOf(AggregateRootIdentifier::class, $id);
        self::assertInstanceOf(AggregateRootId::class, $id);
        self::assertSame('order-1', $id->toString());
    }

    #[Test]
    public function lineIdAndCustomerIdAreNonAggregateIdentifiers(): void
    {
        self::assertInstanceOf(Identifier::class, LineId::fromString('line-1'));
        self::assertInstanceOf(Identifier::class, CustomerId::fromString('cust-1'));
        self::assertNotInstanceOf(AggregateRootIdentifier::class, LineId::fromString('line-1'));
    }

    #[Test]
    public function identityEqualityIsTypeSafe(): void
    {
        self::assertTrue(LineId::fromString('x')->equals(LineId::fromString('x')));
        self::assertFalse(LineId::fromString('x')->equals(CustomerId::fromString('x')));
    }
}
