<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Allocation;

use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\Shared\AggregateRootIdentifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AllocationId::class)]
final class AllocationIdentitiesTest extends TestCase
{
    #[Test]
    public function anAllocationIdIsAnAggregateRootIdentifier(): void
    {
        $id = AllocationId::fromString('alloc-1');

        self::assertInstanceOf(AggregateRootIdentifier::class, $id);
        self::assertSame('alloc-1', $id->value);
    }

    #[Test]
    public function allocationIdsAreEqualOnlyWhenTheirValuesMatch(): void
    {
        $id = AllocationId::fromString('alloc-1');

        self::assertTrue($id->equals(AllocationId::fromString('alloc-1')));
        self::assertFalse($id->equals(AllocationId::fromString('alloc-2')));
    }
}
