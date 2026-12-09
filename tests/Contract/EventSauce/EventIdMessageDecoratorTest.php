<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\EventSauce;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\DefaultHeadersDecorator;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageDecoratorChain;
use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Infra\Shared\EventIdMessageDecorator;
use JoelButcher\Billing\Testing\InMemory\SequentialIdGenerator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

// Infra classes sit outside the Contracts/Core coverage + mutation scope, so
// this contract test targets no coverage class; it pins runtime behavior only.
#[CoversNothing]
final class EventIdMessageDecoratorTest extends TestCase
{
    #[Test]
    public function itStampsTheNextGeneratedIdOntoAMessageWithoutOne(): void
    {
        $decorated = new EventIdMessageDecorator(new SequentialIdGenerator())->decorate(new Message(new stdClass()));

        self::assertSame('00000000000000000000000001', $decorated->header(Header::EVENT_ID));
        self::assertSame(
            '00000000000000000000000001',
            EventId::of($decorated)->toString(),
            'A saga must be able to read the stamped id.',
        );
    }

    #[Test]
    public function itKeepsAnEventIdTheMessageAlreadyCarries(): void
    {
        $ids = new SequentialIdGenerator();
        $already = new Message(new stdClass(), [Header::EVENT_ID => 'evt-original']);

        $decorated = new EventIdMessageDecorator($ids)->decorate($already);

        self::assertSame('evt-original', $decorated->header(Header::EVENT_ID));
        self::assertSame(
            '00000000000000000000000001',
            $ids->ulid(),
            'No id is generated for a message that already has one.',
        );
    }

    #[Test]
    public function everyMessageRecordedThroughTheRepositoryChainGetsADistinctId(): void
    {
        $id = CheckoutId::fromString('checkout-ids');
        $messages = new InMemoryMessageRepository();

        /** @var EventSourcedAggregateRootRepository<Checkout> $repository */
        $repository = new EventSourcedAggregateRootRepository(
            Checkout::class,
            $messages,
            decorator: new MessageDecoratorChain(
                new DefaultHeadersDecorator(),
                new EventIdMessageDecorator(new SequentialIdGenerator()),
            ),
        );

        $checkout = Checkout::begin($id);
        $checkout->capture(Money::of('42.00', 'GBP'), Instant::of(1_750_000_000));
        $checkout->capture(Money::of('8.00', 'GBP'), Instant::of(1_750_000_100));
        $repository->persist($checkout);

        $eventIds = [];

        foreach ($messages->retrieveAll($id) as $message) {
            $eventIds[] = $message->header(Header::EVENT_ID);
        }

        self::assertSame(['00000000000000000000000001', '00000000000000000000000002'], $eventIds);
    }
}
