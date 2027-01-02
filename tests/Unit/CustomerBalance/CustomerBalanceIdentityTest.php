<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\CustomerBalance;

use EventSauce\EventSourcing\AggregateRootId;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Ledger\Contracts\Shared\AggregateRootIdentifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Exception\InvariantViolationException;

#[CoversClass(CustomerBalanceId::class)]
final class CustomerBalanceIdentityTest extends TestCase
{
    #[Test]
    public function customerBalanceIdIsAnAggregateRootIdentifier(): void
    {
        $id = CustomerBalanceId::fromString('bal-1');

        self::assertInstanceOf(AggregateRootIdentifier::class, $id);
        self::assertInstanceOf(AggregateRootId::class, $id);
        self::assertSame('bal-1', $id->toString());
    }

    #[Test]
    public function customerBalanceIdsAreValueEqualByClassAndValue(): void
    {
        self::assertTrue(CustomerBalanceId::fromString('bal-1')->equals(CustomerBalanceId::fromString('bal-1')));
        self::assertFalse(CustomerBalanceId::fromString('bal-1')->equals(CustomerBalanceId::fromString('bal-2')));
    }

    #[Test]
    public function anEmptyCustomerBalanceIdIsRejected(): void
    {
        $this->expectException(InvariantViolationException::class);

        CustomerBalanceId::fromString('');
    }
}
