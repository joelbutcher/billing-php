<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\EventSauce;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\ExplicitlyMappedClassNameInflector;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use JoelButcher\Billing\Contracts\Shared\AggregateRootIdentifier;
use JoelButcher\Billing\Core\Shared\EventNames;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AggregateRootIdentifier::class)]
#[CoversClass(EventNames::class)]
#[CoversClass(PayloadValues::class)]
final class EventSauceIntegrationTest extends TestCase
{
    #[Test]
    public function anAggregateRootIdentifierDrivesTheEventSourcedRepositoryRoundTrip(): void
    {
        $id = CheckoutId::fromString('checkout-1');

        /** @var EventSourcedAggregateRootRepository<Checkout> $repository */
        $repository = new EventSourcedAggregateRootRepository(Checkout::class, new InMemoryMessageRepository());

        $checkout = Checkout::begin($id);
        $checkout->capture(Money::of('42.00', 'GBP'), Instant::of(1_750_000_000));
        $checkout->capture(Money::of('8.00', 'GBP'), Instant::of(1_750_000_100));
        $repository->persist($checkout);

        $retrieved = $repository->retrieve($id);

        self::assertTrue(
            $id->equals(CheckoutId::fromString($retrieved->aggregateRootId()->toString())),
            'The reconstituted aggregate must carry the same identity.',
        );
        self::assertSame(2, $retrieved->aggregateRootVersion(), 'Reconstitution must replay every recorded event.');
        self::assertTrue(
            Money::of('50.00', 'GBP')->isEqualTo($retrieved->captured() ?? Money::zero('GBP')),
            'Replayed state must equal the sum of the captured amounts.',
        );
    }

    #[Test]
    public function messagesSerializeThroughTheEventNamesInflectorAndPayloadValues(): void
    {
        $serializer = new ConstructingMessageSerializer(new ExplicitlyMappedClassNameInflector(EventNames::merge([
            AmountCaptured::class => 'billing.checkout.amount_captured',
        ])));
        $event = new AmountCaptured(Money::of('42.00', 'GBP'), Instant::of(1_750_000_000));

        /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $serialized */
        $serialized = $serializer->serializeMessage(new Message($event));

        self::assertSame(
            'billing.checkout.amount_captured',
            $serialized['headers'][Header::EVENT_TYPE] ?? null,
            'The stored event type must be the stable billing.{aggregate}.{event} name, not the class name.',
        );
        self::assertSame(
            [
                'amount' => ['amount' => '42.00', 'currency' => 'GBP'],
                'captured_at' => ['second' => 1_750_000_000, 'nano' => 0],
            ],
            $serialized['payload'],
            'The payload must use the PayloadValues wire shapes for brick types.',
        );

        $roundTripped = $serializer->unserializePayload($serialized)->payload();

        self::assertInstanceOf(
            AmountCaptured::class,
            $roundTripped,
            'The stable name must resolve back to the event class.',
        );
        self::assertTrue(
            $event->amount->isEqualTo($roundTripped->amount),
            'Money must survive the full message round-trip.',
        );
        self::assertTrue(
            $event->capturedAt->isEqualTo($roundTripped->capturedAt),
            'Instant must survive the full message round-trip.',
        );
    }
}
