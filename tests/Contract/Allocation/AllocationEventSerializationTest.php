<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Allocation;

use Brick\Money\Money;
use EventSauce\EventSourcing\ExplicitlyMappedClassNameInflector;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use JoelButcher\Billing\Contracts\Allocation\AllocatedAmount;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Core\Allocation\AllocationEventNames;
use JoelButcher\Billing\Core\Allocation\Event\AllocationClosed;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOpened;
use JoelButcher\Billing\Core\Allocation\Event\AllocationOverpaymentDetected;
use JoelButcher\Billing\Core\Allocation\Event\AllocationRecorded;
use JoelButcher\Billing\Core\Allocation\Event\AllocationReversed;
use JoelButcher\Billing\Core\Shared\EventNames;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class AllocationEventSerializationTest extends TestCase
{
    private function serializer(): ConstructingMessageSerializer
    {
        return new ConstructingMessageSerializer(new ExplicitlyMappedClassNameInflector(EventNames::merge(
            AllocationEventNames::MAP,
        )));
    }

    #[Test]
    public function anOpenedFactSerializesUnderItsStableNameAndRoundTrips(): void
    {
        $event = new AllocationOpened(OrderId::fromString('order-1'), Money::of('50.00', 'GBP'), [new AllocatedAmount(
            ObligationRef::forLine(OrderId::fromString('order-1'), LineId::fromString('goods')),
            Money::of('50.00', 'GBP'),
        )]);

        /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $serialized */
        $serialized = $this->serializer()->serializeMessage(new Message($event));

        self::assertSame('billing.allocation.opened', $serialized['headers'][Header::EVENT_TYPE] ?? null);

        $roundTripped = $this->serializer()->unserializePayload($serialized)->payload();

        self::assertInstanceOf(AllocationOpened::class, $roundTripped);
        self::assertTrue($roundTripped->obligationTotal->isEqualTo(Money::of('50.00', 'GBP')));
        self::assertCount(1, $roundTripped->lineCaps);
    }

    #[Test]
    public function aRecordedFactSerializesUnderItsStableNameAndRoundTrips(): void
    {
        $event = new AllocationRecorded(
            FundingSourceRef::capturedPayment('pay-1'),
            Money::of('30.00', 'GBP'),
            ObligationRef::forLine(OrderId::fromString('order-1'), LineId::fromString('goods')),
        );

        /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $serialized */
        $serialized = $this->serializer()->serializeMessage(new Message($event));

        self::assertSame('billing.allocation.recorded', $serialized['headers'][Header::EVENT_TYPE] ?? null);

        $roundTripped = $this->serializer()->unserializePayload($serialized)->payload();

        self::assertInstanceOf(AllocationRecorded::class, $roundTripped);
        self::assertTrue($roundTripped->amount->isEqualTo(Money::of('30.00', 'GBP')));
        self::assertTrue($roundTripped->obligation->equals($event->obligation));
    }

    #[Test]
    public function anOverpaymentFactSerializesUnderItsStableName(): void
    {
        $event = new AllocationOverpaymentDetected(
            FundingSourceRef::capturedPayment('pay-1'),
            Money::of('8.00', 'GBP'),
        );

        /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $serialized */
        $serialized = $this->serializer()->serializeMessage(new Message($event));

        self::assertSame('billing.allocation.overpayment_detected', $serialized['headers'][Header::EVENT_TYPE] ?? null);

        $roundTripped = $this->serializer()->unserializePayload($serialized)->payload();
        self::assertInstanceOf(AllocationOverpaymentDetected::class, $roundTripped);
        self::assertTrue($roundTripped->excess->isEqualTo(Money::of('8.00', 'GBP')));
    }

    #[Test]
    public function aReversedFactSerializesUnderItsStableNameAndRoundTrips(): void
    {
        $event = new AllocationReversed(
            FundingSourceRef::capturedPayment('pay-1'),
            Money::of('42.00', 'GBP'),
            ObligationRef::forOrder(OrderId::fromString('order-1')),
        );

        /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $serialized */
        $serialized = $this->serializer()->serializeMessage(new Message($event));

        self::assertSame('billing.allocation.reversed', $serialized['headers'][Header::EVENT_TYPE] ?? null);

        $roundTripped = $this->serializer()->unserializePayload($serialized)->payload();
        self::assertInstanceOf(AllocationReversed::class, $roundTripped);
        self::assertTrue($roundTripped->obligation->equals($event->obligation));
    }

    #[Test]
    public function aClosedFactSerializesUnderItsStableNameWithAnEmptyPayload(): void
    {
        /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $serialized */
        $serialized = $this->serializer()->serializeMessage(new Message(new AllocationClosed()));

        self::assertSame('billing.allocation.closed', $serialized['headers'][Header::EVENT_TYPE] ?? null);
        self::assertSame([], $serialized['payload']);
        self::assertInstanceOf(
            AllocationClosed::class,
            $this->serializer()->unserializePayload($serialized)->payload(),
        );
    }
}
