<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Settlement;

use JoelButcher\Billing\Contracts\Settlement\SettlementId;
use JoelButcher\Billing\Contracts\Shared\AggregateRootIdentifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(SettlementId::class)]
final class SettlementIdentitiesTest extends TestCase
{
    #[Test]
    public function aSettlementIdIsAnAggregateRootIdentifier(): void
    {
        $id = SettlementId::fromString('settle-1');

        self::assertInstanceOf(AggregateRootIdentifier::class, $id);
        self::assertSame('settle-1', $id->value);
    }

    #[Test]
    public function settlementIdsAreEqualOnlyWhenTheirValuesMatch(): void
    {
        $id = SettlementId::fromString('settle-1');

        self::assertTrue($id->equals(SettlementId::fromString('settle-1')));
        self::assertFalse($id->equals(SettlementId::fromString('settle-2')));
    }
}
