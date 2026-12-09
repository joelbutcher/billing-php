<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Refunds;

use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Refunds\RefundDestination;
use JoelButcher\Billing\Contracts\Refunds\RefundRoute;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(RefundRoute::class)]
final class RefundRouteTest extends TestCase
{
    #[Test]
    public function aGatewayRouteNamesNoBalance(): void
    {
        $route = RefundRoute::toGateway();

        self::assertSame(RefundDestination::Gateway, $route->destination);
        self::assertTrue($route->customerBalance->isNone());
    }

    #[Test]
    public function aBalanceRouteNamesTheBalanceItSettlesOnto(): void
    {
        $route = RefundRoute::toCustomerBalance(CustomerBalanceId::fromString('cust-1'));

        self::assertSame(RefundDestination::CustomerBalance, $route->destination);
        self::assertTrue($route->customerBalance->isSomeAnd(static fn(CustomerBalanceId $id): bool => $id->equals(CustomerBalanceId::fromString(
            'cust-1',
        ))));
    }
}
