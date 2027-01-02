<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Refunds;

use EventSauce\EventSourcing\AggregateRootId;
use JoelButcher\Billing\Contracts\Refunds\RefundDestination;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Refunds\RefundState;
use JoelButcher\Ledger\Contracts\Shared\AggregateRootIdentifier;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Exception\InvariantViolationException;

#[CoversClass(RefundId::class)]
#[CoversClass(RefundState::class)]
#[CoversClass(RefundDestination::class)]
final class RefundIdentitiesTest extends TestCase
{
    #[Test]
    public function refundIdIsAnAggregateRootIdentifier(): void
    {
        $id = RefundId::fromString('refund-1');

        self::assertInstanceOf(AggregateRootIdentifier::class, $id);
        self::assertInstanceOf(AggregateRootId::class, $id);
        self::assertSame('refund-1', $id->toString());
    }

    #[Test]
    public function refundIdsAreValueEqualByClassAndValue(): void
    {
        self::assertTrue(RefundId::fromString('refund-1')->equals(RefundId::fromString('refund-1')));
        self::assertFalse(RefundId::fromString('refund-1')->equals(RefundId::fromString('refund-2')));
    }

    #[Test]
    public function anEmptyRefundIdIsRejected(): void
    {
        $this->expectException(InvariantViolationException::class);

        RefundId::fromString('');
    }

    #[Test]
    public function refundStateExposesItsStableWireValues(): void
    {
        self::assertSame('requested', RefundState::Requested->value);
        self::assertSame('submitted_to_gateway', RefundState::SubmittedToGateway->value);
        self::assertSame('succeeded', RefundState::Succeeded->value);
        self::assertSame('failed', RefundState::Failed->value);
        self::assertSame('reversed', RefundState::Reversed->value);
        self::assertCount(5, RefundState::cases());
    }

    #[Test]
    public function refundStateKnowsWhichStatesAreTerminal(): void
    {
        self::assertFalse(RefundState::Succeeded->isTerminal());
        self::assertTrue(RefundState::Failed->isTerminal());
        self::assertTrue(RefundState::Reversed->isTerminal());
        self::assertFalse(RefundState::Requested->isTerminal());
        self::assertFalse(RefundState::SubmittedToGateway->isTerminal());
    }

    #[Test]
    public function refundDestinationExposesItsStableWireValues(): void
    {
        self::assertSame('gateway', RefundDestination::Gateway->value);
        self::assertSame('customer_balance', RefundDestination::CustomerBalance->value);
        self::assertCount(2, RefundDestination::cases());
    }
}
