<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Financing;

use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Financing\LenderAdvancePayloads;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;
use Psl\Type\Exception\CoercionException;

#[CoversClass(LenderAdvancePayloads::class)]
final class LenderAdvancePayloadsTest extends TestCase
{
    #[Test]
    public function anExternalRefEncodesToItsWireShapeAndBack(): void
    {
        $ref = new ExternalRef(Provider::fromString('acme_lender'), 'advance', 'adv_1');

        $payload = LenderAdvancePayloads::externalRef($ref);

        self::assertSame(['provider' => 'acme_lender', 'type' => 'advance', 'id' => 'adv_1'], $payload);
        self::assertTrue(LenderAdvancePayloads::externalRefFrom($payload)->equals($ref));
    }

    #[Test]
    public function anExternalRefWithNoProviderIsRejected(): void
    {
        $this->expectException(CoercionException::class);

        LenderAdvancePayloads::externalRefFrom(['provider' => '', 'type' => 'advance', 'id' => 'adv_1']);
    }

    #[Test]
    public function theLenderDecodesFromItsName(): void
    {
        self::assertTrue(LenderAdvancePayloads::lenderFrom('acme_lender')->equals(Provider::fromString('acme_lender')));
    }

    #[Test]
    public function anEmptyLenderIsRejected(): void
    {
        $this->expectException(CoercionException::class);

        LenderAdvancePayloads::lenderFrom('');
    }

    #[Test]
    public function orderIdsEncodeInOrderAndBack(): void
    {
        $orders = new Vector([OrderId::fromString('order-2'), OrderId::fromString('order-1')]);

        $payload = LenderAdvancePayloads::orderIds($orders);

        self::assertSame(['order-2', 'order-1'], $payload);

        $restored = LenderAdvancePayloads::orderIdsFrom($payload);

        self::assertCount(2, $restored);
        self::assertTrue($restored->at(0)->equals(OrderId::fromString('order-2')));
        self::assertTrue($restored->at(1)->equals(OrderId::fromString('order-1')));
    }

    #[Test]
    public function anEmptyOrderIdIsRejected(): void
    {
        $this->expectException(CoercionException::class);

        LenderAdvancePayloads::orderIdsFrom(['order-1', '']);
    }
}
